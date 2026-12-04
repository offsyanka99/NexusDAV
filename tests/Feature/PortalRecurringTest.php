<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Notes;
use App\Filament\Portal\Tasks;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 78: a recurring event, task or note is changed or deleted for one
 * occurrence, for an occurrence and the ones after it, or for all, as
 * calendar apps write it; and the repeat editor.
 */
class PortalRecurringTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const CALENDAR = '/dav/calendars/ada/default/';

    /**
     * Occurrences of the Berlin series of dstSeries() in UTC: 09:00 Berlin,
     * which is 08:00 UTC before March 29 and 07:00 UTC after.
     */
    private const MARCH_28 = '20260328T080000Z';

    private const MARCH_30 = '20260330T070000Z';

    private const MARCH_31 = '20260331T070000Z';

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
        $this->putDav(self::CALENDAR.'dst.ics', $this->ada, $this->token, $this->dstSeries())->assertCreated();
    }

    public function test_this_occurrence_writes_an_override_and_keeps_the_series_and_its_other_override(): void
    {
        // The pickers work in the user's zone, Berlin.
        $this->editEvent(self::MARCH_28, ['scope' => RecurringSeries::ONE, 'title' => 'Stand-up (dentist)', 'start' => '2026-03-28 11:00:00', 'end' => '2026-03-28 12:00:00'])
            ->assertNotified('Event saved');

        $body = $this->ics('dst.ics');
        $this->assertStringContainsString('RECURRENCE-ID;TZID=Europe/Berlin:20260328T090000', $body);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260328T110000', $body);
        $this->assertStringContainsString('SUMMARY:Stand-up (dentist)', $body);
        $this->assertStringContainsString('RRULE:FREQ=DAILY;COUNT=5', $body);
        $this->assertStringContainsString('SUMMARY:Stand-up (moved)', $body);

        // A client expands it: only that day changed.
        $this->assertSame([
            '2026-03-27 09:00 Stand-up',
            '2026-03-28 11:00 Stand-up (dentist)',
            '2026-03-30 12:00 Stand-up (moved)',
            '2026-03-31 09:00 Stand-up',
        ], $this->expanded($body));
    }

    public function test_all_occurrences_move_by_the_change_and_keep_their_local_time_across_summer_time(): void
    {
        // From the occurrence after the change to summer time, an hour later.
        $this->editEvent(self::MARCH_31, ['scope' => RecurringSeries::ALL, 'start' => '2026-03-31 10:00:00', 'end' => '2026-03-31 11:00:00'])
            ->assertNotified('Event saved');

        $body = $this->ics('dst.ics');
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260327T100000', $body);
        $this->assertStringContainsString('DTEND;TZID=Europe/Berlin:20260327T110000', $body);
        $this->assertStringContainsString('EXDATE;TZID=Europe/Berlin:20260329T100000', $body);
        // The moved occurrence still names its occurrence and keeps its own time.
        $this->assertStringContainsString('RECURRENCE-ID;TZID=Europe/Berlin:20260330T100000', $body);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260330T120000', $body);
        $this->assertSame(1, substr_count($body, 'SUMMARY:Stand-up (moved)'));
        $this->assertStringContainsString('RRULE:FREQ=DAILY;COUNT=5', $body);

        $this->assertSame([
            '2026-03-27 10:00 Stand-up',
            '2026-03-28 10:00 Stand-up',
            '2026-03-30 12:00 Stand-up (moved)',
            '2026-03-31 10:00 Stand-up',
        ], $this->expanded($body));
    }

    public function test_this_and_the_following_ends_the_series_and_starts_a_new_one_with_the_rest(): void
    {
        $before = $this->syncToken(self::CALENDAR, $this->ada, $this->token);

        $this->editEvent(self::MARCH_30, ['scope' => RecurringSeries::FOLLOWING, 'title' => 'Stand-up v2'])
            ->assertNotified('Event saved');

        $old = $this->ics('dst.ics');
        $this->assertStringContainsString('RRULE:FREQ=DAILY;UNTIL=20260330T065959Z', $old);
        $this->assertStringNotContainsString('COUNT=', $old);
        $this->assertStringContainsString('EXDATE;TZID=Europe/Berlin:20260329T090000', $old);
        $this->assertStringNotContainsString('RECURRENCE-ID', $old);
        $this->assertSame(['2026-03-27 09:00 Stand-up', '2026-03-28 09:00 Stand-up'], $this->expanded($old));

        $uri = (string) DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada))->where('uri', '!=', 'dst.ics')->value('uri');
        $new = $this->ics($uri);
        $this->assertStringNotContainsString('UID:dst', $new);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260330T090000', $new);
        $this->assertStringContainsString('RRULE:FREQ=DAILY;COUNT=2', $new);
        $this->assertStringContainsString('BEGIN:VTIMEZONE', $new);
        $this->assertSame(['2026-03-30 12:00 Stand-up v2', '2026-03-31 09:00 Stand-up v2'], $this->expanded($new));
        $this->assertEqualsCanonicalizing(['dst.ics', $uri], $this->syncedSince(self::CALENDAR, $this->ada, $this->token, $before));
    }

    public function test_delete_one_occurrence_then_the_following_then_all(): void
    {
        $this->deleteEvent(self::MARCH_28, RecurringSeries::ONE)->assertNotified('Event deleted');
        $body = $this->ics('dst.ics');
        $this->assertStringContainsString('EXDATE;TZID=Europe/Berlin:20260328T090000', $body);
        $this->assertSame(['2026-03-27 09:00 Stand-up', '2026-03-30 12:00 Stand-up (moved)', '2026-03-31 09:00 Stand-up'], $this->expanded($body));

        $this->deleteEvent(self::MARCH_30, RecurringSeries::FOLLOWING)->assertNotified('Event deleted');
        $body = $this->ics('dst.ics');
        $this->assertStringContainsString('UNTIL=20260330T065959Z', $body);
        $this->assertStringNotContainsString('RECURRENCE-ID', $body);
        $this->assertSame(['2026-03-27 09:00 Stand-up'], $this->expanded($body));

        $this->deleteEvent('20260327T080000Z', RecurringSeries::ALL)->assertNotified('Event deleted');
        $this->dav('GET', self::CALENDAR.'dst.ics', 'ada', $this->token)->assertNotFound();
    }

    public function test_the_repeat_editor_writes_a_rule_and_a_portal_series_keeps_its_local_time(): void
    {
        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: [
                'title' => 'Gym', 'all_day' => false, 'start' => '2026-11-02 18:00:00', 'end' => '2026-11-02 19:00:00', 'calendar' => $this->calendarId($this->ada),
                'repeat' => RepeatRule::WEEKLY, 'interval' => 2, 'weekdays' => ['WE', 'MO'], 'ends' => RepeatRule::ENDS_AFTER, 'count' => 10,
            ])
            ->assertHasNoActionErrors();
        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: [
                'title' => 'Choir', 'all_day' => false, 'start' => '2026-11-02 18:00:00', 'end' => '2026-11-02 19:00:00', 'calendar' => $this->calendarId($this->ada),
                'repeat' => RepeatRule::WEEKLY, 'ends' => RepeatRule::ENDS_NEVER,
            ])
            ->assertHasNoActionErrors();

        $gym = $this->ics((string) DB::table('item_index')->where('title', 'Gym')->value('uri'));
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;COUNT=10', $gym);
        // Stored in UTC by a new event, the series is written in Berlin time.
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20261102T180000', $gym);
        $this->assertStringContainsString('TZID:Europe/Berlin', $gym);
        $this->assertStringContainsString('BEGIN:DAYLIGHT', $gym);
        $this->assertStringContainsString("DTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200", $gym);
        $this->assertStringContainsString("DTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100", $gym);

        // After the change to summer time it is still at 18:00 in Berlin.
        $occurrences = app(CalendarReader::class)->between($this->ada, CarbonImmutable::parse('2027-04-05 00:00', 'Europe/Berlin'), CarbonImmutable::parse('2027-04-06 00:00', 'Europe/Berlin'))->occurrences;
        $this->assertSame(['18:00 Choir'], array_map(static fn ($occurrence): string => $occurrence->start->format('H:i').' '.$occurrence->title, $occurrences));
    }

    public function test_a_rule_the_editor_cannot_show_is_kept_until_another_rule_is_chosen(): void
    {
        // The last weekday of the month: BYSETPOS has no place in the editor.
        $custom = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:lastday\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261130T090000Z\r\nDTEND:20261130T100000Z\r\n"
            ."RRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1\r\nSUMMARY:Payroll\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'payroll.ics', $this->ada, $this->token, $custom)->assertCreated();
        $arguments = ['calendar' => $this->calendarId($this->ada), 'uri' => 'payroll.ics'];

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->assertSchemaStateSet(['repeat' => RepeatRule::CUSTOM, 'scope' => RecurringSeries::ALL])
            ->fillForm(['title' => 'Payroll run'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->ics('payroll.ics');
        $this->assertStringContainsString('RRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1', $body);
        $this->assertStringContainsString('SUMMARY:Payroll run', $body);

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->fillForm(['repeat' => RepeatRule::MONTHLY, 'monthly' => RepeatRule::BY_LAST_WEEKDAY])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertStringContainsString('RRULE:FREQ=MONTHLY;BYDAY=-1MO', $this->ics('payroll.ics'));
        Livewire::test(Calendar::class)->mountAction('editEvent', $arguments)
            ->assertSchemaStateSet(['repeat' => RepeatRule::MONTHLY, 'monthly' => RepeatRule::BY_LAST_WEEKDAY]);
    }

    public function test_a_new_rule_removes_the_changed_occurrences_that_no_longer_fall_on_it(): void
    {
        $this->editEvent(self::MARCH_31, ['scope' => RecurringSeries::ALL, 'repeat' => RepeatRule::WEEKLY, 'weekdays' => ['FR', 'MO'], 'ends' => RepeatRule::ENDS_NEVER])
            ->assertNotified('Event saved');

        $body = $this->ics('dst.ics');
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY;BYDAY=MO,FR', $body);
        // March 30 is a Monday: its override stays. The excluded Sunday is no longer on the rule.
        $this->assertStringContainsString('RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000', $body);
        $this->assertStringNotContainsString('EXDATE', $body);

        $this->editEvent(self::MARCH_30, ['scope' => RecurringSeries::ALL, 'repeat' => RepeatRule::WEEKLY, 'weekdays' => ['FR'], 'ends' => RepeatRule::ENDS_NEVER])
            ->assertNotified('Event saved');
        $this->assertStringNotContainsString('RECURRENCE-ID', $this->ics('dst.ics'));
    }

    public function test_an_occurrence_that_is_not_in_the_series_is_refused(): void
    {
        $etag = (string) $this->dav('GET', self::CALENDAR.'dst.ics', 'ada', $this->token)->headers->get('ETag');

        Livewire::test(Calendar::class)
            ->callAction('editEvent', data: ['scope' => RecurringSeries::ONE, 'title' => 'Sneaky', 'etag' => $etag], arguments: ['calendar' => $this->calendarId($this->ada), 'uri' => 'dst.ics', 'recurrence' => '20260329T070000Z'])
            ->assertNotified('This could not be saved.');

        $this->assertSame($etag, (string) $this->dav('GET', self::CALENDAR.'dst.ics', 'ada', $this->token)->headers->get('ETag'));
    }

    public function test_a_recurring_task_one_occurrence_and_a_split_that_leaves_the_subtasks_with_the_earlier_series(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'todo', 'To do', null, '#10B981', true, false);
        $list = '/dav/calendars/ada/todo/';
        $this->putDav($list.'review.ics', $this->ada, $this->token, $this->todo('review', 'Review', "DTSTART;VALUE=DATE:20261102\r\nDUE;VALUE=DATE:20261102\r\nRRULE:FREQ=WEEKLY\r\n"))->assertCreated();
        $this->putDav($list.'child.ics', $this->ada, $this->token, $this->todo('child', 'Collect numbers', "RELATED-TO;RELTYPE=PARENT:review\r\n"))->assertCreated();
        $key = (string) DB::table('item_index')->where('uri', 'review.ics')->value('id');

        // Opens on the next occurrence, November 9.
        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($key))
            ->assertSchemaStateSet(['occurrence' => '20261109', 'scope' => RecurringSeries::ONE, 'recurring' => true, 'due_date' => '2026-11-09'])
            ->fillForm(['title' => 'Review (late)', 'due_date' => '2026-11-10'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task saved');

        $body = $this->body($this->dav('GET', $list.'review.ics', 'ada', $this->token));
        $this->assertStringContainsString('RECURRENCE-ID;VALUE=DATE:20261109', $body);
        $this->assertStringContainsString('DUE;VALUE=DATE:20261110', $body);
        $this->assertStringContainsString('SUMMARY:Review (late)', $body);

        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($key))
            ->fillForm(['occurrence' => '20261116'])
            ->assertSchemaStateSet(['due_date' => '2026-11-16'])
            ->fillForm(['scope' => RecurringSeries::FOLLOWING, 'title' => 'Review v2'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $old = $this->body($this->dav('GET', $list.'review.ics', 'ada', $this->token));
        $this->assertStringContainsString('UNTIL=20261115', $old);
        $this->assertStringContainsString('SUMMARY:Review (late)', $old);
        $new = (string) DB::table('item_index')->where('title', 'Review v2')->value('uid');
        $this->assertNotSame('', $new);
        $this->assertNotSame('review', $new);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:review', $this->body($this->dav('GET', $list.'child.ics', 'ada', $this->token)));
    }

    public function test_a_recurring_note_changes_one_occurrence(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'journal', 'Journal', null, '#10B981', false, true);
        $list = '/dav/calendars/ada/journal/';
        $journal = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VJOURNAL\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:20261102\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Weekly log\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n";
        $this->putDav($list.'weekly.ics', $this->ada, $this->token, $journal)->assertCreated();
        $key = (string) DB::table('item_index')->where('uri', 'weekly.ics')->value('id');

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($key))
            ->assertSchemaStateSet(['occurrence' => '20261109', 'date' => '2026-11-09'])
            ->fillForm(['text' => 'Agreed'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Note saved');

        $body = $this->body($this->dav('GET', $list.'weekly.ics', 'ada', $this->token));
        $this->assertStringContainsString('RECURRENCE-ID;VALUE=DATE:20261109', $body);
        $this->assertStringContainsString('DESCRIPTION:Agreed', $body);
        $this->assertSame(1, substr_count($body, 'RRULE:FREQ=WEEKLY'));

        // All occurrences: the title of the series; the changed one keeps its text.
        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($key))
            ->fillForm(['scope' => RecurringSeries::ALL, 'title' => 'Team log'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', $list.'weekly.ics', 'ada', $this->token));
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261102\r\n", $body);
        $this->assertSame(2, substr_count($body, 'SUMMARY:Team log'));
        $this->assertStringContainsString('DESCRIPTION:Agreed', $body);

        // Deleting one occurrence excludes its date and removes its change.
        Livewire::test(Notes::class)
            ->callAction(TestAction::make('deleteNote')->table($key), data: ['occurrence' => '20261109', 'scope' => RecurringSeries::ONE])
            ->assertNotified('Note deleted');

        $body = $this->body($this->dav('GET', $list.'weekly.ics', 'ada', $this->token));
        $this->assertStringContainsString('EXDATE;VALUE=DATE:20261109', $body);
        $this->assertStringNotContainsString('RECURRENCE-ID', $body);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function editEvent(string $occurrence, array $data): mixed
    {
        return Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $this->calendarId($this->ada), 'uri' => 'dst.ics', 'recurrence' => $occurrence])
            ->fillForm($data)
            ->callMountedAction()
            ->assertHasNoActionErrors();
    }

    private function deleteEvent(string $occurrence, string $scope): mixed
    {
        $etag = (string) $this->dav('GET', self::CALENDAR.'dst.ics', 'ada', $this->token)->headers->get('ETag');

        return Livewire::test(Calendar::class)
            ->callAction('deleteEvent', data: ['scope' => $scope], arguments: ['calendar' => $this->calendarId($this->ada), 'uri' => 'dst.ics', 'recurrence' => $occurrence, 'etag' => $etag]);
    }

    private function ics(string $uri): string
    {
        return $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
    }

    /**
     * The occurrences a client shows, in Berlin time.
     *
     * @return list<string>
     */
    private function expanded(string $body): array
    {
        $calendar = Reader::read($body);
        $this->assertInstanceOf(VCalendar::class, $calendar);
        $zone = new \DateTimeZone('Europe/Berlin');
        $list = [];

        foreach ($calendar->expand(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2027-01-01'), $zone)->select('VEVENT') as $event) {
            $list[] = $event->DTSTART->getDateTime()->setTimezone($zone)->format('Y-m-d H:i').' '.$event->SUMMARY;
        }

        sort($list);

        return $list;
    }

    private function todo(string $uid, string $summary, string $extra = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\n{$extra}END:VTODO\r\nEND:VCALENDAR\r\n";
    }
}
