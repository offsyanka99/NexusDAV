<?php

namespace Tests\Feature;

use App\Filament\Portal\Account;
use App\Jobs\SendMail;
use App\Models\DiagnosticEvent;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\FactoryReset;
use App\Services\Mail\MailMessage;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\AdminReportTask;
use App\Services\Scheduling\Tasks\AgendaMailTask;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 100: the daily admin summary (counts only) and the opt-in agenda.
 */
class SystemReportMailTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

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
        Bus::fake([SendMail::class]);
        $this->travelTo(CarbonImmutable::parse('2026-11-04 05:30', 'UTC'));
    }

    public function test_the_admin_summary_has_counts_and_no_names_and_goes_to_active_admins(): void
    {
        $root = $this->admin('root');
        app(SettingsService::class)->save(['files_min_free_mb' => 0]);
        $this->admin('off')->forceFill(['is_active' => false])->save();
        $ada = $this->user('ada');
        $this->putDav('/dav/calendars/ada/default/secret.ics', $ada, $this->token($ada), $this->event('secret', 'Secret meeting'))->assertCreated();
        DiagnosticEvent::query()->create([
            'occurred_at' => now(), 'source' => DiagnosticEvent::SOURCE_DAV, 'kind' => DiagnosticEvent::KIND_AUTH_FAILED,
            'ip' => '192.0.2.1', 'username' => 'ada', 'method' => 'PROPFIND', 'path' => '/dav/', 'status' => 401, 'reason' => '', 'repeat_count' => 3, 'bucket' => 0,
        ]);
        DB::table('failed_jobs')->insert(['uuid' => 'u1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $run = app(ScheduledTaskRunner::class)->runNow(new AdminReportTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame('1 summary sent.', $run->summaryText());
        $mails = $this->mails(AdminReportTask::TYPE);
        $this->assertCount(1, $mails);
        $this->assertSame([$root->email, 'Daily server summary'], [$mails[0]->to, $mails[0]->subject]);
        $this->assertSame("In the last 24 hours:\nNew users: 3\nFailed sign-ins: 3\n\nNow:\nFailed jobs: 1\nFree space: OK", $mails[0]->text);
        $this->assertStringNotContainsString('Secret', $mails[0]->text);
        $this->assertStringNotContainsString('ada', $mails[0]->text);
    }

    public function test_with_email_off_both_reports_are_skipped_and_the_history_says_why(): void
    {
        $this->admin('root');
        $this->user('ada')->forceFill(['agenda_mail' => true])->save();
        app(SettingsService::class)->save(['mail' => false]);

        foreach ([new AdminReportTask, new AgendaMailTask] as $task) {
            $run = app(ScheduledTaskRunner::class)->runNow($task, ScheduledTaskRun::TRIGGER_MANUAL);
            $this->assertSame([ScheduledTaskRun::OK, 'Not sent: outbound email is off.'], [$run->status, $run->summaryText()]);
        }

        Bus::assertNotDispatched(SendMail::class);
    }

    public function test_the_agenda_goes_only_to_opted_in_users_with_only_their_items(): void
    {
        $ada = $this->user('ada');
        $ada->forceFill(['agenda_mail' => true, 'timezone' => 'Europe/Berlin'])->save();
        $bob = $this->user('bob');
        $cyd = $this->user('cyd');
        $cyd->forceFill(['agenda_mail' => true])->save();
        $adaToken = $this->token($ada);
        $bobToken = $this->token($bob);

        $this->putDav('/dav/calendars/ada/default/a.ics', $ada, $adaToken, $this->item('VEVENT', 'a', 'Standup', 'DTSTART:20261105T090000Z'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/b.ics', $ada, $adaToken, $this->item('VEVENT', 'b', 'Holiday', 'DTSTART;VALUE=DATE:20261104'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/far.ics', $ada, $adaToken, $this->item('VEVENT', 'far', 'Far away', 'DTSTART:20261120T090000Z'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/t.ics', $ada, $adaToken, $this->item('VTODO', 't', 'Rent', 'DUE;VALUE=DATE:20261101'))->assertCreated();
        $this->putDav('/dav/calendars/bob/default/x.ics', $bob, $bobToken, $this->item('VEVENT', 'x', 'Bob only', 'DTSTART:20261105T090000Z'))->assertCreated();

        $run = app(ScheduledTaskRunner::class)->runNow(new AgendaMailTask, ScheduledTaskRun::TRIGGER_MANUAL);

        // Cyd opted in but has nothing; Bob did not opt in.
        $this->assertSame('1 agenda sent.', $run->summaryText());
        $mails = $this->mails(AgendaMailTask::TYPE);
        $this->assertCount(1, $mails);
        $this->assertSame([$ada->email, 'Your agenda'], [$mails[0]->to, $mails[0]->subject]);
        $this->assertSame(
            "Events of the next seven days\n\nWednesday, Nov 4, 2026\n  All day  Holiday\n\nThursday, Nov 5, 2026\n  10:00  Standup\n\nOverdue tasks\n  Rent (due Nov 1, 2026)",
            $mails[0]->text,
        );
    }

    public function test_the_account_page_turns_the_agenda_on_and_a_factory_reset_drops_it_with_the_user(): void
    {
        $root = $this->admin('root');
        $ada = $this->user('ada');
        $this->assertFalse($ada->refresh()->agenda_mail);

        $this->actingAs($ada);
        Livewire::test(Account::class)
            ->assertSee('Daily agenda by email')
            ->set('data.agenda_mail', true)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertTrue($ada->refresh()->agenda_mail);

        app(FactoryReset::class)->run($root, 'session');
        $this->assertSame(0, User::query()->where('agenda_mail', true)->count());
    }

    private function admin(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['is_admin' => true, 'password' => 'correct horse battery'])->save();

        return $user;
    }

    /**
     * @return list<MailMessage>
     */
    private function mails(string $type): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === $type)
            ->map(fn (SendMail $job) => $job->message)->values()->all();
    }

    private function item(string $component, string $uid, string $summary, string $when): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:{$component}\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\n"
            ."{$when}\r\nSUMMARY:{$summary}\r\nEND:{$component}\r\nEND:VCALENDAR\r\n";
    }
}
