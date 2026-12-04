<?php

namespace Tests\Feature;

use App\Jobs\SendMail;
use App\Jobs\SendReminder;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\Mail\Reminders;
use App\Services\ServerHealth;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 99: an event's ACTION:EMAIL alarm is mailed to the calendar's owner
 * once, at its time, by a delayed job.
 */
class ReminderMailTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save([
            'mail' => true,
            'smtp_host' => 'smtp.example.com',
            'mail_from_address' => 'dav@example.com',
        ]);
        Bus::fake([SendMail::class, SendReminder::class]);

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['timezone' => 'Europe/Berlin'])->save();
        $this->token = $this->token($this->ada);
    }

    public function test_each_email_alarm_is_one_job_at_its_utc_time(): void
    {
        $alarms = $this->alarm('EMAIL', '-PT15M').$this->alarm('DISPLAY', '-PT5M').$this->alarm('AUDIO', '-PT1M').$this->alarm('EMAIL', '-P1D');
        $this->putEvent('a.ics', $this->event('a', 'DTSTART;TZID=Europe/Berlin:20990110T100000', $alarms))->assertCreated();
        $this->putEvent('b.ics', $this->event('b', 'DTSTART;VALUE=DATE:20990110', $this->alarm('EMAIL', '-PT12H')))->assertCreated();
        $this->putEvent('c.ics', $this->event('c', 'DTSTART;TZID=Europe/Berlin:20990110T100000', $this->alarm('DISPLAY', '-PT15M')))->assertCreated();

        $this->assertSame(['2099-01-09 09:00:00', '2099-01-09 11:00:00', '2099-01-10 08:45:00'], $this->queued());
        $this->assertSame(3, DB::table('calendar_reminders')->count());
    }

    public function test_a_series_queues_the_next_occurrence_and_then_the_one_after(): void
    {
        $this->putEvent('daily.ics', $this->event('daily', "DTSTART:20990110T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3", $this->alarm('EMAIL', '-PT15M')))->assertCreated();
        $this->assertSame(['2099-01-10 09:45:00'], $this->queued());

        $this->travelTo(CarbonImmutable::parse('2099-01-10 09:45:30', 'UTC'));
        $this->jobs()[0]->handle(app(Reminders::class));

        $mail = $this->mails()[0] ?? null;
        $this->assertNotNull($mail);
        $this->assertSame(['ada@example.com', 'Standup'], [$mail->message->to, $mail->message->subject]);
        $this->assertSame("When: 2099-01-10 11:00 (Europe/Berlin)\n\nWhere: Room 4\n\nBring notes.", $mail->message->text);
        $this->assertSame(['2099-01-10 09:45:00', '2099-01-11 09:45:00'], $this->queued());

        // The same job again sends nothing.
        $this->jobs()[0]->handle(app(Reminders::class));
        $this->assertCount(1, $this->mails());
    }

    public function test_an_edit_replaces_the_job_and_a_delete_drops_it(): void
    {
        $this->putEvent('a.ics', $this->event('a', 'DTSTART:20990110T100000Z', $this->alarm('EMAIL', '-PT15M')))->assertCreated();
        $this->putEvent('a.ics', $this->event('a', 'DTSTART:20990110T100000Z', $this->alarm('EMAIL', '-PT30M')))->assertNoContent();
        [$old, $new] = $this->jobs();

        $this->travelTo(CarbonImmutable::parse('2099-01-10 09:30:10', 'UTC'));
        $old->handle(app(Reminders::class));
        $this->assertSame([], $this->mails(), 'The replaced job is a no-op.');
        $new->handle(app(Reminders::class));
        $this->assertCount(1, $this->mails());

        $this->putEvent('b.ics', $this->event('b', 'DTSTART:20990110T120000Z', $this->alarm('EMAIL', '-PT15M')))->assertCreated();
        $this->dav('DELETE', '/dav/calendars/ada/default/b.ics', 'ada', $this->token)->assertNoContent();
        $this->assertSame(0, DB::table('calendar_reminders')->count());

        $this->travelTo(CarbonImmutable::parse('2099-01-10 11:45:00', 'UTC'));
        $this->jobs()[2]->handle(app(Reminders::class));
        $this->assertCount(1, $this->mails());
    }

    public function test_a_job_more_than_15_minutes_late_is_skipped(): void
    {
        Log::spy();
        $this->putEvent('a.ics', $this->event('a', 'DTSTART:20990110T100000Z', $this->alarm('EMAIL', '-PT15M')))->assertCreated();

        $this->travelTo(CarbonImmutable::parse('2099-01-10 10:01:00', 'UTC'));
        $this->jobs()[0]->handle(app(Reminders::class));

        $this->assertSame([], $this->mails());
        $this->assertSame(0, DB::table('calendar_reminders')->count());
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Reminder not sent: too late' && $context === ['type' => 'reminder', 'username' => 'ada'])->once();
    }

    public function test_with_email_off_the_reminder_is_counted_and_the_event_kept(): void
    {
        $event = $this->event('a', 'DTSTART:20990110T100000Z', $this->alarm('EMAIL', '-PT15M'));
        $this->putEvent('a.ics', $event)->assertCreated();
        app(SettingsService::class)->save(['mail' => false]);

        $this->travelTo(CarbonImmutable::parse('2099-01-10 09:45:00', 'UTC'));
        $this->jobs()[0]->handle(app(Reminders::class));

        $this->assertSame([], $this->mails());
        $row = DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_MAIL_NOT_SENT)->sole();
        $this->assertSame(['ada', 'reminders: email off', 1], [$row->username, $row->reason, (int) $row->repeat_count]);
        $data = DB::table('calendarobjects')->where('uri', 'a.ics')->value('calendardata');
        $this->assertStringContainsString('ACTION:EMAIL', is_resource($data) ? (string) stream_get_contents($data) : (string) $data);
    }

    public function test_a_reminder_waiting_for_its_time_is_not_a_waiting_job(): void
    {
        foreach ([now()->getTimestamp(), now()->addDay()->getTimestamp()] as $available) {
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $available, 'created_at' => now()->getTimestamp()]);
        }

        $this->assertSame(1, app(ServerHealth::class)->queue()['waiting']);
    }

    private function putEvent(string $name, string $body): TestResponse
    {
        return $this->putDav('/dav/calendars/ada/default/'.$name, $this->ada, $this->token, $body);
    }

    private function alarm(string $action, string $trigger): string
    {
        return "BEGIN:VALARM\r\nACTION:{$action}\r\nDESCRIPTION:Soon\r\nTRIGGER:{$trigger}\r\nEND:VALARM\r\n";
    }

    private function event(string $uid, string $start, string $alarms): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\n"
            ."{$start}\r\nSUMMARY:Standup\r\nLOCATION:Room 4\r\nDESCRIPTION:Bring notes.\r\n{$alarms}END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * @return list<SendReminder>
     */
    private function jobs(): array
    {
        return Bus::dispatched(SendReminder::class)->values()->all();
    }

    /**
     * The UTC times the reminder jobs were delayed to, sorted.
     *
     * @return list<string>
     */
    private function queued(): array
    {
        $times = array_map(static function (SendReminder $job): string {
            self::assertInstanceOf(DateTimeInterface::class, $job->delay);

            return CarbonImmutable::instance($job->delay)->utc()->format('Y-m-d H:i:s');
        }, $this->jobs());
        sort($times);

        return $times;
    }

    /**
     * @return list<SendMail>
     */
    private function mails(): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === Reminders::TYPE)->values()->all();
    }
}
