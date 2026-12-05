<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Auth\PortalLogin;
use App\Filament\Pages\Diagnostics;
use App\Filament\Portal\Account;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Widgets\Diagnostics\AccountChangesTable;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * PR 107: two-factor sign-in with an authenticator app on both panels.
 */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'ada-password-1234';

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'auth.timebox_duration' => 0]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));

        $this->ada = User::factory()->create(['username' => 'ada', 'email' => 'ada@example.com', 'password' => self::PASSWORD]);
    }

    public function test_without_two_factor_the_password_alone_signs_in_on_both_panels(): void
    {
        $this->portalLogin()->assertHasNoFormErrors()->assertRedirect();
        $this->assertAuthenticatedAs($this->ada);

        auth()->logout();
        $this->ada->forceFill(['is_admin' => true])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->adminLogin()->assertHasNoFormErrors()->assertRedirect();
        $this->assertAuthenticatedAs($this->ada);
    }

    public function test_setup_stores_an_encrypted_secret_and_hashed_recovery_codes_only_with_a_current_code(): void
    {
        $this->actingAs($this->ada);

        $page = Livewire::test(Account::class)->mountAction($this->action('setUpAppAuthentication'));
        $secret = $this->mountedSecret($page);

        $page->setActionData(['code' => $this->code($secret, -5), 'password' => self::PASSWORD])
            ->callMountedAction()
            ->assertHasActionErrors(['code']);
        $this->assertFalse($this->ada->refresh()->hasTwoFactor());

        $page->setActionData(['code' => $this->code($secret), 'password' => self::PASSWORD])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $row = DB::table('users')->where('id', $this->ada->getKey())->first();
        $this->assertIsString($row->app_authentication_secret);
        $this->assertStringNotContainsString($secret, $row->app_authentication_secret);
        $this->assertSame($secret, $this->ada->refresh()->getAppAuthenticationSecret());

        $codes = $this->ada->getAppAuthenticationRecoveryCodes() ?? [];
        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $this->assertTrue(Hash::isHashed($code));
        }

        $this->get('/account')->assertOk()->assertSee('Two-factor sign-in')->assertSee('8 recovery codes left');
    }

    public function test_setup_refuses_a_wrong_password_and_counts_it_toward_the_sign_in_limit(): void
    {
        $this->actingAs($this->ada);
        $page = Livewire::test(Account::class)->mountAction($this->action('setUpAppAuthentication'));
        $secret = $this->mountedSecret($page);

        for ($try = 1; $try <= 5; $try++) {
            $page->setActionData(['code' => $this->code($secret), 'password' => 'wrong-password-'.$try])
                ->callMountedAction()
                ->assertHasActionErrors(['password']);
        }

        // Locked: even the right password is refused now.
        $page->setActionData(['code' => $this->code($secret), 'password' => self::PASSWORD])
            ->callMountedAction()
            ->assertHasActionErrors(['password']);
        $this->assertFalse($this->ada->refresh()->hasTwoFactor());

        auth()->logout();
        $this->portalLogin()->assertNotified('Too many login attempts');
        $this->assertGuest();
    }

    public function test_setup_signs_out_the_other_sessions_of_the_user(): void
    {
        config(['session.driver' => 'database']);
        $this->actingAs($this->ada);
        $other = User::factory()->create();

        $current = session()->getId();
        foreach ([[$current, $this->ada], ['ada-phone', $this->ada], ['other-laptop', $other]] as [$id, $user]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->getKey(), 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        }

        $page = Livewire::test(Account::class)->mountAction($this->action('setUpAppAuthentication'));
        $page->setActionData(['code' => $this->code($this->mountedSecret($page)), 'password' => self::PASSWORD])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertEqualsCanonicalizing([$current, 'other-laptop'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_regenerate_and_disable_need_the_password_and_regenerate_needs_a_code(): void
    {
        $secret = $this->enable();
        $this->actingAs($this->ada);

        Livewire::test(Account::class)
            ->callAction($this->action('regenerateAppAuthenticationRecoveryCodes'), ['password' => self::PASSWORD])
            ->assertHasActionErrors(['code']);

        Livewire::test(Account::class)
            ->callAction($this->action('disableAppAuthentication'), ['code' => $this->code($secret), 'password' => 'wrong-password'])
            ->assertHasActionErrors(['password']);
        $this->assertTrue($this->ada->refresh()->hasTwoFactor());

        Livewire::test(Account::class)
            ->callAction($this->action('disableAppAuthentication'), ['code' => $this->code($secret), 'password' => self::PASSWORD])
            ->assertHasNoActionErrors();
        $this->assertFalse($this->ada->refresh()->hasTwoFactor());
    }

    public function test_the_password_and_a_current_code_sign_in_and_the_password_alone_does_not(): void
    {
        $secret = $this->enable();

        $login = $this->portalLogin();
        $this->assertGuest();

        $login->set('data.multiFactor.app.code', $this->code($secret))
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect();
        $this->assertAuthenticatedAs($this->ada);
    }

    public function test_a_code_two_steps_away_and_a_reused_code_are_refused(): void
    {
        $secret = $this->enable();

        // A code two steps ahead becomes one step ahead if the step changes
        // before the check, so the check does not start near the end of a step.
        $left = 30 - time() % 30;
        if ($left < 5) {
            sleep($left);
        }

        $login = $this->portalLogin();
        foreach ([-2, 2] as $steps) {
            $login->set('data.multiFactor.app.code', $this->code($secret, $steps))
                ->call('authenticate')
                ->assertHasErrors(['data.multiFactor.app.code']);
        }
        $this->assertGuest();

        // Every submission counts toward the account's sign-in limit.
        $this->travel(61)->seconds();

        $code = $this->code($secret);
        $this->portalLogin()->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->ada);

        auth()->logout();
        $this->portalLogin()
            ->set('data.multiFactor.app.code', $code)
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.code']);
        $this->assertGuest();
    }

    public function test_a_recovery_code_works_once(): void
    {
        $this->enable(['recovery-code-one', 'recovery-code-two']);

        $this->portalLogin()
            ->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', 'recovery-code-one')
            ->call('authenticate')
            ->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->ada);
        $this->assertCount(1, $this->ada->refresh()->getAppAuthenticationRecoveryCodes() ?? []);

        auth()->logout();
        $this->portalLogin()
            ->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', 'recovery-code-one')
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.recoveryCode']);
        $this->assertGuest();
    }

    public function test_a_wrong_code_is_a_failed_login_without_the_code_and_five_reach_the_lockout(): void
    {
        $secret = $this->enable();
        $wrong = $this->code($secret, -5);

        $login = $this->portalLogin();
        for ($try = 1; $try <= 4; $try++) {
            $login->set('data.multiFactor.app.code', $wrong)
                ->call('authenticate')
                ->assertHasErrors(['data.multiFactor.app.code']);
        }

        $row = DiagnosticEvent::query()->sole();
        $this->assertSame(DiagnosticEvent::SOURCE_PORTAL, $row->source);
        $this->assertSame(DiagnosticEvent::KIND_AUTH_FAILED, $row->kind);
        $this->assertSame('ada', $row->username);
        $this->assertSame('bad code', $row->reason);
        $this->assertStringNotContainsString($wrong, (string) json_encode($row->toArray()));

        // The password step and four codes used the five attempts.
        $login->set('data.multiFactor.app.code', $this->code($secret))
            ->call('authenticate')
            ->assertNotified('Too many login attempts');
        $this->assertGuest();
    }

    public function test_the_admin_sign_in_asks_for_the_code_and_a_portal_sign_in_opens_admin(): void
    {
        $secret = $this->enable();
        $this->ada->forceFill(['is_admin' => true])->save();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->adminLogin();
        $this->assertGuest();

        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->portalLogin()->set('data.multiFactor.app.code', $this->code($secret))->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->ada);

        $this->get('/admin')->assertOk();
    }

    public function test_an_app_password_still_works_on_dav(): void
    {
        $this->enable();
        $token = app(AppPasswordService::class)->issue($this->ada, 'phone')['token'];

        $this->call('PROPFIND', '/dav/', [], [], [], ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('ada:'.$token), 'HTTP_DEPTH' => '0'])
            ->assertStatus(207);
    }

    public function test_a_secret_that_cannot_be_decrypted_refuses_the_sign_in_and_logs_no_value(): void
    {
        DB::table('users')->where('id', $this->ada->getKey())->update(['app_authentication_secret' => 'not-an-encrypted-value']);
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = [$event->level, $event->message.' '.json_encode($event->context)];
        });

        $this->portalLogin()->assertHasFormErrors(['email']);
        $this->assertGuest();

        $errors = array_values(array_filter($logged, fn (array $line): bool => $line[0] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Two-factor secret cannot be read with the current APP_KEY', $errors[0][1]);
        $this->assertStringContainsString('ada', $errors[0][1]);
        $this->assertStringNotContainsString('not-an-encrypted-value', json_encode($logged) ?: '');
    }

    public function test_the_authenticator_shows_the_username(): void
    {
        $this->assertSame('ada', $this->ada->getAppAuthenticationHolderName());
    }

    public function test_an_admin_turns_off_two_factor_for_another_user_with_their_password(): void
    {
        $secret = $this->enable();
        $root = User::factory()->create(['username' => 'root', 'email' => 'root@example.com', 'password' => 'root-password-1234', 'is_admin' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($root);

        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])
            ->callAction('clearTwoFactor', ['admin_password' => 'wrong-password'])
            ->assertHasActionErrors(['admin_password']);
        $this->assertTrue($this->ada->refresh()->hasTwoFactor());
        $this->assertSame(0, DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_ACCOUNT_CHANGE)->count());

        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])
            ->callAction('clearTwoFactor', ['admin_password' => 'root-password-1234'])
            ->assertHasNoActionErrors()
            ->assertNotified('Two-factor sign-in turned off');

        $this->ada->refresh();
        $this->assertFalse($this->ada->hasTwoFactor());
        $this->assertNull($this->ada->getAppAuthenticationRecoveryCodes());

        $row = DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_ACCOUNT_CHANGE)->sole();
        $this->assertSame(DiagnosticEvent::SOURCE_ADMIN, $row->source);
        $this->assertSame('ada', $row->username);
        $this->assertSame('root', $row->actor);
        $this->assertSame(DiagnosticEvent::REASON_TWO_FACTOR_CLEARED, $row->reason);
        $this->assertStringNotContainsString($secret, (string) json_encode($row->toArray()));

        Livewire::test(AccountChangesTable::class)->assertCanSeeTableRecords([$row])->assertSee('two-factor sign-in turned off');
        $this->get(Diagnostics::getUrl())->assertOk()->assertSee('Account changes');
    }

    public function test_an_admin_cannot_clear_their_own_two_factor_from_the_user_page(): void
    {
        $this->enable();
        $this->ada->forceFill(['is_admin' => true])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->ada);

        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])->assertActionHidden('clearTwoFactor');
        $this->get('/admin/two-factor')->assertOk()->assertSee('Two-factor sign-in');
    }

    public function test_the_reset_command_clears_two_factor_only_when_asked(): void
    {
        $this->enable();
        $this->ada->forceFill(['is_admin' => true])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->artisan('nexusdav:reset-admin-password', ['--email' => 'ada@example.com', '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Two-factor sign-in stays on.')
            ->assertSuccessful();
        $this->assertTrue($this->ada->refresh()->hasTwoFactor());

        $this->artisan('nexusdav:reset-admin-password', ['--email' => 'ada@example.com', '--generate' => true, '--clear-two-factor' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Two-factor sign-in is off.')
            ->assertSuccessful();
        $this->assertFalse($this->ada->refresh()->hasTwoFactor());
    }

    /**
     * Turns two-factor on for Ada and returns the secret.
     *
     * @param  list<string>  $recoveryCodes
     */
    private function enable(array $recoveryCodes = ['recovery-code-one']): string
    {
        $secret = app(Google2FA::class)->generateSecretKey();

        $this->ada->saveAppAuthenticationSecret($secret);
        $this->ada->saveAppAuthenticationRecoveryCodes(array_map(fn (string $code): string => Hash::make($code), $recoveryCodes));

        return $secret;
    }

    private function code(string $secret, int $steps = 0): string
    {
        $google2fa = app(Google2FA::class);

        return $google2fa->oathTotp($secret, intdiv(time(), $google2fa->getKeyRegeneration()) + $steps);
    }

    private function action(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('twoFactorActions', 'content');
    }

    private function mountedSecret(Testable $page): string
    {
        $secret = decrypt($page->instance()->mountedActions[0]['arguments']['encrypted'])['secret'];
        $this->assertIsString($secret);

        return $secret;
    }

    private function portalLogin(): Testable
    {
        return Livewire::test(PortalLogin::class)
            ->fillForm(['email' => 'ada', 'password' => self::PASSWORD])
            ->call('authenticate');
    }

    private function adminLogin(): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm(['email' => 'ada@example.com', 'password' => self::PASSWORD])
            ->call('authenticate');
    }
}
