<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Auth\PortalLogin;
use App\Filament\Auth\RequestPasswordLink;
use App\Filament\Auth\SetPassword;
use App\Jobs\SendMail;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\Mail\AccountMail;
use App\Services\SettingsService;
use App\Services\SettingsTransfer;
use App\Support\DiagnosticReason;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PR 120: failed main-password sign-ins are limited per account from any
 * address, and the password-link pages go through AuthThrottle.
 */
class AccountSignInLimitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'right-password-1234';

    private string $clientIp = '127.0.0.1';

    private bool $clientIpBound = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save([
            'portal' => true,
            'mail' => true,
            'smtp_host' => 'smtp.example.com',
            'mail_from_address' => 'dav@example.com',
            'mail_lockout' => true,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        Bus::fake([SendMail::class]);
    }

    public function test_failures_from_many_addresses_lock_the_account_but_not_dav_or_other_accounts(): void
    {
        $ada = $this->makeUser('ada');
        $this->makeUser('bob');
        $token = app(AppPasswordService::class)->issue($ada, 'phone')['token'];

        // The email and the username count together, one try per address.
        foreach (range(1, 30) as $n) {
            $this->useClientIp('203.0.113.'.$n);
            $this->signIn($n % 2 === 0 ? 'ada@example.com' : 'ADA', 'wrong-password-'.$n)->assertHasFormErrors(['email']);
        }

        $this->useClientIp('198.51.100.1');
        $this->signIn('ada', self::PASSWORD)->assertNotified('Too many login attempts');
        $this->assertGuest();
        $this->useClientIp('198.51.100.2');
        $this->signIn('ada@example.com', self::PASSWORD)->assertNotified('Too many login attempts');
        $this->assertGuest();
        $this->assertCount(1, $this->mails(AccountMail::LOCKOUT));

        // The admin panel shares the limit.
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Login::class)
            ->fillForm(['email' => 'ada@example.com', 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertNotified('Too many login attempts');
        Filament::setCurrentPanel(Filament::getPanel('portal'));

        // Another account from the same addresses is not affected.
        $this->useClientIp('203.0.113.1');
        $this->signIn('bob', self::PASSWORD)->assertHasNoFormErrors();
        $this->assertAuthenticated();
        auth()->logout();

        // DAV keeps working.
        $this->call('PROPFIND', '/dav/', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.3',
            'HTTP_DEPTH' => '0',
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('ada:'.$token),
        ])->assertStatus(207);

        // After the window the account signs in again.
        $this->travel(61)->minutes();
        $this->useClientIp('198.51.100.4');
        $this->signIn('ada', self::PASSWORD)->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($ada);
    }

    public function test_the_right_password_on_a_panel_the_user_may_not_open_does_not_count(): void
    {
        $this->makeUser('ada');
        config(['nexusdav.rate_limit.max_attempts_per_account' => 5, 'nexusdav.rate_limit.max_attempts' => 100]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach (range(1, 6) as $ignored) {
            Livewire::test(Login::class)
                ->fillForm(['email' => 'ada@example.com', 'password' => self::PASSWORD])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
        }

        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->signIn('ada', self::PASSWORD)->assertHasNoFormErrors();
        $this->assertAuthenticated();
    }

    public function test_the_setting_has_its_variable_default_label_and_lock(): void
    {
        $definition = SettingsService::DEFINITIONS['rate_limit_per_account'];
        $this->assertSame(['NEXUSDAV_RATE_LIMIT_PER_ACCOUNT', 30, 5, 1000], [$definition['env'], $definition['default'], $definition['min'], $definition['max']]);
        $this->assertSame(30, (int) config('nexusdav.rate_limit.max_attempts_per_account'));
        $this->assertSame('Failed sign-ins per account per hour', app(SettingsTransfer::class)->label('rate_limit_per_account'));
        app()->setLocale('ru');
        $this->assertSame('Неудачные входы в учётную запись за час', app(SettingsTransfer::class)->label('rate_limit_per_account'));
        app()->setLocale('en');

        config(['nexusdav.env_set' => ['NEXUSDAV_RATE_LIMIT_PER_ACCOUNT']]);
        $this->assertTrue(app(SettingsService::class)->isLocked('rate_limit_per_account'));
    }

    public function test_password_link_requests_over_the_limit_are_refused_and_on_diagnostics(): void
    {
        $this->makeUser('ada');
        config(['nexusdav.rate_limit.max_attempts' => 3]);
        $this->useClientIp('203.0.113.70');

        foreach (range(1, 3) as $ignored) {
            Livewire::test(RequestPasswordLink::class)
                ->fillForm(['email' => 'ada@example.com'])
                ->call('request')
                ->assertNotified(__(Password::RESET_LINK_SENT));
        }

        Livewire::test(RequestPasswordLink::class)
            ->fillForm(['email' => 'ada@example.com'])
            ->call('request')
            ->assertNotNotified(__(Password::RESET_LINK_SENT));

        $row = DiagnosticEvent::query()->sole();
        $this->assertSame([DiagnosticEvent::SOURCE_PORTAL, 'ada', '203.0.113.70', '/password-reset/request', 429, DiagnosticEvent::REASON_PASSWORD_LINK_LIMIT], [$row->source, $row->username, $row->ip, $row->path, $row->status, $row->reason]);

        // Another address still gets the link page.
        $this->useClientIp('203.0.113.71');
        Livewire::test(RequestPasswordLink::class)
            ->fillForm(['email' => 'ada@example.com'])
            ->call('request')
            ->assertNotified(__(Password::RESET_LINK_SENT));
    }

    public function test_set_password_tries_over_the_limit_are_refused_and_on_diagnostics(): void
    {
        $ada = $this->makeUser('ada');
        config(['nexusdav.rate_limit.max_attempts' => 2, 'nexusdav.rate_limit.max_attempts_per_address' => 100]);
        $this->useClientIp('203.0.113.80');

        foreach (range(1, 2) as $ignored) {
            $this->setPassword()->assertNotified(__(Password::INVALID_TOKEN));
        }

        $this->setPassword()->assertNotNotified(__(Password::INVALID_TOKEN));

        $row = DiagnosticEvent::query()->sole();
        $this->assertSame([DiagnosticEvent::SOURCE_PORTAL, 'ada', '203.0.113.80', '/password-reset/reset', 429, DiagnosticEvent::REASON_PASSWORD_SET_LIMIT], [$row->source, $row->username, $row->ip, $row->path, $row->status, $row->reason]);
        $this->assertSame('Too many tries to set a password', DiagnosticReason::label($row->reason));
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $ada->fresh()?->getAuthPassword()));
    }

    public function test_refused_password_links_count_toward_the_address_limit(): void
    {
        $this->makeUser('ada');
        config([
            'nexusdav.trusted_proxies' => '10.0.0.1',
            'nexusdav.rate_limit.max_attempts' => 100,
            'nexusdav.rate_limit.max_attempts_per_address' => 2,
        ]);
        $this->useClientIp('203.0.113.90');

        foreach (range(1, 2) as $ignored) {
            $this->setPassword()->assertNotified(__(Password::INVALID_TOKEN));
        }

        $this->signIn('ada', self::PASSWORD)->assertNotified('Too many login attempts');
        $this->assertGuest();
    }

    private function setPassword(): Testable
    {
        return Livewire::test(SetPassword::class, ['email' => 'ada@example.com', 'token' => 'not-a-token'])
            ->fillForm(['password' => 'new-password-5678', 'passwordConfirmation' => 'new-password-5678'])
            ->call('resetPassword');
    }

    private function signIn(string $login, string $password): Testable
    {
        return Livewire::test(PortalLogin::class)
            ->fillForm(['email' => $login, 'password' => $password])
            ->call('authenticate');
    }

    private function makeUser(string $username): User
    {
        return User::factory()->create([
            'username' => $username,
            'email' => $username.'@example.com',
            'password' => self::PASSWORD,
            'is_admin' => false,
            'is_active' => true,
        ]);
    }

    /**
     * @return list<SendMail>
     */
    private function mails(string $type): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === $type)->values()->all();
    }

    private function useClientIp(string $ip): void
    {
        $this->clientIp = $ip;

        if ($this->clientIpBound) {
            return;
        }

        $this->clientIpBound = true;

        $this->app->rebinding('request', function ($app, $request): void {
            if ($request instanceof Request) {
                $request->server->set('REMOTE_ADDR', $this->clientIp);
            }
        });
    }
}
