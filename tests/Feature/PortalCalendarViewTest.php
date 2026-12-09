<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Portal\Calendar\CalendarGrid;
use App\Portal\PortalState;
use App\Services\Dav\SharingService;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Holidays\HolidayEvents;
use App\Services\Portal\Occurrence;
use App\Services\Portal\PortalCollections;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 52: the Calendar page, its views, the sidebar and the details panel.
 */
class PortalCalendarViewTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.week_start' => 1, 'nexusdav.time_format' => '24']);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00', 'UTC'));

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_only_the_users_own_and_shared_calendars_are_shown_and_the_checkboxes_hide_them(): void
    {
        $bob = $this->portalUser('bob');
        $cleo = $this->portalUser('cleo');
        $this->putDav('/dav/calendars/ada/default/a.ics', $this->ada, $this->token, $this->event('a', 'Ada standup'))->assertCreated();
        $this->putDav('/dav/calendars/bob/default/b.ics', $bob, $this->token($bob), $this->event('b', 'Bob review'))->assertCreated();
        $this->putDav('/dav/calendars/cleo/default/c.ics', $cleo, $this->token($cleo), $this->event('c', 'Cleo secret'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ);

        $page = Livewire::test(Calendar::class)
            ->assertSee(['My calendars', 'Shared with me', 'Ada standup', 'Bob review'])
            ->assertDontSee('Cleo secret');

        $page->call('toggleCalendar', $this->calendarId($bob))->assertDontSee('Bob review')->assertSee('Ada standup');
        $this->assertSame([$this->calendarId($bob)], app(PortalState::class)->get($this->ada->fresh(), Calendar::STATE_HIDDEN));

        // Another user's id is not a calendar of this user: nothing changes.
        $page->call('toggleCalendar', $this->calendarId($cleo))->assertDontSee('Cleo secret');
        $this->assertSame([$this->calendarId($bob)], app(PortalState::class)->get($this->ada->fresh(), Calendar::STATE_HIDDEN));

        Livewire::test(Calendar::class)->assertDontSee('Bob review')->call('toggleCalendar', $this->calendarId($bob))->assertSee('Bob review');
    }

    public function test_the_view_and_the_date_are_kept(): void
    {
        Livewire::test(Calendar::class)
            ->assertSet('mode', CalendarGrid::WEEK)
            ->assertSet('date', '2026-11-04')
            ->call('setView', CalendarGrid::MONTH)
            ->call('next')
            ->assertSet('date', '2026-12-01')
            ->call('setView', 'nonsense')
            ->assertSet('mode', CalendarGrid::MONTH)
            ->call('goToDate', 'not-a-date')
            ->assertSet('date', '2026-12-01');

        Livewire::test(Calendar::class)
            ->assertSet('mode', CalendarGrid::MONTH)
            ->assertSet('date', '2026-12-01')
            ->assertSee('December 2026')
            ->call('today')
            ->assertSet('date', '2026-11-04');
    }

    public function test_recurring_occurrences_follow_the_users_time_zone_week_start_and_week_numbers(): void
    {
        $this->ada->forceFill(['timezone' => 'Asia/Tokyo', 'show_week_numbers' => true])->save();
        $series = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:daily\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261101T230000Z\r\nDTEND:20261101T233000Z\r\nRRULE:FREQ=DAILY;COUNT=10\r\nSUMMARY:Daily sync\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav('/dav/calendars/ada/default/daily.ics', $this->ada, $this->token, $series)->assertCreated();

        $html = Livewire::test(Calendar::class)->html();

        // 23:00 UTC is 08:00 the next day in Tokyo: seven occurrences in the week from Monday 2 November.
        $this->assertSame(7, substr_count($html, 'Daily sync</span>'));
        $this->assertStringContainsString('08:00 – 08:30', $html);
        $this->assertStringContainsString('Week 45', $html);
        $this->assertMatchesRegularExpression('/Mon<\/span>.*Tue<\/span>.*Sun<\/span>/s', $html);

        config(['nexusdav.week_start' => 0, 'nexusdav.time_format' => '12']);
        $html = Livewire::test(Calendar::class)->html();
        $this->assertMatchesRegularExpression('/Sun<\/span>.*Mon<\/span>.*Sat<\/span>/s', $html);
        $this->assertStringContainsString('8:00 AM – 8:30 AM', $html);
    }

    public function test_the_page_answers_404_with_caldav_off(): void
    {
        $this->get('/calendar')->assertOk();

        app(SettingsService::class)->save(['caldav' => false]);

        $this->get('/calendar')->assertNotFound();
    }

    public function test_the_details_panel_shows_an_event_and_refuses_one_outside_the_shown_calendars(): void
    {
        $cleo = $this->portalUser('cleo');
        $event = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:d\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261104T130000Z\r\nDTEND:20261104T140000Z\r\nSUMMARY:Planning\r\nLOCATION:Room 4\r\nDESCRIPTION:Bring notes\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav('/dav/calendars/ada/default/d.ics', $this->ada, $this->token, $event)->assertCreated();
        $this->putDav('/dav/calendars/cleo/default/c.ics', $cleo, $this->token($cleo), $this->event('c', 'Cleo secret'))->assertCreated();

        Livewire::test(Calendar::class)
            ->mountAction('viewEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'd.ics'])
            ->assertMountedActionModalSee(['Planning', 'Room 4', 'Bring notes', 'Wednesday, November 4, 2026, 13:00 – 14:00']);

        Livewire::test(Calendar::class)
            ->mountAction('viewEvent', ['calendar' => $this->calendarId($cleo), 'uri' => 'c.ics'])
            ->assertMountedActionModalSee('This item no longer exists, or you cannot open it.')
            ->assertMountedActionModalDontSee('Cleo secret');

        // A hidden calendar is not shown, so its events are not opened either.
        app(PortalState::class)->put($this->ada, Calendar::STATE_HIDDEN, [$this->calendarId($this->ada)]);
        Livewire::test(Calendar::class)
            ->mountAction('viewEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'd.ics'])
            ->assertMountedActionModalDontSee('Room 4');
    }

    public function test_a_recurring_event_shows_the_occurrence_opened_with_edit_and_delete(): void
    {
        $series = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T100000Z\r\nDTEND:20261102T110000Z\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Weekly\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav('/dav/calendars/ada/default/weekly.ics', $this->ada, $this->token, $series)->assertCreated();

        Livewire::test(Calendar::class)
            ->mountAction('viewEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'weekly.ics', 'recurrence' => '20261109T100000Z', 'start' => '2026-11-09T10:00:00+00:00', 'end' => '2026-11-09T11:00:00+00:00'])
            ->assertMountedActionModalSee(['Monday, November 9, 2026, 10:00 – 11:00', 'Part of a recurring series.', 'Edit', 'Delete']);
    }

    public function test_a_holiday_calendar_is_listed_with_its_mark_and_its_events_in_its_color_without_edit_actions(): void
    {
        $holiday = app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Canadian holidays', '#AA3355', 'CA-ON', 'en_CA');
        $this->ada->forceFill(['portal_state' => ['calendar.view' => 'month', 'calendar.date' => '2026-12-01']])->save();

        $page = Livewire::test(Calendar::class)
            ->assertSee(['Canadian holidays', 'Holiday calendar: read only', 'Christmas Day'])
            ->assertSeeHtml('background-color: #AA3355');

        $ref = app(PortalCollections::class)->find($this->ada, 'calendar', $holiday->calendar_id);
        $uri = (string) HolidayEvents::uid($holiday->calendar_id, 2026, 'christmasDay').'.ics';

        $page->mountAction('viewEvent', ['calendar' => $ref->id, 'uri' => $uri])
            ->assertMountedActionModalSee(['Christmas Day', 'Holiday calendar: read only']);
        $this->assertSame([], $this->footerActions($ref->id, $uri));

        // The same panel for an event of a writable calendar offers both.
        $this->putDav('/dav/calendars/ada/default/own.ics', $this->ada, $this->token, $this->event('own', 'Own'))->assertCreated();
        $this->assertSame(['editEvent', 'deleteEvent'], $this->footerActions($this->calendarId($this->ada), 'own.ics'));
    }

    public function test_the_grid_puts_overlapping_events_side_by_side_and_long_ones_in_the_all_day_row(): void
    {
        $calendar = app(PortalCollections::class)->find($this->ada, 'calendar', $this->calendarId($this->ada));
        $at = fn (string $start, string $end, string $uri): Occurrence => new Occurrence($calendar, $uri, $uri, $uri, CarbonImmutable::parse($start, 'UTC'), CarbonImmutable::parse($end, 'UTC'), false, false, null, false);
        $grid = new CalendarGrid(CalendarGrid::DAY, CarbonImmutable::parse('2026-11-04', 'UTC'));

        $column = $grid->columns([
            $at('2026-11-04 09:00', '2026-11-04 10:00', 'a'),
            $at('2026-11-04 09:30', '2026-11-04 11:00', 'b'),
            $at('2026-11-04 12:00', '2026-11-04 13:00', 'c'),
            $at('2026-11-03 12:00', '2026-11-05 13:00', 'long'),
        ])[0];

        $this->assertSame(['long'], array_map(fn (Occurrence $o): string => $o->uri, $column['allDay']));
        $placed = [];

        foreach ($column['timed'] as $item) {
            $placed[$item['occurrence']->uri] = [$item['top'], $item['left'], $item['width']];
        }

        $this->assertSame([37.5, 0.0, 50.0], $placed['a']);
        $this->assertSame([39.583, 50.0, 50.0], $placed['b']);
        $this->assertSame([50.0, 0.0, 100.0], $placed['c']);

        config(['nexusdav.week_start' => 0]);
        $workweek = new CalendarGrid(CalendarGrid::WORKWEEK, CarbonImmutable::parse('2026-11-04', 'UTC'));
        $this->assertSame(['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'], array_map(fn ($d) => $d->format('Y-m-d'), $workweek->days()));
        $this->assertCount(35, (new CalendarGrid(CalendarGrid::MONTH, CarbonImmutable::parse('2026-11-04', 'UTC')))->days());
    }

    public function test_on_a_daylight_saving_day_events_sit_at_their_wall_clock_hours(): void
    {
        $calendar = app(PortalCollections::class)->find($this->ada, 'calendar', $this->calendarId($this->ada));
        $at = fn (string $start, string $end): Occurrence => new Occurrence($calendar, 'e', 'e', 'e', CarbonImmutable::parse($start, 'UTC'), CarbonImmutable::parse($end, 'UTC'), false, false, null, false);
        $place = function (string $date, Occurrence $occurrence): array {
            $item = (new CalendarGrid(CalendarGrid::DAY, CarbonImmutable::parse($date, 'Europe/Berlin')))->columns([$occurrence])[0]['timed'][0];

            return [$item['top'], $item['height']];
        };

        // 12:00–13:00 local on the day of 23 hours, the day of 25 hours, and a normal day.
        $this->assertSame([50.0, 4.167], $place('2026-03-29', $at('2026-03-29 10:00', '2026-03-29 11:00')));
        $this->assertSame([50.0, 4.167], $place('2026-10-25', $at('2026-10-25 11:00', '2026-10-25 12:00')));
        $this->assertSame([50.0, 4.167], $place('2026-03-30', $at('2026-03-30 10:00', '2026-03-30 11:00')));

        // 01:30 CET to 03:30 CEST, across the missing hour: 6.25 % to 14.583 %.
        $this->assertSame([6.25, 8.333], $place('2026-03-29', $at('2026-03-29 00:30', '2026-03-29 01:30')));

        // From the evening before to 01:00: from the top of the day.
        $this->assertSame([0.0, 4.167], $place('2026-03-29', $at('2026-03-28 22:00', '2026-03-29 00:00')));

        // From 23:00 to the next morning: to the bottom of the day.
        $this->assertSame([95.833, 4.167], $place('2026-10-25', $at('2026-10-25 22:00', '2026-10-26 06:00')));
    }

    /**
     * The Edit and Delete actions the details panel offers.
     *
     * @return list<string>
     */
    private function footerActions(int $calendarId, string $uri): array
    {
        $html = Livewire::test(Calendar::class)->mountAction('viewEvent', ['calendar' => $calendarId, 'uri' => $uri])->getMountedActionModalHtml();

        return array_values(array_filter(['editEvent', 'deleteEvent'], fn (string $name): bool => str_contains($html, "mountAction('".$name."'")));
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}
