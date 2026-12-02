<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\PortalCalendars;
use App\Services\Portal\PortalCollections;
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
 * PR 54: a user manages and shares their own calendars in the portal.
 */
class PortalCalendarManagementTest extends TestCase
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

        $this->ada = $this->portalUser('ada', 'Ada Lovelace');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_create_edit_and_delete_a_calendar_and_the_uri_rules(): void
    {
        Livewire::test(Calendar::class)
            ->callAction('newCalendar', data: ['name' => 'Work', 'color' => '#10B981', 'description' => 'Office', 'tasks' => true, 'notes' => false])
            ->assertHasNoActionErrors()
            ->assertNotified('Calendar created')
            ->assertSee('Work');

        $work = CalendarInstance::query()->where('principaluri', 'principals/ada')->where('uri', 'work')->firstOrFail();
        $this->assertSame(['Work', '#10B981', 'Office'], [$work->displayname, $work->calendarcolor, $work->description]);
        $this->assertSame('VEVENT,VTODO', DB::table('calendars')->where('id', $work->calendarid)->value('components'));
        $this->dav('PROPFIND', '/dav/calendars/ada/work/', 'ada', $this->token, ['Depth' => '0'])->assertStatus(207);

        // The URI comes from the name: transliterated, and numbered when taken.
        $calendars = app(PortalCalendars::class);
        $this->assertSame('work-2', $calendars->uri($this->ada, 'Work'));
        $this->assertSame('rabota', $calendars->uri($this->ada, 'Работа'));
        $this->assertSame('calendar', $calendars->uri($this->ada, '!!!'));
        $this->assertSame('inbox-2', $calendars->uri($this->ada, 'Inbox'), 'A reserved name is not used.');
        $this->assertLessThanOrEqual(60, strlen($calendars->uri($this->ada, str_repeat('long name ', 20))));

        Livewire::test(Calendar::class)
            ->mountAction('editCalendar', ['calendar' => (int) $work->calendarid])
            ->assertSchemaStateSet(['name' => 'Work', 'color' => '#10B981', 'tasks' => true])
            ->fillForm(['name' => 'Office work', 'color' => '#ff0000', 'tasks' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Calendar saved');

        $work->refresh();
        $this->assertSame(['Office work', '#FF0000', 'work'], [$work->displayname, $work->calendarcolor, $work->uri]);

        $this->putDav('/dav/calendars/ada/work/e.ics', $this->ada, $this->token, $this->event('e'))->assertCreated();
        Livewire::test(Calendar::class)
            ->mountAction('deleteCalendar', ['calendar' => (int) $work->calendarid])
            ->assertMountedActionModalSee('It is deleted on every device, with 1 events, 0 tasks and 0 notes.')
            ->callMountedAction()
            ->assertNotified('Calendar deleted');

        $this->dav('PROPFIND', '/dav/calendars/ada/work/', 'ada', $this->token, ['Depth' => '0'])->assertNotFound();
        $this->assertSame(0, DB::table('item_index')->where('calendar_id', $work->calendarid)->count());
    }

    public function test_another_users_calendar_and_a_received_share_are_refused(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $cleo = $this->portalUser('cleo', 'Cleo');
        $this->shareCalendar($bob, $this->ada, SharingService::READ_WRITE);
        $bobs = $this->calendarId($bob);
        $cleos = $this->calendarId($cleo);

        foreach (['deleteCalendar', 'refreshHolidays'] as $action) {
            Livewire::test(Calendar::class)->callAction($action, arguments: ['calendar' => $cleos])->assertNotified('This item no longer exists, or you cannot open it.');
            Livewire::test(Calendar::class)->callAction($action, arguments: ['calendar' => $bobs])->assertNotified('This item no longer exists, or you cannot open it.');
        }

        $this->assertSame(1, DB::table('calendars')->where('id', $bobs)->count());
        $this->assertSame(1, DB::table('calendars')->where('id', $cleos)->count());
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->share($this->ada, CollectionRef::CALENDAR, $bobs, [(int) $cleo->getKey()], SharingService::READ));
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->sharees($this->ada, CollectionRef::CALENDAR, $cleos));
        $this->assertRefused(NotFound::class, fn () => app(PortalCalendars::class)->update($this->ada, $cleos, 'Mine', '#000000', null, false, false));
    }

    public function test_sharing_own_calendars_with_the_admin_panels_rules(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $cleo = $this->portalUser('cleo', 'Cleo');
        $calendar = $this->calendarId($this->ada);
        $arguments = ['type' => CollectionRef::CALENDAR, 'id' => $calendar];
        $this->offer(CollectionRef::CALENDAR, $calendar, ['bob', 'cleo']);

        Livewire::test(Calendar::class)
            ->callAction('shareCollection', data: ['users' => [(int) $bob->getKey(), (int) $cleo->getKey()], 'access' => SharingService::READ], arguments: $arguments)
            ->assertHasNoActionErrors()
            ->assertNotified('Shared');

        $this->assertSame([['bob', SharingService::READ], ['cleo', SharingService::READ]], $this->shares($calendar));
        $this->assertFalse(app(PortalCollections::class)->find($bob, CollectionRef::CALENDAR, $calendar)->isWritable());

        Livewire::test(Calendar::class)
            ->mountAction('shareCollection', $arguments)
            ->assertMountedActionModalSee(['Bob (bob)', 'Cleo (cleo)'])
            ->call('setShareAccess', CollectionRef::CALENDAR, $calendar, (int) $bob->getKey(), SharingService::READ_WRITE)
            ->assertNotified('Access changed')
            ->call('removeShare', CollectionRef::CALENDAR, $calendar, (int) $cleo->getKey())
            ->assertNotified('Share removed');

        $this->assertSame([['bob', SharingService::READ_WRITE]], $this->shares($calendar));

        // Not with themself, not with a disabled user, and only read only or read and write.
        $dora = $this->portalUser('dora', 'Dora');
        $dora->forceFill(['is_active' => false])->save();

        foreach ([[(int) $this->ada->getKey(), SharingService::READ], [(int) $dora->getKey(), SharingService::READ], [(int) $cleo->getKey(), 1]] as [$id, $access]) {
            $this->assertRefused(InvalidItem::class, fn () => app(PortalSharing::class)->share($this->ada, CollectionRef::CALENDAR, $calendar, [$id], $access));
        }

        $this->assertSame([['bob', SharingService::READ_WRITE]], $this->shares($calendar));
    }

    public function test_the_user_search_matches_name_username_or_email_from_two_characters_up_to_ten(): void
    {
        $this->portalUser('bob', 'Bob Builder');
        $this->portalUser('olga', 'Ольга Смирнова');
        $off = $this->portalUser('robert', 'Robert Off');
        $off->forceFill(['is_active' => false])->save();
        $sharing = app(PortalSharing::class);
        $calendar = $this->calendarId($this->ada);
        $names = fn (string $term): array => $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, $term)->pluck('username')->all();

        $this->assertSame([], $names('b'));
        $this->assertSame(['bob'], $names('bo'));
        $this->assertSame(['bob'], $names('BUILDER'));
        $this->assertSame(['olga'], $names('ольга'));
        $this->assertSame(['olga'], $names('olga@example'));
        $this->assertSame([], $names('ada'), 'Never the user themself.');
        $this->assertSame([], $names('robert'), 'Disabled users are not found.');

        for ($i = 1; $i <= 12; $i++) {
            $this->portalUser('user'.$i, 'Many '.$i);
        }

        $this->assertCount(PortalSharing::SEARCH_LIMIT, $names('many'));

        // Someone it is already shared with is not offered again.
        app(SharingService::class)->share(CalendarInstance::query()->where('calendarid', $calendar)->firstOrFail(), User::query()->where('username', 'bob')->firstOrFail(), SharingService::READ);
        $this->assertSame([], $names('bob'));
    }

    public function test_shared_with_me_has_its_own_name_and_color_and_can_be_left(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $bobs = $this->calendarId($bob);
        $owner = CalendarInstance::query()->where('calendarid', $bobs)->where('access', CalendarInstance::OWNER)->firstOrFail();

        Livewire::test(Calendar::class)
            ->assertSee('Shared with me')
            ->mountAction('editCalendar', ['calendar' => $bobs])
            ->assertSchemaComponentDoesNotExist('description')
            ->fillForm(['name' => 'Bob at home', 'color' => '#123456'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $mine = CalendarInstance::query()->where('calendarid', $bobs)->where('principaluri', 'principals/ada')->firstOrFail();
        $this->assertSame(['Bob at home', '#123456'], [$mine->displayname, $mine->calendarcolor]);
        $this->assertNotSame('Bob at home', $owner->fresh()?->displayname);

        Livewire::test(Calendar::class)
            ->callAction('leaveCollection', arguments: ['type' => CollectionRef::CALENDAR, 'id' => $bobs])
            ->assertNotified('You left the share');

        $this->assertSame([], $this->shares($bobs));
        $this->assertNotNull($owner->fresh());
        $this->assertRefused(NotFound::class, fn () => app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $bobs));

        // The owner cannot "leave" their own calendar.
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->leave($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada)));
    }

    public function test_sharing_off_hides_share_and_shared_with_me(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $own = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $this->assertContains('shareCollection', array_column(Livewire::test(Calendar::class)->instance()->calendarMenu($own), 'action'));

        config(['nexusdav.features.sharing' => false]);

        $page = Livewire::test(Calendar::class)->assertDontSee('Shared with me');
        $this->assertNotContains('shareCollection', array_column($page->instance()->calendarMenu($own), 'action'));
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->share($this->ada, CollectionRef::CALENDAR, $own->id, [(int) $bob->getKey()], SharingService::READ));
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->sharees($this->ada, CollectionRef::CALENDAR, $own->id));
    }

    /**
     * @return list<array{0: string, 1: int}>
     */
    private function shares(int $calendarId): array
    {
        return CalendarInstance::query()->where('calendarid', $calendarId)->where('access', '!=', CalendarInstance::OWNER)->orderBy('principaluri')->get()
            ->map(fn (CalendarInstance $share): array => [substr((string) $share->principaluri, strlen('principals/')), (int) $share->access])->all();
    }

    private function portalUser(string $username, string $name): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1', 'display_name' => $name])->save();

        return $user;
    }
}
