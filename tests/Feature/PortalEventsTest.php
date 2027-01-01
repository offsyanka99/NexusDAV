<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Portal\Cards\UpcomingEventsCard;
use App\Portal\PortalState;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\SharingService;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Holidays\HolidayEvents;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 53: create, edit and delete single events in the portal, and search.
 */
class PortalEventsTest extends TestCase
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

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_create_edit_and_delete_reach_a_dav_client(): void
    {
        $before = $this->syncToken(self::CALENDAR, $this->ada, $this->token);

        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: [
                'title' => 'Dentist', 'all_day' => false, 'start' => '2026-11-05 10:00:00', 'end' => '2026-11-05 11:00:00',
                'location' => 'Main St', 'description' => 'Bring card', 'calendar' => $this->calendarId($this->ada),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Event created')
            ->assertSee('Dentist');

        $uri = (string) DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada))->value('uri');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.ics$/', $uri);
        $this->assertSame([$uri], $this->syncedSince(self::CALENDAR, $this->ada, $this->token, $before));
        $body = $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Dentist', $body);
        $this->assertStringContainsString('DTSTART:20261105T100000Z', $body);
        $this->assertStringContainsString('LOCATION:Main St', $body);
        $this->assertStringContainsString('UID:'.substr($uri, 0, -4), $body);

        $arguments = ['calendar' => $this->calendarId($this->ada), 'uri' => $uri];
        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->assertSchemaStateSet(['title' => 'Dentist', 'start' => '2026-11-05 10:00', 'location' => 'Main St'])
            ->fillForm(['title' => 'Dentist (moved)', 'start' => '2026-11-06 15:00:00', 'end' => '2026-11-06 15:30:00'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Event saved');

        $body = $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Dentist (moved)', $body);
        $this->assertStringContainsString('DTSTART:20261106T150000Z', $body);
        $this->assertStringContainsString('SEQUENCE:1', $body);

        $etag = (string) $this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->headers->get('ETag');
        Livewire::test(Calendar::class)
            ->callAction('deleteEvent', arguments: [...$arguments, 'etag' => $etag])
            ->assertNotified('Event deleted');

        $this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertNotFound();
    }

    public function test_a_new_event_has_the_users_default_length_and_the_end_follows_the_start(): void
    {
        // 09:00 now: the dialog starts at the next full hour, one hour long by default.
        Livewire::test(Calendar::class)
            ->mountAction('createEvent')
            ->assertSchemaStateSet(['start' => '2026-11-04 10:00', 'end' => '2026-11-04 11:00'])
            // Moving the start moves the end as far.
            ->fillForm(['start' => '2026-11-04 14:30'])
            ->assertSchemaStateSet(['end' => '2026-11-04 15:30'])
            // A longer event keeps its length when the start moves again.
            ->fillForm(['end' => '2026-11-04 17:00'])
            ->fillForm(['start' => '2026-11-05 09:00'])
            ->assertSchemaStateSet(['end' => '2026-11-05 11:30'])
            // An end before the start gives the default length again.
            ->fillForm(['end' => '2026-11-05 08:00'])
            ->fillForm(['start' => '2026-11-05 12:00'])
            ->assertSchemaStateSet(['end' => '2026-11-05 13:00'])
            // All-day dates keep their number of days.
            ->fillForm(['all_day' => true, 'start_date' => '2026-11-04', 'end_date' => '2026-11-06'])
            ->fillForm(['start_date' => '2026-11-10'])
            ->assertSchemaStateSet(['end_date' => '2026-11-12']);

        $this->ada->forceFill(['default_event_minutes' => 30])->save();
        Livewire::test(Calendar::class)
            ->mountAction('createEvent')
            ->assertSchemaStateSet(['start' => '2026-11-04 10:00', 'end' => '2026-11-04 10:30']);

        // Editing moves the end with the start too, keeping the stored length.
        $this->putDav(self::CALENDAR.'e.ics', $this->ada, $this->token, str_replace('SUMMARY:', "DTEND:20261102T143000Z\r\nSUMMARY:", $this->event('e', 'Standup')))->assertCreated();
        Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'e.ics'])
            ->assertSchemaStateSet(['start' => '2026-11-02 13:00', 'end' => '2026-11-02 14:30'])
            ->fillForm(['start' => '2026-11-06 08:00'])
            ->assertSchemaStateSet(['end' => '2026-11-06 09:30']);
    }

    public function test_a_double_clicked_spot_opens_the_new_event_dialog_there(): void
    {
        // The time grid: a clicked slot starts the event there, with the default length.
        Livewire::test(Calendar::class)
            ->mountAction('createEvent', ['date' => '2026-11-06', 'all_day' => false, 'minutes' => 810])
            ->assertSchemaStateSet(['all_day' => false, 'start' => '2026-11-06 13:30', 'end' => '2026-11-06 14:30', 'start_date' => '2026-11-06']);

        // A slot near the end of the day stays within it.
        Livewire::test(Calendar::class)
            ->mountAction('createEvent', ['date' => '2026-11-06', 'minutes' => 1500])
            ->assertSchemaStateSet(['start' => '2026-11-06 23:00']);

        // A Month view or all-day row day makes a one-day all-day event.
        Livewire::test(Calendar::class)
            ->mountAction('createEvent', ['date' => '2026-11-06', 'all_day' => true])
            ->assertSchemaStateSet(['all_day' => true, 'start_date' => '2026-11-06', 'end_date' => '2026-11-06']);

        // The user's default length applies.
        $this->ada->forceFill(['default_event_minutes' => 30])->save();
        Livewire::test(Calendar::class)
            ->mountAction('createEvent', ['date' => '2026-11-06', 'minutes' => 600])
            ->assertSchemaStateSet(['start' => '2026-11-06 10:00', 'end' => '2026-11-06 10:30']);

        // A malformed date opens the usual dialog instead of failing.
        foreach (['not-a-date', '2026-13-45', ['2026-11-06']] as $date) {
            Livewire::test(Calendar::class)
                ->mountAction('createEvent', ['date' => $date, 'all_day' => true])
                ->assertSchemaStateSet(['all_day' => false, 'start' => '2026-11-04 10:00']);
        }
    }

    public function test_a_double_click_on_a_daylight_saving_day_keeps_the_clicked_time(): void
    {
        // Berlin leaves summer time at 03:00 on October 25, 2026.
        $this->ada->forceFill(['timezone' => 'Europe/Berlin'])->save();

        // 10:00 in Berlin (UTC+1 by then) is 09:00 UTC, the state the picker holds.
        Livewire::test(Calendar::class)
            ->mountAction('createEvent', ['date' => '2026-10-25', 'all_day' => false, 'minutes' => 600])
            ->assertSchemaStateSet(['start' => '2026-10-25 09:00', 'end' => '2026-10-25 10:00']);
    }

    public function test_closing_the_edit_dialog_with_the_x_closes_the_details_too(): void
    {
        $this->putDav(self::CALENDAR.'x.ics', $this->ada, $this->token, $this->event('x', 'Closing'))->assertCreated();
        $arguments = ['calendar' => $this->calendarId($this->ada), 'uri' => 'x.ics', 'etag' => '"'.DB::table('calendarobjects')->where('uri', 'x.ics')->value('etag').'"'];

        foreach (['editEvent', 'deleteEvent'] as $name) {
            $page = Livewire::test(Calendar::class)
                ->mountAction('viewEvent', ['calendar' => $arguments['calendar'], 'uri' => 'x.ics'])
                ->mountAction([['name' => 'viewEvent', 'arguments' => []], ['name' => $name, 'arguments' => $arguments]]);

            // The X button unmounts with the action's own close setting.
            $page->call('unmountAction')->assertActionNotMounted();
        }
    }

    public function test_all_day_events_and_the_users_time_zone(): void
    {
        $this->ada->forceFill(['timezone' => 'Asia/Tokyo'])->save();

        // The picker works in the user's zone (FilamentTimezone) and hands the action UTC.
        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: ['title' => 'Tokyo call', 'all_day' => false, 'start' => '2026-11-05 10:00:00', 'end' => '2026-11-05 10:30:00', 'calendar' => $this->calendarId($this->ada)])
            ->assertHasNoActionErrors()
            ->assertSee('10:00 – 10:30');
        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: ['title' => 'Trip', 'all_day' => true, 'start_date' => '2026-11-07', 'end_date' => '2026-11-09', 'calendar' => $this->calendarId($this->ada)])
            ->assertHasNoActionErrors();

        $bodies = DB::table('calendarobjects')->pluck('calendardata')->map(fn ($data): string => is_resource($data) ? (string) stream_get_contents($data) : (string) $data)->implode("\n");
        // 10:00 in Tokyo is kept in the user's zone, with its VTIMEZONE; an all-day event ends the day after its last day.
        $this->assertStringContainsString('DTSTART;TZID=Asia/Tokyo:20261105T100000', $bodies);
        $this->assertStringContainsString("BEGIN:VTIMEZONE\r\nTZID:Asia/Tokyo", $bodies);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20261107', $bodies);
        $this->assertStringContainsString('DTEND;VALUE=DATE:20261110', $bodies);

        $call = (string) DB::table('item_index')->where('title', 'Tokyo call')->value('uri');
        Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => $call])
            ->assertSchemaStateSet(['timezone' => 'Asia/Tokyo', 'start' => '2026-11-05 01:00'])
            // Moving the event to New York keeps the moment and writes it there.
            ->setActionData(['timezone' => 'America/New_York'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $moved = BinaryValue::toString(DB::table('calendarobjects')->where('uri', $call)->value('calendardata'));
        $this->assertStringContainsString('DTSTART;TZID=America/New_York:20261104T200000', $moved);
        $this->assertStringContainsString('TZID:America/New_York', $moved);
        $this->assertStringNotContainsString('Asia/Tokyo', $moved, 'The zone the event left is dropped.');

        $trip = (string) DB::table('item_index')->where('title', 'Trip')->value('uri');
        Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => $trip])
            ->assertSchemaStateSet(['all_day' => true, 'start_date' => '2026-11-07', 'end_date' => '2026-11-09']);
    }

    public function test_an_edit_keeps_alarms_attendees_and_the_events_time_zone(): void
    {
        $event = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Client//EN\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nBEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n"
            ."BEGIN:VEVENT\r\nUID:client-1\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261105T100000\r\nDTEND;TZID=Europe/Berlin:20261105T110000\r\nSUMMARY:Board\r\n"
            ."ATTENDEE;CN=Bob:mailto:bob@example.com\r\nX-CUSTOM:keep me\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'client-1.ics', $this->ada, $this->token, $event)->assertCreated();

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'client-1.ics'])
            // Shown in the user's zone (UTC here): 10:00 in Berlin is 09:00 UTC.
            ->assertSchemaStateSet(['start' => '2026-11-05 09:00'])
            ->fillForm(['title' => 'Board meeting', 'start' => '2026-11-05 12:00:00', 'end' => '2026-11-05 13:00:00'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.'client-1.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Board meeting', $body);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20261105T130000', $body);
        $this->assertStringContainsString('ATTENDEE;CN=Bob:mailto:bob@example.com', $body);
        $this->assertStringContainsString('BEGIN:VALARM', $body);
        $this->assertStringContainsString('TRIGGER:-PT15M', $body);
        $this->assertStringContainsString('X-CUSTOM:keep me', $body);
        $this->assertStringContainsString('BEGIN:VTIMEZONE', $body);
    }

    public function test_read_only_shares_and_holiday_calendars_are_refused(): void
    {
        $bob = $this->portalUser('bob');
        $this->putDav('/dav/calendars/bob/default/b.ics', $bob, $this->token($bob), $this->event('b', 'Bob only'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $holiday = app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Holidays', '#3366CC', 'CA-ON', 'en_CA');
        $christmas = HolidayEvents::uid($holiday->calendar_id, 2026, 'christmasDay').'.ics';

        foreach ([[$this->calendarId($bob), 'b.ics', 'This calendar is read-only.'], [$holiday->calendar_id, $christmas, 'This calendar is read-only.']] as [$calendar, $uri, $message]) {
            $before = DB::table('calendarobjects')->where('calendarid', $calendar)->where('uri', $uri)->value('etag');
            Livewire::test(Calendar::class)
                ->callAction('editEvent', data: ['title' => 'Changed', 'all_day' => false, 'start' => '2026-11-05 10:00:00', 'end' => '2026-11-05 11:00:00', 'etag' => '"'.$before.'"'], arguments: ['calendar' => $calendar, 'uri' => $uri])
                ->assertNotified($message);
            Livewire::test(Calendar::class)
                ->callAction('deleteEvent', arguments: ['calendar' => $calendar, 'uri' => $uri, 'etag' => '"'.$before.'"'])
                ->assertNotified($message);
            $this->assertSame($before, DB::table('calendarobjects')->where('calendarid', $calendar)->where('uri', $uri)->value('etag'), $uri);
        }

        // New events only go to writable calendars; another id is refused.
        $count = DB::table('calendarobjects')->count();

        foreach ([$this->calendarId($bob), $holiday->calendar_id, $this->calendarId($this->portalUser('cleo'))] as $calendar) {
            Livewire::test(Calendar::class)
                ->callAction('createEvent', data: ['title' => 'Sneaky', 'all_day' => false, 'start' => '2026-11-05 10:00:00', 'end' => '2026-11-05 11:00:00', 'calendar' => $calendar])
                ->assertHasActionErrors(['calendar']);
        }

        $this->assertSame($count, DB::table('calendarobjects')->count());
    }

    public function test_a_change_on_another_device_first_gives_the_conflict_message(): void
    {
        $this->putDav(self::CALENDAR.'c.ics', $this->ada, $this->token, $this->event('c', 'Original'))->assertCreated();

        $page = Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'c.ics'])
            ->fillForm(['title' => 'From the portal']);

        $this->putDav(self::CALENDAR.'c.ics', $this->ada, $this->token, $this->event('c', 'From the phone'))->assertNoContent();

        $page->callMountedAction()->assertNotified('This item was changed on another device. Reload to see the new version.');
        $this->assertStringContainsString('SUMMARY:From the phone', $this->body($this->dav('GET', self::CALENDAR.'c.ics', 'ada', $this->token)));
    }

    public function test_search_finds_only_events_in_the_shown_calendars_and_opens_one_at_its_date(): void
    {
        $bob = $this->portalUser('bob');
        $cleo = $this->portalUser('cleo');
        $this->putDav(self::CALENDAR.'a.ics', $this->ada, $this->token, $this->event('a', 'Budget review'))->assertCreated();
        $this->putDav('/dav/calendars/bob/default/b.ics', $bob, $this->token($bob), $this->event('b', 'Budget planning'))->assertCreated();
        $this->putDav('/dav/calendars/cleo/default/c.ics', $cleo, $this->token($cleo), $this->event('c', 'Budget secret'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        // A week without these events, so only the result list names them.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00', 'UTC'));

        $page = Livewire::test(Calendar::class)
            ->assertDontSee('Budget review')
            ->set('search', 'budget')
            ->assertSee(['Budget review', 'Budget planning'])
            ->assertDontSee('Budget secret')
            ->set('search', 'b')
            ->assertDontSee('Budget review');

        app(PortalState::class)->put($this->ada, Calendar::STATE_HIDDEN, [$this->calendarId($bob)]);
        $page = Livewire::test(Calendar::class)->set('search', 'budget')->assertSee('Budget review')->assertDontSee('Budget planning');

        $id = (int) DB::table('item_index')->where('calendar_id', $this->calendarId($this->ada))->where('uri', 'a.ics')->value('id');
        $page->call('openResult', $id)
            ->assertSet('date', '2026-11-02')
            ->assertSet('search', '')
            ->assertMountedActionModalSee('Budget review');

        // Another user's row is not opened.
        $cleoRow = (int) DB::table('item_index')->where('uri', 'c.ics')->value('id');
        Livewire::test(Calendar::class)->call('openResult', $cleoRow)->assertActionNotMounted('viewEvent')->assertSet('date', '2026-11-02');
    }

    public function test_search_lists_the_newest_events_first_and_shows_more_on_request(): void
    {
        foreach (range(2000, 2000 + Calendar::SEARCH_LIMIT) as $year) {
            $ics = str_replace('20261102', $year.'0601', $this->event("old$year", "Standup $year"));
            $this->putDav(self::CALENDAR."old$year.ics", $this->ada, $this->token, $ics)->assertCreated();
        }

        Livewire::test(Calendar::class)
            ->set('search', 'standup')
            ->assertSee(['Standup '.(2000 + Calendar::SEARCH_LIMIT), 'Show more'])
            ->assertDontSee('Standup 2000')
            ->call('moreResults')
            ->assertSee('Standup 2000')
            ->assertDontSee('Show more')
            ->set('search', 'standup 20')
            ->assertSet('searchPages', 1);
    }

    public function test_the_upcoming_events_card_lists_the_next_seven_days_in_the_users_zone(): void
    {
        $this->ada->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        Livewire::test(UpcomingEventsCard::class)->assertSee('No events in the next seven days.');

        $soon = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:soon\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261105T010000Z\r\nSUMMARY:Soon\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $later = str_replace(['UID:soon', '20261105T010000Z', 'Soon'], ['UID:later', '20261125T010000Z', 'Later'], $soon);
        $this->putDav(self::CALENDAR.'soon.ics', $this->ada, $this->token, $soon)->assertCreated();
        $this->putDav(self::CALENDAR.'later.ics', $this->ada, $this->token, $later)->assertCreated();

        Livewire::test(UpcomingEventsCard::class)->assertSee(['Upcoming events', 'Soon', '10:00'])->assertDontSee('Later');

        app(PortalState::class)->put($this->ada, Calendar::STATE_HIDDEN, [$this->calendarId($this->ada)]);
        Livewire::test(UpcomingEventsCard::class)->assertDontSee('Soon');
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}
