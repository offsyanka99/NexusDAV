<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Auth\PortalLogin;
use App\Filament\Pages\TwoFactor;
use App\Filament\Portal\Account;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\DiagnosticEvent;
use App\Models\Passkey;
use App\Models\User;
use App\Services\Auth\PasskeyRejected;
use App\Services\Auth\Passkeys;
use App\Services\AuthThrottle;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class PasskeyTest extends TestCase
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

    public function test_a_passkey_is_registered_and_signs_in(): void
    {
        $passkeys = app(Passkeys::class);
        $authenticator = new FakeAuthenticator;

        $passkey = $passkeys->register($this->ada, 'Laptop', $authenticator->create($passkeys->creationOptions($this->ada)));

        $this->assertSame('Laptop', $passkey->name);
        $this->assertSame(Passkeys::hash($authenticator->credentialId), $passkey->credential_hash);
        $this->assertNull($passkey->last_used_at);

        $signedIn = $passkeys->verify($authenticator->get($passkeys->requestOptions()));

        $this->assertTrue($signedIn->is($this->ada));
        $this->assertNotNull($passkey->fresh()?->last_used_at);
    }

    public function test_the_options_name_this_server_and_exclude_the_users_passkeys(): void
    {
        $passkeys = app(Passkeys::class);
        $authenticator = $this->register($this->ada);

        $creation = json_decode($passkeys->creationOptions($this->ada), true);
        $this->assertSame('localhost', $creation['rp']['id']);
        $this->assertSame('ada', $creation['user']['name']);
        $this->assertSame('required', $creation['authenticatorSelection']['userVerification']);
        $this->assertSame([FakeAuthenticator::encode($authenticator->credentialId)], array_column($creation['excludeCredentials'], 'id'));

        $request = json_decode($passkeys->requestOptions(), true);
        $this->assertSame('localhost', $request['rpId']);
        $this->assertSame('required', $request['userVerification']);
        $this->assertSame([], $request['allowCredentials'] ?? []);
    }

    public function test_a_ceremony_from_another_origin_or_without_user_verification_is_refused(): void
    {
        $passkeys = app(Passkeys::class);

        $this->assertRejected(fn () => $passkeys->register($this->ada, 'Phishing', (new FakeAuthenticator('https://evil.example'))->create($passkeys->creationOptions($this->ada))), 'The passkey was not accepted.');
        $this->assertRejected(fn () => $passkeys->register($this->ada, 'No PIN', (new FakeAuthenticator)->create($passkeys->creationOptions($this->ada), verified: false)), 'The passkey was not accepted.');
        $this->assertSame(0, Passkey::query()->count());

        $authenticator = $this->register($this->ada);
        $exception = $this->assertRejected(fn () => $passkeys->verify($authenticator->get($passkeys->requestOptions(), 'https://evil.example')), 'The passkey was not accepted.');

        $this->assertTrue($exception->failure);
        $this->assertSame($this->ada->getKey(), $exception->userId);
        $this->assertNull(Passkey::query()->sole()->last_used_at);
    }

    public function test_the_options_work_once_and_only_for_the_user_they_were_made_for(): void
    {
        $passkeys = app(Passkeys::class);
        $authenticator = $this->register($this->ada);

        $assertion = $authenticator->get($passkeys->requestOptions());
        $passkeys->verify($assertion);

        $replayed = $this->assertRejected(fn () => $passkeys->verify($assertion), 'The passkey request expired. Try again.');
        $this->assertFalse($replayed->failure);

        $bob = User::factory()->create(['username' => 'bob']);
        $options = $passkeys->creationOptions($this->ada);
        $this->assertRejected(fn () => $passkeys->register($bob, 'Stolen', (new FakeAuthenticator)->create($options)), 'The passkey request expired. Try again.');

        $options = $passkeys->requestOptions();
        $this->travel(Passkeys::TIMEOUT_MS / 1000 + 1)->seconds();
        $this->assertRejected(fn () => $passkeys->verify($authenticator->get($options)), 'The passkey request expired. Try again.');
    }

    public function test_an_unknown_passkey_a_duplicate_and_one_too_many_are_refused(): void
    {
        $passkeys = app(Passkeys::class);
        $authenticator = $this->register($this->ada);

        $this->assertRejected(fn () => $passkeys->register($this->ada, 'Again', $authenticator->create($passkeys->creationOptions($this->ada))), 'This passkey is already added.');

        $passkeys->delete($this->ada, (int) Passkey::query()->sole()->getKey());
        $unknown = $this->assertRejected(fn () => $passkeys->verify($authenticator->get($passkeys->requestOptions())), 'This passkey is not known here. It may have been deleted.');
        $this->assertNull($unknown->userId);

        for ($count = 0; $count < Passkeys::MAX_PER_USER; $count++) {
            $this->register($this->ada);
        }
        $this->assertRejected(fn () => $this->register($this->ada), 'You have the most passkeys allowed ('.Passkeys::MAX_PER_USER.'). Delete one first.');
        $this->assertSame(Passkeys::MAX_PER_USER, $this->ada->passkeys()->count());
    }

    public function test_rename_and_delete_touch_only_the_users_own_passkeys(): void
    {
        $passkeys = app(Passkeys::class);
        $bob = User::factory()->create(['username' => 'bob']);
        $this->register($bob);
        $bobs = Passkey::query()->sole();

        $passkeys->rename($this->ada, (int) $bobs->getKey(), 'Mine now');
        $this->assertFalse($passkeys->delete($this->ada, (int) $bobs->getKey()));
        $this->assertSame('Passkey', $bobs->fresh()?->name);

        $passkeys->rename($bob, (int) $bobs->getKey(), '  Work laptop  ');
        $this->assertSame('Work laptop', $bobs->fresh()?->name);
        $this->assertTrue($passkeys->delete($bob, (int) $bobs->getKey()));
    }

    public function test_the_account_page_adds_renames_and_deletes_a_passkey_after_the_password(): void
    {
        $this->actingAs($this->ada);

        $this->get('/account')->assertOk()->assertSee('Passkeys')->assertSee('No passkeys yet.');

        Livewire::test(Account::class)
            ->callAction($this->action('addPasskey'), ['name' => 'Phone', 'current_password' => 'wrong-password'])
            ->assertHasActionErrors(['current_password'])
            ->assertNotDispatched('nexusdav-passkey-create');

        $page = Livewire::test(Account::class)
            ->callAction($this->action('addPasskey'), ['name' => 'Phone', 'current_password' => self::PASSWORD])
            ->assertHasNoActionErrors();

        $options = null;
        $page->assertDispatched('nexusdav-passkey-create', function (string $event, array $params) use (&$options): bool {
            $options = $params['options'];

            return $params['name'] === 'Phone';
        });
        $this->assertIsString($options);

        $page->call('registerPasskey', 'Phone', (new FakeAuthenticator)->create($options))
            ->assertNotified('Passkey added');
        $passkey = $this->ada->passkeys()->sole();
        $this->assertSame('Phone', $passkey->name);

        $this->get('/account')->assertOk()->assertSee('Phone')->assertSee('never used');

        Livewire::test(Account::class)
            ->callAction($this->action('renamePasskey', 'passkey-'.$passkey->getKey(), ['passkey' => $passkey->getKey()]), ['name' => 'Work phone'])
            ->assertHasNoActionErrors();
        $this->assertSame('Work phone', $passkey->fresh()?->name);

        Livewire::test(Account::class)
            ->callAction($this->action('deletePasskey', 'passkey-'.$passkey->getKey(), ['passkey' => $passkey->getKey()]))
            ->assertNotified('Passkey deleted');
        $this->assertSame(0, Passkey::query()->count());
    }

    public function test_a_response_the_server_did_not_ask_for_adds_nothing(): void
    {
        $this->actingAs($this->ada);

        Livewire::test(Account::class)
            ->call('registerPasskey', 'Phone', (new FakeAuthenticator)->create(app(Passkeys::class)->creationOptions(User::factory()->create())))
            ->assertNotified('No passkey was added');

        $this->assertSame(0, Passkey::query()->count());
    }

    public function test_the_admin_sign_in_security_page_manages_the_admins_passkeys(): void
    {
        $this->ada->forceFill(['is_admin' => true])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->ada);
        $this->register($this->ada);

        $this->get('/admin/two-factor')->assertOk()->assertSee('Sign-in security')->assertSee('Two-factor sign-in')->assertSee('Passkey');

        Livewire::test(TwoFactor::class)
            ->callAction($this->action('addPasskey'), ['name' => 'Key', 'current_password' => self::PASSWORD])
            ->assertDispatched('nexusdav-passkey-create');
    }

    public function test_a_passkey_signs_in_on_the_portal_without_the_password_and_the_code(): void
    {
        $this->enableTwoFactor();
        $authenticator = $this->register($this->ada);

        $this->get('/login')->assertOk()->assertSee('Sign in with a passkey');

        $this->passkeySignIn(PortalLogin::class, $authenticator)->assertRedirect();

        $this->assertAuthenticatedAs($this->ada);
    }

    public function test_the_admin_panel_takes_a_passkey_only_from_an_admin(): void
    {
        $authenticator = $this->register($this->ada);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->passkeySignIn(Login::class, $authenticator)->assertNotified('Not signed in')->assertNoRedirect();
        $this->assertGuest();
        $this->assertSame('panel refused', DiagnosticEvent::query()->sole()->reason);

        $this->ada->forceFill(['is_admin' => true])->save();
        $this->passkeySignIn(Login::class, $authenticator)->assertRedirect();
        $this->assertAuthenticatedAs($this->ada);
    }

    public function test_a_disabled_user_is_refused(): void
    {
        $authenticator = $this->register($this->ada);
        $this->ada->forceFill(['is_active' => false])->save();

        $this->passkeySignIn(PortalLogin::class, $authenticator)->assertNotified('Not signed in');

        $this->assertGuest();
        $this->assertSame('user disabled', DiagnosticEvent::query()->sole()->reason);
    }

    public function test_a_refused_passkey_is_a_failed_sign_in_in_diagnostics(): void
    {
        $authenticator = $this->register($this->ada);
        $authenticator->origin = 'https://evil.example';

        $this->passkeySignIn(PortalLogin::class, $authenticator)->assertNotified('Not signed in');

        $this->assertGuest();
        $row = DiagnosticEvent::query()->sole();
        $this->assertSame(DiagnosticEvent::SOURCE_PORTAL, $row->source);
        $this->assertSame(DiagnosticEvent::KIND_AUTH_FAILED, $row->kind);
        $this->assertSame('ada', $row->username);
        $this->assertSame('bad passkey', $row->reason);
    }

    public function test_passkey_sign_ins_are_limited_per_address(): void
    {
        $authenticator = $this->register($this->ada);
        $throttle = app(AuthThrottle::class);

        for ($try = 0; $try < $throttle->maxAttempts(); $try++) {
            $throttle->hit('passkey-'.DiagnosticEvent::SOURCE_PORTAL, '');
        }

        Livewire::test(PortalLogin::class)
            ->call('passkeyOptions')
            ->assertReturned(null)
            ->assertNotified('Too many login attempts');

        Livewire::test(PortalLogin::class)
            ->call('passkeySignIn', $authenticator->get(app(Passkeys::class)->requestOptions()))
            ->assertNoRedirect();
        $this->assertGuest();
    }

    public function test_an_admin_removes_another_users_passkeys_with_their_password(): void
    {
        $authenticator = $this->register($this->ada);
        $admin = User::factory()->create(['username' => 'root', 'is_admin' => true, 'password' => 'root-password-1234']);
        $this->register($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $admin->getKey()])->assertActionHidden('removePasskeys');

        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])
            ->callAction('removePasskeys', ['admin_password' => 'wrong-password'])
            ->assertHasActionErrors(['admin_password']);
        $this->assertSame(1, $this->ada->passkeys()->count());

        Livewire::test(EditUser::class, ['record' => $this->ada->getKey()])
            ->callAction('removePasskeys', ['admin_password' => 'root-password-1234'])
            ->assertHasNoActionErrors()
            ->assertNotified('Passkeys removed');

        $this->assertSame(0, $this->ada->passkeys()->count());
        $this->assertSame(1, $admin->passkeys()->count());
        $row = DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_ACCOUNT_CHANGE)->sole();
        $this->assertSame(DiagnosticEvent::REASON_PASSKEYS_REMOVED, $row->reason);
        $this->assertSame('ada', $row->username);

        auth()->logout();
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->assertRejected(fn () => app(Passkeys::class)->verify($authenticator->get(app(Passkeys::class)->requestOptions())), 'This passkey is not known here. It may have been deleted.');
    }

    private function register(User $user): FakeAuthenticator
    {
        $passkeys = app(Passkeys::class);
        $authenticator = new FakeAuthenticator;
        $passkeys->register($user, '', $authenticator->create($passkeys->creationOptions($user)));

        return $authenticator;
    }

    /**
     * @param  class-string  $page
     */
    private function passkeySignIn(string $page, FakeAuthenticator $authenticator): Testable
    {
        $login = Livewire::test($page);
        $options = null;
        $login->call('passkeyOptions')->assertReturned(function (mixed $value) use (&$options): bool {
            $options = $value;

            return is_string($value);
        });
        $this->assertIsString($options);

        return $login->call('passkeySignIn', $authenticator->get($options));
    }

    private function assertRejected(callable $callback, ?string $message): PasskeyRejected
    {
        try {
            $callback();
        } catch (PasskeyRejected $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }

            return $exception;
        }

        $this->fail('The passkey was not refused.');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function action(string $name, string $component = 'passkeyActions', array $arguments = []): TestAction
    {
        return TestAction::make($name)->schemaComponent($component, 'content')->arguments($arguments);
    }

    private function enableTwoFactor(): void
    {
        $this->ada->saveAppAuthenticationSecret(app(Google2FA::class)->generateSecretKey());
        $this->ada->saveAppAuthenticationRecoveryCodes([Hash::make('recovery-code-one')]);
    }
}
