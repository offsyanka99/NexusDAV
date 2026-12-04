<?php

namespace Tests\Feature;

use App\Filament\Pages\Diagnostics;
use App\Filament\Widgets\AttentionWidget;
use App\Filament\Widgets\Diagnostics\HealthCard;
use App\Filament\Widgets\Diagnostics\QueueWorkerCard;
use App\Filament\Widgets\ServerStatusWidget;
use App\Models\User;
use App\Services\Dav\DiskSpace;
use App\Services\SettingsService;
use App\Support\DatabaseHealth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PR 94: database, disk and queue on the Dashboard and Diagnostics, while
 * GET /health stays the database only.
 */
class ServerHealthTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 * 1024 * 1024;

    public ?int $free = self::GB * 10;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['files_min_free_mb' => 1024]);

        $test = $this;
        $this->app->instance(DiskSpace::class, new class($test) extends DiskSpace
        {
            public function __construct(private ServerHealthTest $test) {}

            public function free(string $path): ?int
            {
                return $this->test->free;
            }
        });

        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));
    }

    public function test_disk_is_ok_low_or_unavailable_without_a_path(): void
    {
        Livewire::test(ServerStatusWidget::class)->assertSee('Disk')->assertSee('10.0 GB free of')->assertDontSee('Low');
        Livewire::test(AttentionWidget::class)->assertDontSee('Free space is low');

        $this->free = self::GB * 2 - 1;
        Livewire::test(ServerStatusWidget::class)->assertSee('Low');
        Livewire::test(AttentionWidget::class)->assertSee('Free space is low')->assertDontSee('Nothing needs attention');

        $this->free = null;
        Livewire::test(ServerStatusWidget::class)->assertSee('Unavailable')->assertDontSee((string) config('nexusdav.files.path'));
        Livewire::test(AttentionWidget::class)->assertDontSee('Free space is low');
    }

    public function test_the_low_disk_line_shows_with_files_off(): void
    {
        app(SettingsService::class)->save(['files' => false]);
        $this->free = self::GB;

        Livewire::test(AttentionWidget::class)->assertSee('Free space is low');
    }

    public function test_keep_zero_is_never_low(): void
    {
        app(SettingsService::class)->save(['files_min_free_mb' => 0]);
        $this->free = 1;

        Livewire::test(ServerStatusWidget::class)->assertDontSee('Low');
    }

    public function test_the_queue_running_stale_and_never_seen_with_its_counts(): void
    {
        Livewire::test(ServerStatusWidget::class)->assertSee('Not running')->assertSee('0 waiting, 0 failed');

        $this->beat(now()->subMinutes(10));
        Livewire::test(ServerStatusWidget::class)->assertSee('Not running');

        $this->beat(now());
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        DB::table('failed_jobs')->insert(['uuid' => 'f-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        DB::table('failed_jobs')->insert(['uuid' => 'f-2', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        Livewire::test(ServerStatusWidget::class)->assertSee('Running')->assertDontSee('Not running')->assertSee('1 waiting, 2 failed');
        Livewire::test(AttentionWidget::class)->assertSee('2 jobs failed on the queue')->assertSee(Diagnostics::getUrl(), false);
        Livewire::test(QueueWorkerCard::class)->assertSee('Failed jobs')->assertSee('2');
    }

    public function test_diagnostics_has_the_same_health_section(): void
    {
        $this->free = self::GB;

        Livewire::test(HealthCard::class)->assertSee('Health')->assertSee('Database')->assertSee('Low')->assertSee('Not running');
        $this->get(Diagnostics::getUrl())->assertOk()->assertSee('Health');
    }

    public function test_health_stays_the_database_only(): void
    {
        $this->free = 1;
        $this->beat(now()->subDay());

        $this->get('/health')->assertOk()->assertExactJson(['status' => 'ok']);

        $this->app->instance(DatabaseHealth::class, new class extends DatabaseHealth
        {
            public function isUp(): bool
            {
                return false;
            }
        });

        Livewire::test(HealthCard::class)->assertSee('Unavailable')->assertDontSee('SQLSTATE');
        $this->get('/health')->assertStatus(503);
    }

    private function beat(mixed $at): void
    {
        DB::table('worker_heartbeats')->delete();
        DB::table('worker_heartbeats')->insert(['worker' => 'w1', 'version' => 'x', 'started_at' => $at, 'beat_at' => $at]);
    }
}
