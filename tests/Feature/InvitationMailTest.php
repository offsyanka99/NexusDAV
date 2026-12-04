<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Jobs\SendMail;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\Dav\CalendarBackend;
use App\Services\Mail\Invitations;
use App\Services\Portal\Import\CollectionImport;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Symfony\Component\Mime\Address;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 98: iTIP invitations by email to attendees outside the server, for
 * events whose organizer is the user writing them.
 */
class InvitationMailTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private User $ada;

    private string $token;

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

        $this->ada = $this->user('ada');
        $this->token = $this->token($this->ada);
        $this->user('bob');
    }

    public function test_a_new_event_invites_external_attendees_only(): void
    {
        $this->putDav('/dav/calendars/ada/default/plan.ics', $this->ada, $this->token, $this->invite('plan', [
            'mailto:ada@example.com',
            'mailto:BOB@example.com',
            'mailto:carol@outside.test',
            ['mailto:dave@outside.test', 'SCHEDULE-AGENT=CLIENT'],
        ], alarm: true))->assertCreated();

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $message = $mails[0]->message;
        $this->assertSame(['carol@outside.test', 'Invitation: Planning', 'ada@example.com', 'REQUEST'], [$message->to, $message->subject, $message->replyTo, $message->method]);
        $this->assertSame(
            "Ada invites you to \"Planning\".\n\nWhen: 2099-01-01 10:00 (UTC)\n\nWhere: Room 4\n\n"
            ."Open the attached invitation in your calendar app to add the event and answer.\n\nReplies to this email go to ada@example.com.",
            $message->text,
        );
        $this->assertStringContainsString("METHOD:REQUEST\r\n", (string) $message->calendar);
        $this->assertStringNotContainsString('VALARM', (string) $message->calendar);

        // The stored event is the one the client sent.
        $data = DB::table('calendarobjects')->where('uri', 'plan.ics')->value('calendardata');
        $stored = is_resource($data) ? (string) stream_get_contents($data) : (string) $data;
        $this->assertStringNotContainsString('METHOD', $stored);
        $this->assertStringContainsString('VALARM', $stored);

        // The mail is text with the invitation as its alternative.
        $raw = $message->toEmail(new Address('dav@example.com'))->toString();
        $this->assertStringContainsString('multipart/alternative', $raw);
        $this->assertMatchesRegularExpression('/Content-Type: text\/calendar;\s+charset=utf-8;\s+method=REQUEST/', $raw);
    }

    public function test_only_a_significant_change_mails_everyone_again(): void
    {
        $path = '/dav/calendars/ada/default/plan.ics';
        $this->putDav($path, $this->ada, $this->token, $this->invite('plan', ['mailto:carol@outside.test']))->assertCreated();

        // A color or a category is the organizer's own business.
        $this->putDav($path, $this->ada, $this->token, $this->invite('plan', ['mailto:carol@outside.test'], extra: "COLOR:red\r\nCATEGORIES:Work\r\n"))->assertNoContent();
        $this->assertCount(1, $this->mails());

        $this->putDav($path, $this->ada, $this->token, $this->invite('plan', ['mailto:carol@outside.test'], start: '20990102T100000Z'))->assertNoContent();
        $this->assertSame(['carol@outside.test Updated invitation: Planning'], $this->sent(1));

        // An added attendee alone gets the invitation; a removed one a cancellation.
        $this->putDav($path, $this->ada, $this->token, $this->invite('plan', ['mailto:erin@outside.test'], start: '20990102T100000Z'))->assertNoContent();
        $this->assertSame(['erin@outside.test Invitation: Planning', 'carol@outside.test Cancelled: Planning'], $this->sent(2));
        $cancel = $this->mails()[3]->message;
        $this->assertSame('CANCEL', $cancel->method);
        $this->assertStringContainsString("STATUS:CANCELLED\r\n", (string) $cancel->calendar);
        $this->assertStringContainsString("SEQUENCE:1\r\n", (string) $cancel->calendar);

        $this->dav('DELETE', $path, 'ada', $this->token)->assertNoContent();
        $this->assertSame(['erin@outside.test Cancelled: Planning'], $this->sent(4));
    }

    public function test_a_move_between_the_organizers_calendars_sends_nothing(): void
    {
        app(CalendarBackend::class)->createCollection('principals/ada', 'work', 'Work', null, '#10B981', ['VEVENT']);
        $this->putDav('/dav/calendars/ada/default/plan.ics', $this->ada, $this->token, $this->invite('plan', ['mailto:carol@outside.test']))->assertCreated();

        $this->dav('MOVE', '/dav/calendars/ada/default/plan.ics', 'ada', $this->token, ['Destination' => 'http://localhost/dav/calendars/ada/work/plan.ics'])->assertCreated();

        $this->assertCount(1, $this->mails());
    }

    public function test_events_the_user_does_not_organize_or_that_are_over_send_nothing(): void
    {
        $this->putDav('/dav/calendars/ada/default/a.ics', $this->ada, $this->token, $this->invite('a', ['mailto:carol@outside.test'], organizer: 'mailto:mallory@outside.test'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/b.ics', $this->ada, $this->token, $this->invite('b', ['mailto:carol@outside.test'], organizer: 'mailto:bob@example.com'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/c.ics', $this->ada, $this->token, $this->invite('c', ['mailto:carol@outside.test'], start: '20000101T100000Z'))->assertCreated();

        $file = tmpfile();
        $this->assertNotFalse($file);
        fwrite($file, $this->invite('d', ['mailto:carol@outside.test']));
        rewind($file);
        app(CollectionImport::class)->calendar($this->ada, $this->calendarId($this->ada), $file, false);
        $this->assertTrue(DB::table('calendarobjects')->where('uid', 'd')->exists());

        $this->assertSame([], $this->mails());
    }

    public function test_with_email_off_the_write_succeeds_and_the_skip_is_counted(): void
    {
        app(SettingsService::class)->save(['mail' => false]);
        $path = '/dav/calendars/ada/default/plan.ics';

        $this->putDav($path, $this->ada, $this->token, $this->invite('plan', ['mailto:carol@outside.test', 'mailto:erin@outside.test']))->assertCreated();
        $this->dav('DELETE', $path, 'ada', $this->token)->assertNoContent();

        Bus::assertNotDispatched(SendMail::class);
        $row = DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_MAIL_NOT_SENT)->sole();
        $this->assertSame(['mail', 'ada', 'invitations: email off', 4], [$row->source, $row->username, $row->reason, (int) $row->repeat_count]);

        // The portal says so after the save.
        $this->putDav($path, $this->ada, $this->token, $this->invite('plan', ['mailto:carol@outside.test']))->assertCreated();
        app(Invitations::class)->takeUnsent();
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
        $etag = (string) DB::table('calendarobjects')->where('uri', 'plan.ics')->value('etag');

        Livewire::test(Calendar::class)
            ->callAction('deleteEvent', arguments: ['calendar' => $this->calendarId($this->ada), 'uri' => 'plan.ics', 'etag' => '"'.$etag.'"'])
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()->warning()->title('Invitations were not sent: outbound email is off.'));
        $this->assertFalse(DB::table('calendarobjects')->where('uri', 'plan.ics')->exists());
    }

    public function test_the_hourly_cap_logs_the_count_without_addresses(): void
    {
        Log::spy();
        $attendees = array_map(static fn (int $i): string => 'mailto:guest'.$i.'@outside.test', range(1, Invitations::PER_HOUR + 1));

        $this->putDav('/dav/calendars/ada/default/big.ics', $this->ada, $this->token, $this->invite('big', $attendees))->assertCreated();

        $this->assertCount(Invitations::PER_HOUR, $this->mails());
        Log::shouldHaveReceived('notice')->withArgs(fn (string $message, array $context): bool => $message === 'Mail not sent: hourly limit of invitations'
            && $context === ['type' => 'invitation', 'username' => 'ada', 'over' => 1])->once();
    }

    /**
     * @param  list<string|array{string, string}>  $attendees
     */
    private function invite(string $uid, array $attendees, string $start = '20990101T100000Z', string $organizer = 'mailto:ada@example.com', string $extra = '', bool $alarm = false): string
    {
        $lines = '';

        foreach ($attendees as $attendee) {
            [$address, $parameter] = is_array($attendee) ? $attendee : [$attendee, ''];
            $lines .= 'ATTENDEE'.($parameter !== '' ? ';'.$parameter : '').':'.$address."\r\n";
        }

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\n"
            ."DTSTART:{$start}\r\nDURATION:PT1H\r\nSUMMARY:Planning\r\nLOCATION:Room 4\r\nORGANIZER:{$organizer}\r\n{$lines}{$extra}"
            .($alarm ? "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Soon\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\n" : '')
            ."END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * @return list<SendMail>
     */
    private function mails(): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === Invitations::TYPE)->values()->all();
    }

    /**
     * Recipient and subject of the mails after the first $skip.
     *
     * @return list<string>
     */
    private function sent(int $skip): array
    {
        return array_map(static fn (SendMail $job): string => $job->message->to.' '.$job->message->subject, array_slice($this->mails(), $skip));
    }
}
