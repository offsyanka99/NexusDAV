<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Resources\Users\CollectionShareAction;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\CalendarsRelationManager;
use App\Models\CalendarInstance;
use App\Models\HolidayCalendar;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Holidays\HolidayEvents;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\PortalSharing;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 55: holiday calendars in the portal, the range refresh at start, and
 * the admin panel's mark.
 */
class PortalHolidayCalendarPickerTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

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
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_the_dialog_follows_the_country_and_fills_in_the_defaults(): void
    {
        $page = Livewire::test(Calendar::class)
            ->mountAction('addHolidayCalendar')
            ->assertSchemaStateSet(['types' => ['official'], 'color' => '#B91C1C'])
            ->fillForm(['country' => 'CA'])
            ->assertSchemaStateSet(['name' => 'Holidays: Canada', 'locale' => 'en_CA', 'region' => null])
            ->fillForm(['region' => 'CA-QC'])
            ->assertSchemaStateSet(['name' => 'Holidays: Canada (Quebec)', 'locale' => 'fr_CA'])
            ->assertFormFieldExists('region');

        // Another country drops the region it does not have.
        $page->fillForm(['country' => 'UA'])
            ->assertSchemaStateSet(['region' => null, 'locale' => 'uk_UA', 'name' => 'Holidays: Ukraine'])
            ->assertFormFieldHidden('region');

        $languages = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getComponent('locale')?->getOptions() ?? [];
        $this->assertSame(['uk_UA', 'en_US', 'ru_RU'], array_keys($languages));

        // A language the user chose stays when the place changes.
        $page->fillForm(['country' => 'CA'])->fillForm(['locale' => 'ru_RU'])->fillForm(['region' => 'CA-QC'])->assertSchemaStateSet(['locale' => 'ru_RU']);
    }

    public function test_create_edit_refresh_and_delete_in_the_portal(): void
    {
        Livewire::test(Calendar::class)
            ->callAction('addHolidayCalendar', data: ['country' => 'CA', 'region' => 'CA-ON', 'locale' => 'en_CA', 'types' => ['official'], 'name' => 'Ontario holidays', 'color' => '#B91C1C'])
            ->assertHasNoActionErrors()
            ->assertNotified('Created with 65 holidays')
            ->assertSee(['Ontario holidays', 'Holiday calendar: read only']);

        $holiday = HolidayCalendar::query()->firstOrFail();
        $this->assertSame(['CA-ON', 'en_CA', ['official']], [$holiday->region, $holiday->locale, $holiday->types]);
        $this->assertSame('ontario-holidays', CalendarInstance::query()->where('calendarid', $holiday->calendar_id)->value('uri'));
        $this->dav('PUT', '/dav/calendars/ada/ontario-holidays/mine.ics', 'ada', $this->token, ['Content-Type' => 'text/calendar'], $this->event('mine'))->assertForbidden();

        $arguments = ['calendar' => $holiday->calendar_id];
        Livewire::test(Calendar::class)
            ->mountAction('editCalendar', $arguments)
            ->assertSchemaStateSet(['country' => 'CA', 'region' => 'CA-ON', 'locale' => 'en_CA', 'types' => ['official'], 'name' => 'Ontario holidays'])
            ->fillForm(['region' => 'CA-QC', 'locale' => 'en_CA', 'name' => 'Quebec holidays'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Calendar saved');

        $this->assertSame('CA-QC', $holiday->fresh()?->region);
        $this->assertSame('Quebec holidays', CalendarInstance::query()->where('calendarid', $holiday->calendar_id)->value('displayname'));

        $token = $this->syncToken('/dav/calendars/ada/ontario-holidays/', $this->ada, $this->token);
        Livewire::test(Calendar::class)->callAction('refreshHolidays', arguments: $arguments)->assertNotified('Holidays refreshed');
        $this->assertSame($token, $this->syncToken('/dav/calendars/ada/ontario-holidays/', $this->ada, $this->token), 'Nothing changed, nothing written.');

        Livewire::test(Calendar::class)->callAction('deleteCalendar', arguments: $arguments)->assertNotified('Calendar deleted');
        $this->assertSame(0, HolidayCalendar::query()->count());
        $this->assertSame(0, DB::table('item_index')->where('calendar_id', $holiday->calendar_id)->count());
    }

    public function test_a_holiday_calendar_is_shared_read_only_only(): void
    {
        $bob = $this->user('bob');
        $holiday = app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Holidays', '#B91C1C', 'CA-ON');
        $arguments = ['type' => CollectionRef::CALENDAR, 'id' => $holiday->calendar_id];

        $page = Livewire::test(Calendar::class)->mountAction('shareCollection', $arguments);
        $access = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getComponent('access')?->getOptions() ?? [];
        $this->assertSame([SharingService::READ], array_keys($access));

        app(PortalSharing::class)->search($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id, 'bob');
        $this->assertRefused(InvalidItem::class, fn () => app(PortalSharing::class)->share($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id, [(int) $bob->getKey()], SharingService::READ_WRITE));
        app(PortalSharing::class)->share($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id, [(int) $bob->getKey()], SharingService::READ);
        $this->assertRefused(InvalidItem::class, fn () => app(PortalSharing::class)->changeAccess($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id, (int) $bob->getKey(), SharingService::READ_WRITE));

        // The admin panel's Share dialog offers read only too, and marks the calendar.
        $instance = CalendarInstance::query()->where('calendarid', $holiday->calendar_id)->where('access', CalendarInstance::OWNER)->firstOrFail();
        $this->assertSame([SharingService::READ], array_keys(CollectionShareAction::accessOptions($instance)));
        $this->assertSame([SharingService::READ, SharingService::READ_WRITE], array_keys(CollectionShareAction::accessOptions(CalendarInstance::query()->where('uri', 'default')->where('principaluri', 'principals/ada')->firstOrFail())));

        $admin = User::factory()->create(['is_admin' => true, 'password' => 'admin-password-1234']);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CalendarsRelationManager::class, ['ownerRecord' => $this->ada, 'pageClass' => EditUser::class])
            ->assertSee('Holidays: Canada (Ontario)');
    }

    public function test_the_start_command_writes_only_what_changed(): void
    {
        $holiday = app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Holidays', '#B91C1C', 'CA-ON');
        $path = '/dav/calendars/ada/holidays/';
        $token = $this->syncToken($path, $this->ada, $this->token);

        $this->artisan('nexusdav:holidays-refresh')->expectsOutput('Holiday calendars: 0 refreshed, 1 up to date, 0 failed.')->assertSuccessful();
        $this->assertSame($token, $this->syncToken($path, $this->ada, $this->token));

        // A year later the range is behind: the next year is added, nothing else changes.
        $before = DB::table('calendarobjects')->where('calendarid', $holiday->calendar_id)->pluck('etag', 'uri')->all();
        $this->travelTo(CarbonImmutable::parse('2027-11-04 09:00', 'UTC'));
        $this->artisan('nexusdav:holidays-refresh')->expectsOutput('Holiday calendars: 1 refreshed, 0 up to date, 0 failed.')->assertSuccessful();
        $this->assertSame(2030, $holiday->fresh()?->to_year);
        $after = DB::table('calendarobjects')->where('calendarid', $holiday->calendar_id)->pluck('etag', 'uri')->all();
        $this->assertSame($before, array_intersect_key($after, $before), 'The stored years are not written again.');
        $added = array_keys(array_diff_key($after, $before));
        $this->assertContains(HolidayEvents::uid($holiday->calendar_id, 2030, 'canadaDay').'.ics', $added);
        $this->assertSame([], array_filter($added, fn (string $uri): bool => ! str_contains($uri, '-2030-')));

        // An older data version is made again.
        $holiday->refresh()->forceFill(['data_version' => 'yasumi 0.0; generator 0'])->save();
        $this->artisan('nexusdav:holidays-refresh')->expectsOutput('Holiday calendars: 1 refreshed, 0 up to date, 0 failed.')->assertSuccessful();
        $this->assertSame(HolidayEvents::dataVersion(), $holiday->fresh()?->data_version);
    }
}
