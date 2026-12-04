<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\Occurrence;
use App\Services\Portal\RecurringSeries;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 79a: an event dropped, resized or moved with the keys in the time grid
 * is saved through the store, against the ETag the grid read.
 */
class PortalCalendarDragTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const CALENDAR = '/dav/calendars/ada/default/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00', 'UTC'));

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1', 'timezone' => 'Europe/Berlin'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
        // 10:00 to 11:00 in Berlin.
        $this->putDav(self::CALENDAR.'a.ics', $this->ada, $this->token, $this->timed('a', '20261105T090000Z', '20261105T100000Z'))->assertCreated();
    }

    public function test_the_grid_marks_the_events_the_user_may_move_with_the_etag_it_read(): void
    {
        $bob = $this->user('bob');
        $this->putDav('/dav/calendars/bob/default/b.ics', $bob, $this->token($bob), $this->timed('b', '20261105T120000Z', '20261105T130000Z', 'Bob only'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $etag = $this->occurrence('a.ics')->etag;

        $html = Livewire::test(Calendar::class)->html();

        $this->assertSame('"'.$this->storedEtag('a.ics').'"', $etag);
        $this->assertStringContainsString('data-move="'.e(json_encode(['calendar' => $this->calendarId($this->ada), 'uri' => 'a.ics', 'recurrence' => null, 'etag' => $etag])).'"', $html);
        $this->assertSame(1, substr_count($html, 'data-move='), 'A read-only share offers nothing to move.');
        $this->assertSame(1, substr_count($html, '<span data-resize'));
        $this->assertStringContainsString('aria-describedby="calendar-move-hint"', $html);
        $this->assertStringContainsString('data-drop-date="2026-11-05"', $html);
    }

    public function test_the_all_day_row_and_the_month_view_move_events_by_day(): void
    {
        $this->putDav(self::CALENDAR.'trip.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:trip\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:20261106\r\nDTEND;VALUE=DATE:20261108\r\nSUMMARY:Trip\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();
        $trip = e(json_encode(['calendar' => $this->calendarId($this->ada), 'uri' => 'trip.ics', 'recurrence' => null, 'etag' => $this->quoted('trip.ics')]));

        $week = Livewire::test(Calendar::class)->html();
        $this->assertStringContainsString('data-drop="day" data-drop-date="2026-11-06"', $week);
        $this->assertStringContainsString('data-drop="timed" data-drop-date="2026-11-06"', $week);
        // The trip is drawn on both its days, each piece movable.
        $this->assertSame(2, substr_count($week, 'data-move="'.$trip.'" aria-describedby="calendar-move-day-hint"'));

        $month = Livewire::test(Calendar::class)->call('setView', 'month')->html();
        $this->assertStringContainsString('data-drop="day" data-drop-date="2026-11-30"', $month);
        $this->assertStringContainsString('id="calendar-move-day-hint"', $month);
        $this->assertSame(2, substr_count($month, 'data-move="'.$trip.'"'));
        $this->assertStringContainsString('aria-describedby="calendar-move-day-hint"', $month);

        // The Month view moves a timed event by days only; its time of day stays.
        $this->move('a.ics', ['days' => 7])->assertNotified('Event saved');
        $body = $this->ics('a.ics');
        $this->assertStringContainsString('DTSTART:20261112T090000Z', $body);
        $this->assertStringContainsString('DTEND:20261112T100000Z', $body);
    }

    public function test_a_drop_moves_the_event_by_days_and_minutes_and_a_client_reads_it(): void
    {
        $before = $this->syncToken(self::CALENDAR, $this->ada, $this->token);

        $this->move('a.ics', ['days' => 1, 'minutes' => 30])->assertNotified('Event saved');

        $body = $this->ics('a.ics');
        $this->assertStringContainsString('DTSTART:20261106T093000Z', $body);
        $this->assertStringContainsString('DTEND:20261106T103000Z', $body);
        $this->assertStringContainsString('SUMMARY:Planning', $body);
        $this->assertSame(['a.ics'], $this->syncedSince(self::CALENDAR, $this->ada, $this->token, $before));
    }

    public function test_a_resize_moves_only_the_end_and_never_below_a_quarter_hour(): void
    {
        $this->move('a.ics', ['end' => 45])->assertNotified('Event saved');
        $body = $this->ics('a.ics');
        $this->assertStringContainsString('DTSTART:20261105T090000Z', $body);
        $this->assertStringContainsString('DTEND:20261105T104500Z', $body);

        $this->move('a.ics', ['end' => -600]);
        $this->assertStringContainsString('DTEND:20261105T091500Z', $this->ics('a.ics'));
    }

    public function test_a_move_keeps_the_local_time_across_summer_time_and_an_all_day_event_moves_by_days(): void
    {
        $berlin = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\n"
            ."BEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n"
            ."BEGIN:VEVENT\r\nUID:dst\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20260327T090000\r\nDTEND;TZID=Europe/Berlin:20260327T100000\r\nSUMMARY:Stand-up\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'dst.ics', $this->ada, $this->token, $berlin)->assertCreated();
        $this->putDav(self::CALENDAR.'trip.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:trip\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:20261107\r\nDTEND;VALUE=DATE:20261110\r\nSUMMARY:Trip\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();

        $this->move('dst.ics', ['days' => 3], $this->quoted('dst.ics'));
        $this->move('trip.ics', ['days' => -2, 'minutes' => 30], $this->quoted('trip.ics'));

        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260330T090000', $this->ics('dst.ics'));
        $trip = $this->ics('trip.ics');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20261105', $trip);
        $this->assertStringContainsString('DTEND;VALUE=DATE:20261108', $trip);
    }

    public function test_a_change_on_a_phone_since_the_grid_was_drawn_is_not_overwritten(): void
    {
        $etag = $this->occurrence('a.ics')->etag;
        $this->putDav(self::CALENDAR.'a.ics', $this->ada, $this->token, $this->timed('a', '20261105T150000Z', '20261105T160000Z', 'From the phone'))->assertNoContent();

        $this->move('a.ics', ['days' => 1], $etag)
            ->assertNotified('This item was changed on another device. Reload to see the new version.');

        $this->assertStringContainsString('DTSTART:20261105T150000Z', $this->ics('a.ics'));
    }

    public function test_a_read_only_share_refuses_a_move(): void
    {
        $bob = $this->user('bob');
        $this->putDav('/dav/calendars/bob/default/b.ics', $bob, $this->token($bob), $this->timed('b', '20261105T120000Z', '20261105T130000Z', 'Bob only'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $etag = '"'.$this->storedEtag('b.ics').'"';

        Livewire::test(Calendar::class)
            ->callAction('moveEvent', arguments: ['calendar' => $this->calendarId($bob), 'uri' => 'b.ics', 'etag' => $etag, 'days' => 1])
            ->assertNotified('This calendar is read-only.');

        $this->assertSame($etag, '"'.$this->storedEtag('b.ics').'"');
    }

    public function test_a_recurring_event_asks_which_occurrences_and_moves_them(): void
    {
        $this->putDav(self::CALENDAR.'w.ics', $this->ada, $this->token, str_replace(['UID:a', 'SUMMARY:Planning'], ['UID:w', "RRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Daily"], $this->timed('a', '20261105T090000Z', '20261105T100000Z')))->assertCreated();
        $arguments = ['calendar' => $this->calendarId($this->ada), 'uri' => 'w.ics', 'recurrence' => '20261106T090000Z', 'etag' => $this->quoted('w.ics'), 'minutes' => 60];

        Livewire::test(Calendar::class)
            ->mountAction('moveEvent', $arguments)
            ->assertActionMounted('moveEvent')
            ->assertMountedActionModalSee(['This occurrence', 'This and the following', 'All occurrences'])
            ->fillForm(['scope' => RecurringSeries::ONE])
            ->callMountedAction()
            ->assertNotified('Event saved');

        $body = $this->ics('w.ics');
        $this->assertStringContainsString('RECURRENCE-ID:20261106T090000Z', $body);
        $this->assertStringContainsString('DTSTART:20261106T100000Z', $body);

        Livewire::test(Calendar::class)
            ->mountAction('moveEvent', [...$arguments, 'recurrence' => '20261107T090000Z', 'etag' => $this->quoted('w.ics'), 'minutes' => -60])
            ->fillForm(['scope' => RecurringSeries::ALL])
            ->callMountedAction()
            ->assertNotified('Event saved');

        $body = $this->ics('w.ics');
        $this->assertStringContainsString('DTSTART:20261105T080000Z', $body);
        // The occurrence moved on its own keeps its own time.
        $this->assertStringContainsString('RECURRENCE-ID:20261106T080000Z', $body);
        $this->assertStringContainsString('DTSTART:20261106T100000Z', $body);
    }

    /**
     * @param  array<string, int>  $change
     */
    private function move(string $uri, array $change, ?string $etag = null): mixed
    {
        return Livewire::test(Calendar::class)
            ->callAction('moveEvent', arguments: ['calendar' => $this->calendarId($this->ada), 'uri' => $uri, 'etag' => $etag ?? $this->quoted($uri), ...$change]);
    }

    private function occurrence(string $uri): Occurrence
    {
        $list = app(CalendarReader::class)->between($this->ada, CarbonImmutable::parse('2026-11-02', 'Europe/Berlin'), CarbonImmutable::parse('2026-11-09', 'Europe/Berlin'));

        foreach ($list->occurrences as $occurrence) {
            if ($occurrence->uri === $uri) {
                return $occurrence;
            }
        }

        $this->fail('No occurrence of '.$uri.'.');
    }

    private function quoted(string $uri): string
    {
        return (string) $this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->headers->get('ETag');
    }

    private function storedEtag(string $uri): string
    {
        return (string) DB::table('calendarobjects')->where('uri', $uri)->value('etag');
    }

    private function ics(string $uri): string
    {
        return $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
    }

    private function timed(string $uid, string $start, string $end, string $summary = 'Planning'): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:$start\r\nDTEND:$end\r\nSUMMARY:$summary\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }
}
