<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Auth\PortalLogin;
use App\Filament\Auth\RequestPasswordLink;
use App\Filament\Auth\SetPassword;
use App\Filament\Portal\Account;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Jobs\SendMail;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\Mail\AccountMail;
use App\Services\SettingsService;
use App\Services\UserService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PR 96: password links, the new-user link, and the sign-in and lockout
 * notices.
 */
class AccountMailTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'old-password-1234';

    private const NEW_PASSWORD = 'new-password-5678';

    /**
     * @var list<array{message: string, context: array<string, mixed>}>
     */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save([
            'portal' => true,
            'mail' => true,
            'smtp_host' => 'smtp.example.com',
            'mail_from_address' => 'dav@example.com',
        ]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        Bus::fake([SendMail::class]);

        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = ['message' => $event->message, 'context' => $event->context];
        });
    }

    public function test_a_password_link_sets_the_password_once(): void
    {
        $ada = $this->makeUser('ada');

        Livewire::test(RequestPasswordLink::class)
            ->fillForm(['email' => 'ADA@example.com'])
            ->call('request')
            ->assertNotified(__(Password::RESET_LINK_SENT));

        $mail = $this->sole(AccountMail::PASSWORD_LINK);
        $this->assertSame('ada@example.com', $mail->message->to);
        $this->assertSame('Reset your NexusDAV password', $mail->message->subject);
        $this->assertStringNotContainsString(self::OLD_PASSWORD, $mail->message->text);
        [$url, $email, $token] = $this->link($mail);
        $this->assertStringNotContainsString('/admin/', $url);
        $this->assertNotSame($token, DB::table('password_reset_tokens')->value('token'), 'The token is stored hashed.');

        // The signed link opens the page.
        $this->get($url)->assertOk()->assertSee(__('At least :count characters.', ['count' => UserService::MIN_PASSWORD_LENGTH]));

        DB::table('sessions')->insert(['id' => 'other', 'user_id' => $ada->getKey(), 'payload' => '', 'last_activity' => time()]);
        config(['session.driver' => 'database']);

        Livewire::test(SetPassword::class, ['email' => $email, 'token' => $token])
            ->fillForm(['password' => 'too-short', 'passwordConfirmation' => 'too-short'])
            ->call('resetPassword')
            ->assertHasFormErrors(['password']);

        Livewire::test(SetPassword::class, ['email' => $email, 'token' => $token])
            ->fillForm(['password' => self::NEW_PASSWORD, 'passwordConfirmation' => self::NEW_PASSWORD])
            ->call('resetPassword')
            ->assertHasNoFormErrors()
            ->assertNotified(__(Password::PASSWORD_RESET));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $ada->fresh()?->getAuthPassword()));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $ada->getKey())->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertLogged('Password set from an email link', ['username' => 'ada']);

        // Used once: the same link sets nothing.
        $this->travel(2)->minutes();

        Livewire::test(SetPassword::class, ['email' => $email, 'token' => $token])
            ->fillForm(['password' => 'another-password-9', 'passwordConfirmation' => 'another-password-9'])
            ->call('resetPassword')
            ->assertNotified(__(Password::INVALID_TOKEN));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $ada->fresh()?->getAuthPassword()));
        $this->assertNoSecretsLogged($token);
    }

    public function test_a_link_expires_after_60_minutes(): void
    {
        $ada = $this->makeUser('ada');

        Livewire::test(RequestPasswordLink::class)->fillForm(['email' => 'ada@example.com'])->call('request');
        [, $email, $token] = $this->link($this->sole(AccountMail::PASSWORD_LINK));

        $this->travel(61)->minutes();

        Livewire::test(SetPassword::class, ['email' => $email, 'token' => $token])
            ->fillForm(['password' => self::NEW_PASSWORD, 'passwordConfirmation' => self::NEW_PASSWORD])
            ->call('resetPassword')
            ->assertNotified(__(Password::INVALID_TOKEN));

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, (string) $ada->fresh()?->getAuthPassword()));
    }

    public function test_an_unknown_or_refused_address_gets_the_same_answer_and_no_mail(): void
    {
        $this->makeUser('beau', ['is_active' => false]);
        $this->makeUser('cleo');

        foreach (['nobody@example.com', 'beau@example.com'] as $address) {
            Livewire::test(RequestPasswordLink::class)
                ->fillForm(['email' => $address])
                ->call('request')
                ->assertNotified(__(Password::RESET_LINK_SENT));
        }

        // A user who is not an admin gets no link from the admin panel.
        $this->travel(2)->minutes();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(RequestPasswordLink::class)
            ->fillForm(['email' => 'cleo@example.com'])
            ->call('request')
            ->assertNotified(__(Password::RESET_LINK_SENT));

        Bus::assertNotDispatched(SendMail::class);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_with_mail_off_the_page_says_so_and_the_shell_command_still_works(): void
    {
        app(SettingsService::class)->save(['mail' => false]);
        $root = $this->makeUser('root', ['is_admin' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(RequestPasswordLink::class)
            ->assertSee(__('Email is not set up on this server. Ask your administrator to set a new password.'))
            ->fillForm(['email' => 'root@example.com'])
            ->call('request')
            ->assertNotified(__('Email is not set up on this server'));

        Bus::assertNotDispatched(SendMail::class);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());

        $this->artisan('nexusdav:reset-admin-password', ['--email' => 'root@example.com'])
            ->expectsQuestion('New password (at least 12 characters)', self::NEW_PASSWORD)
            ->expectsQuestion('Repeat the new password', self::NEW_PASSWORD)
            ->assertSuccessful();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $root->fresh()?->getAuthPassword()));
        Bus::assertNotDispatched(SendMail::class);
    }

    public function test_a_new_user_without_a_password_can_be_sent_a_link(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->makeUser('root', ['is_admin' => true]));

        Livewire::test(CreateUser::class)
            ->fillForm([
                'username' => 'dora',
                'display_name' => 'Dora',
                'email' => 'dora@example.com',
                'is_admin' => false,
                'is_active' => true,
                'send_password_link' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(__('Sign-in link sent'));

        $mail = $this->sole(AccountMail::NEW_ACCOUNT);
        $this->assertSame('dora@example.com', $mail->message->to);
        $this->assertStringContainsString('Your username is dora.', $mail->message->text);
        [$url, $email, $token] = $this->link($mail);
        $this->assertStringNotContainsString('/admin/', $url);

        // The portal page sets the first password, and the user can sign in.
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        Livewire::test(SetPassword::class, ['email' => $email, 'token' => $token])
            ->fillForm(['password' => self::NEW_PASSWORD, 'passwordConfirmation' => self::NEW_PASSWORD])
            ->call('resetPassword')
            ->assertHasNoFormErrors();

        $dora = User::query()->where('username', 'dora')->firstOrFail();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $dora->getAuthPassword()));

        // With mail off the switch is disabled.
        app(SettingsService::class)->save(['mail' => false]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateUser::class)->assertFormFieldDisabled('send_password_link');
    }

    public function test_a_signed_in_user_can_ask_for_a_link_and_a_new_address_voids_it(): void
    {
        $ada = $this->makeUser('ada');
        $this->actingAs($ada);

        Livewire::test(Account::class)
            ->callAction('emailPasswordLink')
            ->assertNotified(__('Password link sent'));

        $this->sole(AccountMail::PASSWORD_LINK);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'ada@example.com')->count());

        // A second one within the minute is refused.
        Livewire::test(Account::class)
            ->callAction('emailPasswordLink')
            ->assertNotified(__('No password link was sent'));

        app(UserService::class)->update($ada, ['email' => 'ada@example.org']);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_the_sign_in_mail_is_sent_only_when_its_switch_is_on_and_never_for_dav(): void
    {
        $ada = $this->makeUser('ada');
        $token = app(AppPasswordService::class)->issue($ada, 'phone')['token'];

        $this->signIn('ada');
        Bus::assertNotDispatched(SendMail::class);

        app(SettingsService::class)->save(['mail_login' => true]);
        $this->signIn('ada');

        $mail = $this->sole(AccountMail::SIGN_IN);
        $this->assertSame('ada@example.com', $mail->message->to);
        $this->assertStringContainsString('signed in to the user portal', $mail->message->text);

        $this->dav('ada', $token, '203.0.113.10')->assertStatus(207);
        $this->assertCount(1, $this->mails(AccountMail::SIGN_IN));
    }

    public function test_one_lockout_mail_per_block(): void
    {
        config(['nexusdav.rate_limit.max_attempts' => 3]);
        $ada = $this->makeUser('ada');
        $token = app(AppPasswordService::class)->issue($ada, 'phone')['token'];

        // Off: nothing.
        foreach (range(1, 5) as $ignored) {
            $this->dav('ada', 'wrong.secret', '203.0.113.10')->assertUnauthorized();
        }

        Bus::assertNotDispatched(SendMail::class);

        // On: one mail for the next block, however many tries it refuses.
        app(SettingsService::class)->save(['mail_lockout' => true]);
        config(['nexusdav.rate_limit.max_attempts' => 3]);
        $this->travel(2)->minutes();

        foreach (range(1, 6) as $ignored) {
            $this->dav('ada', 'wrong.secret', '203.0.113.20')->assertUnauthorized();
        }

        $this->dav('ada@example.com', $token, '203.0.113.20')->assertUnauthorized();

        $mail = $this->sole(AccountMail::LOCKOUT);
        $this->assertSame('ada@example.com', $mail->message->to);

        // An unknown username gets no mail and the same answer.
        foreach (range(1, 5) as $ignored) {
            $this->dav('nobody', 'wrong.secret', '203.0.113.20')->assertUnauthorized();
        }

        $this->assertCount(1, $this->mails(AccountMail::LOCKOUT));

        // The next block sends again.
        $this->travel(2)->minutes();

        foreach (range(1, 4) as $ignored) {
            $this->dav('ada', 'wrong.secret', '203.0.113.20')->assertUnauthorized();
        }

        $this->assertCount(2, $this->mails(AccountMail::LOCKOUT));
    }

    public function test_the_portal_sign_in_lockout_sends_one_mail(): void
    {
        app(SettingsService::class)->save(['mail_lockout' => true, 'rate_limit_max_attempts' => 3]);
        $this->makeUser('ada');

        foreach (range(1, 5) as $ignored) {
            Livewire::test(PortalLogin::class)
                ->fillForm(['email' => 'ada@example.com', 'password' => 'wrong-password-1'])
                ->call('authenticate');
        }

        $this->assertCount(1, $this->mails(AccountMail::LOCKOUT));

        // Admin panel: the same rule, under its own source.
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->makeUser('root', ['is_admin' => true]);

        foreach (range(1, 5) as $ignored) {
            Livewire::test(Login::class)
                ->fillForm(['email' => 'root@example.com', 'password' => 'wrong-password-1'])
                ->call('authenticate');
        }

        $this->assertCount(2, $this->mails(AccountMail::LOCKOUT));
    }

    public function test_at_most_ten_account_mails_reach_one_user_in_an_hour(): void
    {
        $ada = $this->makeUser('ada');
        $mail = app(AccountMail::class);

        foreach (range(1, 12) as $ignored) {
            $mail->passwordLink($ada, 'https://dav.example.com/link');
        }

        $this->assertCount(AccountMail::PER_HOUR, $this->mails(AccountMail::PASSWORD_LINK));
        $this->assertLogged('Mail not sent: hourly limit of account mail', ['type' => AccountMail::PASSWORD_LINK, 'username' => 'ada', 'over' => 2]);

        $this->travel(61)->minutes();
        $this->assertTrue($mail->passwordLink($ada, 'https://dav.example.com/link'));
        $this->assertCount(AccountMail::PER_HOUR + 1, $this->mails(AccountMail::PASSWORD_LINK));
    }

    public function test_the_mail_is_in_the_users_language(): void
    {
        $ada = $this->makeUser('ada', ['locale' => 'ru']);

        app(AccountMail::class)->passwordLink($ada, 'https://dav.example.com/link');

        $this->assertSame('Сброс пароля NexusDAV', $this->sole(AccountMail::PASSWORD_LINK)->message->subject);
    }

    public function test_a_password_link_uses_app_url_not_the_request_host(): void
    {
        config(['app.url' => 'https://dav.example.com']);
        $ada = $this->makeUser('ada');
        url()->setRequest(Request::create('http://evil.example.net/password-reset/request', 'POST', server: [
            'HTTP_X_FORWARDED_HOST' => 'evil.example.net',
        ]));

        $this->assertTrue(app(AccountMail::class)->sendPasswordLink($ada, 'portal'));

        [$url] = $this->link($this->sole(AccountMail::PASSWORD_LINK));
        $this->assertStringStartsWith('https://dav.example.com/', $url);
        $this->assertStringNotContainsString('evil.example.net', $url);
        $this->assertSame('http://evil.example.net', url('/'), 'The forced root is reset after the link.');

        $this->get($url)->assertOk();
        $this->get(str_replace('https://dav.example.com', 'http://evil.example.net', $url))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(string $username, array $attributes = []): User
    {
        return User::factory()->create([
            'username' => $username,
            'email' => $username.'@example.com',
            'password' => self::OLD_PASSWORD,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    private function signIn(string $login): void
    {
        Livewire::test(PortalLogin::class)
            ->fillForm(['email' => $login, 'password' => self::OLD_PASSWORD])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        auth()->logout();
    }

    private function dav(string $username, string $password, string $ip): TestResponse
    {
        return $this->call('PROPFIND', '/dav/', [], [], [], [
            'REMOTE_ADDR' => $ip,
            'HTTP_DEPTH' => '0',
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode($username.':'.$password),
        ]);
    }

    /**
     * @return list<SendMail>
     */
    private function mails(string $type): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === $type)->values()->all();
    }

    private function sole(string $type): SendMail
    {
        $mails = $this->mails($type);
        $this->assertCount(1, $mails);

        return $mails[0];
    }

    /**
     * @return array{string, string, string}
     */
    private function link(SendMail $mail): array
    {
        $this->assertSame(1, preg_match('~https?://\S+~', $mail->message->text, $match));
        parse_str((string) parse_url($match[0], PHP_URL_QUERY), $query);

        return [$match[0], (string) $query['email'], (string) $query['token']];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertLogged(string $message, array $context): void
    {
        foreach ($this->logged as $line) {
            if ($line['message'] === $message && array_intersect_assoc($context, $line['context']) === $context) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail("Not logged: {$message}");
    }

    private function assertNoSecretsLogged(string $token): void
    {
        $encoded = (string) json_encode($this->logged);

        foreach ([$token, self::NEW_PASSWORD, self::OLD_PASSWORD, 'ada@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }
}
