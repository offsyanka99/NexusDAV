<?php

namespace Tests\Feature;

use App\Exceptions\MailNotSentException;
use App\Filament\Pages\Email as EmailPage;
use App\Jobs\SendMail;
use App\Models\Setting;
use App\Models\User;
use App\Services\Mail\MailMessage;
use App\Services\Mail\OutboundMail;
use App\Services\SettingsService;
use App\Services\SettingsTransfer;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

/**
 * PR 95: the SMTP settings, the encrypted password, the test message and
 * the queued mail job.
 */
class OutboundMailTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'smtp-s3cret-Pa55';

    /**
     * @var list<array{message: string, context: array<string, mixed>}>
     */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['nexusdav.env_set' => []]);

        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = ['message' => $event->message, 'context' => $event->context];
        });
    }

    public function test_mail_off_queues_nothing(): void
    {
        Bus::fake();
        $this->configure(['mail' => false]);

        $this->assertFalse(app(OutboundMail::class)->enabled());
        $this->assertFalse(app(OutboundMail::class)->queue($this->message()));
        Bus::assertNothingDispatched();

        // On without a server is still off.
        $this->configure(['mail' => true, 'smtp_host' => '']);
        $this->assertFalse(app(OutboundMail::class)->queue($this->message()));
        Bus::assertNothingDispatched();
    }

    public function test_the_password_is_stored_encrypted_and_never_shown_exported_or_logged(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(EmailPage::class)
            ->assertSee('Email')
            ->fillForm($this->form() + ['smtp_password' => self::PASSWORD])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.smtp_password', null)
            ->assertDontSee(self::PASSWORD);

        $stored = (string) Setting::query()->where('key', 'smtp_password')->value('value');
        $this->assertStringNotContainsString(self::PASSWORD, $stored);
        $this->assertSame(self::PASSWORD, config('nexusdav.mail.smtp.password'));
        $this->assertSame('smtp.example.com', config('nexusdav.mail.smtp.host'));

        // Saving again with the field left empty keeps it.
        Livewire::test(EmailPage::class)
            ->fillForm(['smtp_port' => 465, 'smtp_encryption' => 'tls'])
            ->call('save')
            ->assertHasNoFormErrors();

        app(SettingsService::class)->forget();
        app(SettingsService::class)->apply();
        $this->assertSame(self::PASSWORD, config('nexusdav.mail.smtp.password'));
        $this->assertSame(465, config('nexusdav.mail.smtp.port'));

        $export = json_encode(app(SettingsTransfer::class)->export(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::PASSWORD, $export);
        $this->assertStringNotContainsString('smtp_password', $export);
        $this->assertStringContainsString('smtp_host', $export);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_an_unreadable_password_falls_back_to_none(): void
    {
        Setting::query()->create(['key' => 'smtp_password', 'value' => json_encode('not-encrypted')]);
        app(SettingsService::class)->forget();
        app(SettingsService::class)->apply();

        $this->assertSame('', config('nexusdav.mail.smtp.password'));
    }

    public function test_settings_from_the_environment_are_locked_and_not_stored(): void
    {
        config(['nexusdav.env_set' => ['NEXUSDAV_SMTP_PASSWORD', 'NEXUSDAV_SMTP_HOST'], 'nexusdav.mail.smtp.password' => 'from-env', 'nexusdav.mail.smtp.host' => 'env.example.com']);
        $this->actingAs($this->admin());

        Livewire::test(EmailPage::class)
            ->assertSee('Set by NEXUSDAV_SMTP_PASSWORD')
            ->assertSee('Set by NEXUSDAV_SMTP_HOST')
            ->fillForm(['smtp_password' => 'forged', 'smtp_host' => 'forged.example.com'])
            ->call('save');

        app(SettingsService::class)->save(['smtp_password' => 'forged-too']);

        $this->assertFalse(Setting::query()->whereIn('key', ['smtp_password', 'smtp_host'])->exists());
        $this->assertSame('from-env', config('nexusdav.mail.smtp.password'));
        $this->assertSame('env.example.com', config('nexusdav.mail.smtp.host'));
    }

    public function test_a_test_message_reaches_the_admin(): void
    {
        $admin = $this->admin();
        $transport = $this->fakeTransport();
        $this->configure();
        $this->actingAs($admin);

        Livewire::test(EmailPage::class)
            ->callAction($this->sendTestAction())
            ->assertNotified('Test message sent');

        $this->assertCount(1, $transport->messages());
        $email = $transport->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('root@example.org', $email->getTo()[0]->getAddress());
        $this->assertSame('dav@example.com', $email->getFrom()[0]->getAddress());
        $this->assertSame(['type' => 'test', 'domain' => 'example.org'], $this->logLine('Mail sent'));
    }

    public function test_a_test_message_with_mail_off_says_so(): void
    {
        $transport = $this->fakeTransport();
        $this->actingAs($this->admin());

        Livewire::test(EmailPage::class)
            ->callAction($this->sendTestAction())
            ->assertNotified('Outbound email is off');

        $this->assertCount(0, $transport->messages());
    }

    public function test_a_server_that_cannot_be_reached_is_named_without_the_host(): void
    {
        $this->configure(['smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'smtp_encryption' => 'none']);
        $this->actingAs($this->admin());

        Livewire::test(EmailPage::class)
            ->callAction($this->sendTestAction())
            ->assertNotified('Could not connect to the mail server');

        $line = $this->logLine('Mail not sent');
        $this->assertSame('test', $line['type'] ?? null);
        $this->assertSame('TransportException', $line['error'] ?? null);
        $this->assertStringNotContainsString('127.0.0.1', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_a_refused_sign_in_and_a_refused_address_are_named(): void
    {
        $this->configure();
        $this->actingAs($this->admin());

        $this->failingTransport('Expected response code "235" but got code "535", with message "535 5.7.8 smtp.example.com says no".', 535);
        Livewire::test(EmailPage::class)
            ->callAction($this->sendTestAction())
            ->assertNotified('The mail server refused the sign-in');

        $this->failingTransport('Expected response code "250/251/252" but got code "550", with message "550 smtp.example.com: no such user".', 550);
        Livewire::test(EmailPage::class)
            ->callAction($this->sendTestAction())
            ->assertNotified('The mail server refused the address')
            ->assertDontSee('smtp.example.com says')
            ->assertDontSee('no such user');

        $this->assertStringNotContainsString('says no', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_a_queued_mail_is_sent_with_the_settings_of_its_run(): void
    {
        Bus::fake();
        $this->configure();

        $this->assertTrue(app(OutboundMail::class)->queue($this->message()));
        Bus::assertDispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === 'notice');

        $transport = $this->fakeTransport();
        app(SettingsService::class)->save(['mail_from_name' => 'Changed name']);
        (new SendMail($this->message()))->handle(app(OutboundMail::class));

        $email = $transport->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Changed name', $email->getFrom()[0]->getName());
        $this->assertSame(['type' => 'notice', 'domain' => 'example.net'], $this->logLine('Mail sent'));
        $this->assertStringNotContainsString('ada@', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_a_failed_send_is_retried_with_only_the_error_class(): void
    {
        $this->configure();
        $this->failingTransport('Connection could not be established with host "smtp.example.com:587"', 0);
        $job = new SendMail($this->message());

        $this->assertSame([60, 300, 900, 3600], $job->backoff());
        $this->assertSame(5, $job->tries);

        try {
            $job->handle(app(OutboundMail::class));
            $this->fail('The job did not fail.');
        } catch (MailNotSentException $exception) {
            $this->assertSame('TransportException', $exception->getMessage());
        }

        $this->assertSame(['type' => 'notice', 'domain' => 'example.net', 'error' => 'TransportException', 'attempt' => 1], $this->logLine('Mail not sent'));
        $this->assertStringNotContainsString('smtp.example.com', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_a_job_queued_before_mail_was_turned_off_is_dropped(): void
    {
        $transport = $this->fakeTransport();
        $this->configure(['mail' => false]);

        (new SendMail($this->message()))->handle(app(OutboundMail::class));

        $this->assertCount(0, $transport->messages());
        $this->assertSame(['type' => 'notice', 'domain' => 'example.net'], $this->logLine('Mail dropped: outbound email is off'));
    }

    public function test_the_transport_follows_the_encryption(): void
    {
        $this->configure(['smtp_encryption' => 'tls', 'smtp_port' => 465, 'smtp_username' => 'dav', 'smtp_password' => self::PASSWORD]);
        $transport = app(OutboundMail::class)->transport();
        $this->assertStringStartsWith('smtps://', (string) $transport);

        $this->configure(['smtp_encryption' => 'starttls', 'smtp_port' => 587]);
        $starttls = app(OutboundMail::class)->transport();
        $this->assertInstanceOf(EsmtpTransport::class, $starttls);
        $this->assertTrue($starttls->isTlsRequired());
        $this->assertTrue($starttls->isAutoTls());

        $this->configure(['smtp_encryption' => 'none', 'smtp_port' => 25]);
        $none = app(OutboundMail::class)->transport();
        $this->assertInstanceOf(EsmtpTransport::class, $none);
        $this->assertFalse($none->isAutoTls());
        $this->assertFalse($none->isTlsRequired());
    }

    public function test_a_password_sent_unencrypted_to_another_server_is_warned_about(): void
    {
        $warning = 'The SMTP password is sent unencrypted.';
        $this->actingAs($this->admin());

        Livewire::test(EmailPage::class)
            ->fillForm(['smtp_encryption' => 'none'] + $this->form())
            ->assertDontSee($warning)
            ->fillForm(['smtp_password' => self::PASSWORD])
            ->assertSee($warning)
            ->fillForm(['smtp_encryption' => 'starttls'])
            ->assertDontSee($warning)
            ->fillForm(['smtp_encryption' => 'tls'])
            ->assertDontSee($warning)
            ->fillForm(['smtp_encryption' => 'none', 'smtp_host' => 'localhost'])
            ->assertDontSee($warning)
            ->fillForm(['smtp_host' => 'smtp.example.com'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSee($warning);

        $this->assertSame('none', config('nexusdav.mail.smtp.encryption'));
        $this->assertSame(self::PASSWORD, config('nexusdav.mail.smtp.password'));

        // A saved password counts too.
        Livewire::test(EmailPage::class)
            ->assertSee($warning)
            ->fillForm(['smtp_host' => '127.0.0.1'])
            ->assertDontSee($warning);
    }

    public function test_only_this_machine_is_safe_without_encryption(): void
    {
        foreach (['localhost', 'LOCALHOST', '127.0.0.1', '127.1.2.3', '::1', '[::1]', ''] as $host) {
            $this->assertFalse(OutboundMail::sendsPasswordInClear('none', $host), $host);
        }

        foreach (['smtp.example.com', '192.168.1.5', '10.0.0.1', '127.example.com', '::2'] as $host) {
            $this->assertTrue(OutboundMail::sendsPasswordInClear('none', $host), $host);
        }

        $this->assertFalse(OutboundMail::sendsPasswordInClear('starttls', 'smtp.example.com'));
        $this->assertFalse(OutboundMail::sendsPasswordInClear('tls', 'smtp.example.com'));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function configure(array $values = []): void
    {
        app(SettingsService::class)->save($values + $this->form());
    }

    /**
     * @return array<string, mixed>
     */
    private function form(): array
    {
        return [
            'mail' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_encryption' => 'starttls',
            'smtp_username' => '',
            'mail_from_address' => 'dav@example.com',
            'mail_from_name' => 'NexusDAV',
        ];
    }

    private function message(): MailMessage
    {
        return new MailMessage('notice', 'ada@example.net', 'Subject', 'Text');
    }

    private function admin(): User
    {
        return User::factory()->create(['username' => 'root', 'email' => 'root@example.org', 'is_admin' => true, 'is_active' => true]);
    }

    private function sendTestAction(): TestAction
    {
        return TestAction::make('sendTestMail')->schemaComponent('emailActions', 'form');
    }

    private function fakeTransport(): ArrayTransport
    {
        $transport = new ArrayTransport;
        $this->useTransport($transport);

        return $transport;
    }

    private function failingTransport(string $message, int $code): void
    {
        $this->useTransport(new class($message, $code) implements TransportInterface
        {
            public function __construct(private string $error, private int $code) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException($this->error, $this->code);
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        });
    }

    private function useTransport(TransportInterface $transport): void
    {
        $this->app->instance(OutboundMail::class, new class($transport) extends OutboundMail
        {
            public function __construct(private TransportInterface $fake) {}

            public function transport(?int $timeout = null): TransportInterface
            {
                return $this->fake;
            }
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function logLine(string $message): ?array
    {
        foreach ($this->logged as $line) {
            if ($line['message'] === $message) {
                return $line['context'];
            }
        }

        return null;
    }
}
