<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Dav\DiskSpace;
use App\Services\ResetFlag;
use App\Services\ServerCounts;
use App\Services\UserService;
use App\Support\DatabaseHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * PR 111: GET /metrics for Prometheus, behind a Bearer token.
 */
class MetricsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'metrics-token-0123456789';

    private const GB = 1024 * 1024 * 1024;

    private string $backups;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.metrics.token' => self::TOKEN, 'nexusdav.version' => '2.1.3']);

        $this->backups = sys_get_temp_dir().'/nexusdav-metrics-'.bin2hex(random_bytes(6));
        config(['nexusdav.backup.path' => $this->backups]);

        $this->app->instance(DiskSpace::class, new class extends DiskSpace
        {
            public function free(string $path): ?int
            {
                return 10 * 1024 * 1024 * 1024;
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backups);

        parent::tearDown();
    }

    public function test_without_a_token_or_with_a_short_one_the_endpoint_is_off(): void
    {
        config(['nexusdav.metrics.token' => '']);
        $this->scrape(self::TOKEN)->assertNotFound()->assertContent('');

        config(['nexusdav.metrics.token' => 'short-token-123']);
        $this->scrape('short-token-123')->assertNotFound()->assertContent('');
    }

    public function test_a_wrong_or_missing_bearer_is_refused_and_logged_as_a_warning(): void
    {
        $levels = [];
        Log::listen(function (MessageLogged $event) use (&$levels): void {
            if ($event->message === 'Request') {
                $levels[] = $event->level;
            }
        });

        $wrong = $this->scrape('not-the-metrics-token');
        $wrong->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer')->assertContent('');
        $this->get('/metrics')->assertUnauthorized()->assertContent('');
        $this->call('GET', '/metrics', [], [], [], ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('x:'.self::TOKEN)])->assertUnauthorized();

        $this->assertSame(['warning', 'warning', 'warning'], $levels);
        $this->assertSame(0, DB::table('diagnostic_events')->count());
    }

    public function test_a_token_in_the_query_string_is_ignored(): void
    {
        $this->get('/metrics?token='.self::TOKEN)->assertUnauthorized();
        $this->get('/metrics?access_token='.self::TOKEN)->assertUnauthorized();
    }

    public function test_repeated_wrong_tokens_are_throttled_even_for_the_right_one(): void
    {
        $status = 0;

        for ($attempt = 0; $attempt < 30 && $status !== 429; $attempt++) {
            $status = $this->scrape('not-the-metrics-token')->getStatusCode();
        }

        $this->assertSame(429, $status);

        $throttled = $this->scrape(self::TOKEN);
        $throttled->assertStatus(429);
        $this->assertNotNull($throttled->headers->get('Retry-After'));
    }

    public function test_the_numbers_match_the_dashboard_and_the_health_checks(): void
    {
        $this->makeUser('ada');
        $this->makeUser('bob')->forceFill(['is_active' => false])->save();
        File::ensureDirectoryExists($this->backups);
        file_put_contents($this->backups.'/nexusdav-backup-20260101-000000.tar.gz', 'old');
        touch($this->backups.'/nexusdav-backup-20260101-000000.tar.gz', 1767225600);
        file_put_contents($this->backups.'/nexusdav-backup-20260102-000000.tar.gz', 'new');
        touch($this->backups.'/nexusdav-backup-20260102-000000.tar.gz', 1767312000);

        $response = $this->scrape(self::TOKEN)->assertOk();

        $response->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies());

        $series = $this->series($response);
        $counts = app(ServerCounts::class)->all();

        $this->assertSame(1, $series['nexusdav_database_up']);
        $this->assertSame(1, $series['nexusdav_disk_up']);
        $this->assertSame(0, $series['nexusdav_disk_low']);
        $this->assertSame(10 * self::GB, $series['nexusdav_disk_free_bytes']);
        $this->assertGreaterThan(0, $series['nexusdav_disk_total_bytes']);
        $this->assertSame(0, $series['nexusdav_queue_up']);
        $this->assertSame(0, $series['nexusdav_queue_waiting']);
        $this->assertSame(0, $series['nexusdav_queue_failed']);
        $this->assertSame(2, $series['nexusdav_users']);
        $this->assertSame($counts['users'], $series['nexusdav_users']);
        $this->assertSame(1, $series['nexusdav_disabled_users']);
        $this->assertSame($counts['calendars'], $series['nexusdav_calendars']);
        $this->assertSame($counts['address_books'], $series['nexusdav_address_books']);
        $this->assertSame($counts['app_passwords'], $series['nexusdav_app_passwords']);
        $this->assertSame($counts['events'], $series['nexusdav_events']);
        $this->assertSame($counts['contacts'], $series['nexusdav_contacts']);
        $this->assertSame(1767312000, $series['nexusdav_backup_last_success_timestamp_seconds']);
        $this->assertSame(1, $series['nexusdav_info{version="2.1.3"}']);

        foreach (array_keys($series) as $name) {
            $this->assertStringContainsString('# TYPE '.explode('{', $name)[0].' gauge', $response->getContent());
            $this->assertStringContainsString('# HELP '.explode('{', $name)[0].' ', $response->getContent());
        }

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('@', $body);
        $this->assertStringNotContainsString('/', str_replace('/metrics', '', $body));
        $this->assertStringNotContainsString('ada', $body);
    }

    public function test_the_counts_come_from_the_dashboard_cache_for_a_minute(): void
    {
        $this->makeUser('ada');
        $this->assertSame(1, $this->series($this->scrape(self::TOKEN))['nexusdav_users']);

        $this->makeUser('bob');
        $this->assertSame(1, $this->series($this->scrape(self::TOKEN))['nexusdav_users']);

        $this->travel(61)->seconds();
        $this->assertSame(2, $this->series($this->scrape(self::TOKEN))['nexusdav_users']);
    }

    public function test_with_the_database_down_the_scrape_still_answers(): void
    {
        $this->makeUser('ada');
        $this->app->instance(DatabaseHealth::class, new class extends DatabaseHealth
        {
            public function isUp(): bool
            {
                return false;
            }
        });
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache unavailable'));

        $response = $this->scrape(self::TOKEN)->assertOk();
        $series = $this->series($response);

        $this->assertSame(0, $series['nexusdav_database_up']);
        $this->assertArrayNotHasKey('nexusdav_users', $series);
        $this->assertArrayNotHasKey('nexusdav_disk_low', $series);
        $this->assertSame(1, $series['nexusdav_disk_up']);
        $this->assertArrayHasKey('nexusdav_info{version="2.1.3"}', $series);
    }

    public function test_an_unreadable_volume_leaves_out_the_disk_numbers(): void
    {
        $this->app->instance(DiskSpace::class, new class extends DiskSpace
        {
            public function free(string $path): ?int
            {
                return null;
            }
        });

        $series = $this->series($this->scrape(self::TOKEN)->assertOk());

        $this->assertSame(0, $series['nexusdav_disk_up']);
        $this->assertArrayNotHasKey('nexusdav_disk_low', $series);
        $this->assertArrayNotHasKey('nexusdav_disk_free_bytes', $series);
    }

    public function test_a_reset_answers_503(): void
    {
        $flag = app(ResetFlag::class);
        $flag->set();

        try {
            $this->scrape(self::TOKEN)->assertStatus(503);
        } finally {
            $flag->clear();
        }
    }

    public function test_a_successful_scrape_writes_no_request_line_and_health_is_unchanged(): void
    {
        $lines = 0;
        Log::listen(function (MessageLogged $event) use (&$lines): void {
            $lines += $event->message === 'Request' ? 1 : 0;
        });

        $this->scrape(self::TOKEN)->assertOk();
        $this->get('/health')->assertOk()->assertExactJson(['status' => 'ok']);

        $this->assertSame(0, $lines);
    }

    private function scrape(string $token): TestResponse
    {
        return $this->call('GET', '/metrics', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    /**
     * @return array<string, int>
     */
    private function series(TestResponse $response): array
    {
        $series = [];

        foreach (explode("\n", trim((string) $response->getContent())) as $line) {
            if ($line !== '' && ! str_starts_with($line, '#')) {
                [$name, $value] = explode(' ', $line, 2);
                $series[$name] = (int) $value;
            }
        }

        return $series;
    }

    private function makeUser(string $username): User
    {
        return app(UserService::class)->create([
            'username' => $username,
            'display_name' => ucfirst($username),
            'email' => $username.'@example.com',
            'is_admin' => false,
            'password' => 'correct-horse-battery',
        ]);
    }
}
