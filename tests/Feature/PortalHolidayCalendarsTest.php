<?php

namespace Tests\Feature;

use App\Models\CalendarInstance;
use App\Models\HolidayCalendar;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Holidays\HolidayEvents;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\Portal\PortalCollections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 51: a holiday calendar is read-only in the portal through the framework
 * alone, and its events are in the item index.
 */
class PortalHolidayCalendarsTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(12, 0));
        $this->ada = $this->user('ada');
    }

    public function test_its_events_are_indexed_renamed_and_removed_with_it(): void
    {
        $holiday = $this->holiday('CA-ON', 'en_CA');
        $canadaDay = HolidayEvents::uid($holiday->calendar_id, 2026, 'canadaDay').'.ics';
        $familyDay = HolidayEvents::uid($holiday->calendar_id, 2026, 'familyDay').'.ics';
        $count = fn (): int => DB::table('calendarobjects')->where('calendarid', $holiday->calendar_id)->count();
        $indexed = fn (): int => DB::table('item_index')->where('calendar_id', $holiday->calendar_id)->count();

        $this->assertGreaterThan(0, $count());
        $this->assertSame($count(), $indexed());
        $this->assertIndexed(true, $holiday->calendar_id, $canadaDay, ['kind' => 'event', 'title' => 'Canada Day', 'all_day' => true]);
        $this->assertIndexed(true, $holiday->calendar_id, $familyDay);

        // A new language changes every name; the rows follow.
        app(HolidayCalendarService::class)->update($holiday, 'CA-ON', 'fr_CA', ['official']);
        $this->assertIndexed(true, $holiday->calendar_id, $canadaDay, ['title' => 'Fête du Canada']);

        // Quebec has no Family Day: the events that go take their rows with them.
        $changes = app(HolidayCalendarService::class)->update($holiday, 'CA-QC', 'fr_CA', ['official']);
        $this->assertGreaterThan(0, $changes->removed);
        $this->assertNotIndexed(true, $holiday->calendar_id, $familyDay);
        $this->assertSame($count(), $indexed());

        app(CollectionService::class)->deleteCalendar($this->ada, $this->ownerInstance($holiday));
        $this->assertSame(0, $indexed());
    }

    public function test_the_portal_lists_it_read_only_and_refuses_store_writes(): void
    {
        $holiday = $this->holiday('CA-ON');
        $collections = app(PortalCollections::class);

        $ref = $collections->find($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id);
        $this->assertTrue($ref->holiday);
        $this->assertTrue($ref->isOwner());
        $this->assertSame([CollectionRef::REASON_HOLIDAY], $ref->readOnlyReasons);

        $this->assertSame('This calendar is read-only.', $this->assertRefused(ReadOnlyCollection::class, fn () => app(CalendarItemStore::class)
            ->create($this->ada, $holiday->calendar_id, 'mine.ics', $this->event('mine')))->title());
        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $holiday->calendar_id)->where('uri', 'mine.ics')->count());

        // The user's other calendar stays writable.
        $this->assertTrue($collections->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada))->isWritable());
    }

    public function test_a_received_read_only_share_has_both_reasons(): void
    {
        $holiday = $this->holiday('CA-ON');
        $bob = $this->user('bob');
        app(SharingService::class)->share($this->ownerInstance($holiday), $bob, SharingService::READ);

        $ref = app(PortalCollections::class)->find($bob, CollectionRef::CALENDAR, $holiday->calendar_id);

        $this->assertTrue($ref->holiday);
        $this->assertFalse($ref->isOwner());
        $this->assertSame([CollectionRef::REASON_READ_ONLY_SHARE, CollectionRef::REASON_HOLIDAY], $ref->readOnlyReasons);
        $this->assertRefused(ReadOnlyCollection::class, fn () => app(CalendarItemStore::class)->create($bob, $holiday->calendar_id, 'b.ics', $this->event('b')));
    }

    public function test_the_test_flag_and_a_real_holiday_calendar_look_the_same_to_the_portal(): void
    {
        $holiday = $this->holiday('CA-ON');
        $real = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id);

        $this->flagHoliday($this->calendarId($this->ada));
        $flagged = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));

        $this->assertSame([$real->holiday, $real->readOnlyReasons, $real->isWritable()], [$flagged->holiday, $flagged->readOnlyReasons, $flagged->isWritable()]);
    }

    private function holiday(string $region, ?string $locale = null): HolidayCalendar
    {
        return app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Holidays', '#3366CC', $region, $locale);
    }

    private function ownerInstance(HolidayCalendar $holiday): CalendarInstance
    {
        return CalendarInstance::query()->where('calendarid', $holiday->calendar_id)->where('access', CalendarInstance::OWNER)->firstOrFail();
    }
}
