<?php

namespace Tests\Feature;

use App\Filament\Pages\Diagnostics;
use App\Filament\Widgets\AttentionWidget;
use App\Filament\Widgets\Diagnostics\MailQueueTable;
use App\Filament\Widgets\ServerStatusWidget;
use App\Jobs\CountUserStorage;
use App\Jobs\SendMail;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\DiagnosticEventWriter;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailQueue;
use App\Services\Mail\OutboundMail;
use App\Services\Mail\ShareMail;
use App\Services\SettingsService;
use Exception;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PR 101: the mail on the queue in Diagnostics, the Email entry on the
 * Dashboard, and the failed-mail line in Needs attention.
 */
class MailQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['mail' => true, 'smtp_host' => 'smtp.example.com', 'mail_from_address' => 'dav@example.com']);

        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));
    }

    public function test_waiting_retrying_failed_and_not_sent_mail_are_listed_by_domain(): void
    {
        $this->queueMail('ada@example.net');
        $this->queueMail('bob@example.org');
        DB::table('jobs')->orderByDesc('id')->limit(1)->update(['attempts' => 1, 'available_at' => now()->addMinutes(5)->getTimestamp()]);
        $this->failJob(new SendMail($this->message('cy@example.com')));
        Queue::connection('database')->push(new CountUserStorage(1, 'root'));
        $this->failJob(new CountUserStorage(1, 'root'));
        app(DiagnosticEventWriter::class)->recordMailNotSent('root', DiagnosticEvent::REASON_REMINDERS_MAIL_OFF, 3);

        $this->assertSame(['waiting' => 1, 'retrying' => 1, 'failed' => 1], app(MailQueue::class)->counts());

        $rows = app(MailQueue::class)->rows();
        $this->assertCount(4, $rows);
        $this->assertEqualsCanonicalizing(['example.net', 'example.org', 'example.com', ''], array_column($rows, 'domain'));
        $this->assertSame(3, collect($rows)->firstWhere('state', MailQueue::NOT_SENT)['count']);

        Livewire::test(MailQueueTable::class)
            ->assertSee('1 waiting, 1 waiting to try again, 1 failed.')
            ->assertSee('example.net')
            ->assertSee('Waiting to try again')
            ->assertSee('Failed')
            ->assertSee('Not sent: email is off')
            ->assertSee('Reminder')
            ->assertSee('Share notice')
            ->assertDontSee('ada@')
            ->assertDontSee('bob@')
            ->assertDontSee('cy@')
            ->assertDontSee('Subject text')
            ->assertDontSee('Body text');

        $this->get(Diagnostics::getUrl())->assertOk()->assertSee('Mail');
    }

    public function test_a_failed_mail_can_be_retried(): void
    {
        $uuid = $this->failJob(new SendMail($this->message('ada@example.net')));

        Livewire::test(MailQueueTable::class)
            ->callAction(TestAction::make('retry')->table('failed-'.$uuid))
            ->assertNotified('The mail is back on the queue');

        $this->assertSame(['waiting' => 1, 'retrying' => 0, 'failed' => 0], app(MailQueue::class)->counts());
    }

    public function test_a_failed_mail_can_be_deleted(): void
    {
        $uuid = $this->failJob(new SendMail($this->message('ada@example.net')));

        Livewire::test(MailQueueTable::class)
            ->callAction(TestAction::make('delete')->table('failed-'.$uuid))
            ->assertNotified('Failed mail deleted');

        $this->assertSame(0, app(MailQueue::class)->failedCount());
    }

    public function test_another_failed_job_is_not_retried_or_deleted_as_mail(): void
    {
        $uuid = $this->failJob(new CountUserStorage(1, 'root'));

        $this->assertFalse(app(MailQueue::class)->retry($uuid));
        $this->assertFalse(app(MailQueue::class)->delete($uuid));
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_the_email_entry_is_off_never_sent_last_sent_or_unavailable(): void
    {
        Livewire::test(ServerStatusWidget::class)->assertSee('Email')->assertSee('No message sent yet');

        OutboundMail::recordSent();
        Livewire::test(ServerStatusWidget::class)->assertSee('Last sent')->assertDontSee('No message sent yet');

        $this->checkFails(OutboundMail::SIGN_IN);
        Livewire::test(ServerStatusWidget::class)
            ->callAction('checkMail')
            ->assertNotified('The sign-in was refused.')
            ->assertSee('Unavailable')
            ->assertDontSee('smtp.example.com');

        $this->checkFails(null);
        Livewire::test(ServerStatusWidget::class)
            ->callAction('checkMail')
            ->assertNotified('The mail server answered and accepted the sign-in')
            ->assertDontSee('Unavailable');

        app(SettingsService::class)->save(['mail' => false]);
        Livewire::test(ServerStatusWidget::class)
            ->assertSee('Off')
            ->assertActionHidden('checkMail');
    }

    public function test_failed_mail_needs_attention(): void
    {
        Livewire::test(AttentionWidget::class)->assertDontSee('failed to send');

        $this->failJob(new SendMail($this->message('ada@example.net')));

        Livewire::test(AttentionWidget::class)
            ->assertSee('1 email failed to send')
            ->assertSee(Diagnostics::getUrl(), false);
    }

    public function test_health_stays_ok_while_the_mail_server_is_down(): void
    {
        $this->checkFails(OutboundMail::CONNECT);
        $this->failJob(new SendMail($this->message('ada@example.net')));

        $this->get('/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_the_queued_mail_is_encrypted(): void
    {
        $this->queueMail('ada@example.net');
        $uuid = $this->failJob(new SendMail($this->message('bob@example.org')));

        foreach ([DB::table('jobs')->value('payload'), DB::table('failed_jobs')->value('payload')] as $payload) {
            foreach (['ada@', 'bob@', 'example.net', 'example.org', 'Subject text', 'Body text'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $payload);
            }
        }

        $this->assertEqualsCanonicalizing(['example.net', 'example.org'], array_column(app(MailQueue::class)->rows(), 'domain'));
        $this->assertTrue(app(MailQueue::class)->retry($uuid));
        $this->assertSame(['waiting' => 2, 'retrying' => 0, 'failed' => 0], app(MailQueue::class)->counts());
    }

    public function test_a_mail_queued_before_encryption_is_still_listed_and_retried(): void
    {
        $uuid = $this->failJob(new SendMail($this->message('ada@example.net')));
        $this->rewriteCommand($uuid, serialize(new SendMail($this->message('ada@example.net'))));

        $this->assertSame(['example.net'], array_column(app(MailQueue::class)->rows(), 'domain'));
        $this->assertTrue(app(MailQueue::class)->retry($uuid));
        $this->assertSame(['waiting' => 1, 'retrying' => 0, 'failed' => 0], app(MailQueue::class)->counts());
    }

    public function test_a_mail_that_no_longer_decrypts_can_be_deleted(): void
    {
        $uuid = $this->failJob(new SendMail($this->message('ada@example.net')));
        $this->rewriteCommand($uuid, (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encrypt('anything'));

        $rows = app(MailQueue::class)->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(['', ''], [$rows[0]['type'], $rows[0]['domain']]);
        $this->assertTrue(app(MailQueue::class)->delete($uuid));
        $this->assertSame(0, app(MailQueue::class)->failedCount());
    }

    private function message(string $to): MailMessage
    {
        return new MailMessage(ShareMail::TYPE, $to, 'Subject text', 'Body text');
    }

    private function rewriteCommand(string $uuid, string $command): void
    {
        $payload = json_decode((string) DB::table('failed_jobs')->where('uuid', $uuid)->value('payload'), true);
        $payload['data']['command'] = $command;
        DB::table('failed_jobs')->where('uuid', $uuid)->update(['payload' => json_encode($payload)]);
    }

    private function queueMail(string $to): void
    {
        Queue::connection('database')->push(new SendMail($this->message($to)));
    }

    /**
     * Puts the job on the failed list, as the worker does after the last
     * try. Returns its UUID.
     */
    private function failJob(object $job): string
    {
        $before = (int) DB::table('jobs')->max('id');
        Queue::connection('database')->push($job);
        $row = DB::table('jobs')->where('id', '>', $before)->sole();
        DB::table('jobs')->where('id', $row->id)->delete();

        app('queue.failer')->log('database', 'default', (string) $row->payload, new Exception('TransportException'));

        return (string) json_decode((string) $row->payload, true)['uuid'];
    }

    private function checkFails(?string $result): void
    {
        $this->app->instance(OutboundMail::class, new class($result) extends OutboundMail
        {
            public function __construct(private ?string $result) {}

            public function check(): ?string
            {
                return $this->result;
            }
        });
    }
}
