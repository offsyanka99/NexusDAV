<?php

namespace Tests\Feature;

use App\Filament\Widgets\Diagnostics\UnsyncedCollectionsTable;
use App\Models\AddressBook;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Portal\CalendarLinks;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PushHelpers;
use Tests\TestCase;

/**
 * PR 109: the last time a client opened a calendar or an address book, and
 * the Not synced list on Diagnostics.
 */
class CollectionAccessTest extends TestCase
{
    use PushHelpers, RefreshDatabase;

    private const CTAG = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/"><d:prop><cs:getctag/></d:prop></d:propfind>';

    private const NAME_ONLY = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:displayname/></d:prop></d:propfind>';

    private const SYNC = '<?xml version="1.0"?><d:sync-collection xmlns:d="DAV:"><d:sync-token/><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'app.url' => 'https://dav.example.org']);
        $this->ada = $this->user('ada');
        $this->token = $this->token($this->ada);
    }

    public function test_a_report_on_one_calendar_stamps_that_calendar_only_and_changes_nothing_else(): void
    {
        $default = $this->calendarId('ada', 'default');
        $work = $this->addCalendar('ada', 'work');
        $book = $this->addressBookId('ada', 'default');
        $before = DB::table('calendars')->where('id', $default)->first(['synctoken']);
        Queue::fake();

        $this->dav('REPORT', '/dav/calendars/ada/default/', 'ada', $this->token, ['Depth' => '1', 'Content-Type' => 'application/xml'], self::SYNC)->assertStatus(207);

        $this->assertNotNull($this->accessed('calendars', $default));
        $this->assertNull($this->accessed('calendars', $work));
        $this->assertNull($this->accessed('addressbooks', $book));
        $this->assertSame($before->synctoken, DB::table('calendars')->where('id', $default)->value('synctoken'));
        $this->assertSame(0, DB::table('calendarchanges')->count());
        Queue::assertNothingPushed();
    }

    public function test_a_second_request_inside_the_minute_does_not_write_again(): void
    {
        $id = $this->calendarId('ada', 'default');

        $this->travelTo(now()->startOfMinute());
        $this->dav('PROPFIND', '/dav/calendars/ada/default/', 'ada', $this->token, ['Depth' => '0'], self::NAME_ONLY)->assertStatus(207);
        $first = $this->accessed('calendars', $id);
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $this->dav('PROPFIND', '/dav/calendars/ada/default/', 'ada', $this->token, ['Depth' => '0'], self::NAME_ONLY)->assertStatus(207);
        $this->assertSame($first, $this->accessed('calendars', $id));

        $this->travel(2)->minutes();
        $this->dav('PROPFIND', '/dav/calendars/ada/default/', 'ada', $this->token, ['Depth' => '0'], self::NAME_ONLY)->assertStatus(207);
        $this->assertNotSame($first, $this->accessed('calendars', $id));
    }

    public function test_a_home_propfind_stamps_each_collection_whose_ctag_it_returned(): void
    {
        $default = $this->calendarId('ada', 'default');
        $work = $this->addCalendar('ada', 'work');
        $book = $this->addressBookId('ada', 'default');

        $this->dav('PROPFIND', '/dav/calendars/ada/', 'ada', $this->token, ['Depth' => '1'], self::NAME_ONLY)->assertStatus(207);
        $this->dav('PROPFIND', '/dav/addressbooks/ada/', 'ada', $this->token, ['Depth' => '1'], self::NAME_ONLY)->assertStatus(207);
        $this->assertNull($this->accessed('calendars', $default));
        $this->assertNull($this->accessed('calendars', $work));
        $this->assertNull($this->accessed('addressbooks', $book));

        $this->dav('PROPFIND', '/dav/calendars/ada/', 'ada', $this->token, ['Depth' => '1'], self::CTAG)->assertStatus(207);
        $this->dav('PROPFIND', '/dav/addressbooks/ada/', 'ada', $this->token, ['Depth' => '1'], self::CTAG)->assertStatus(207);
        $this->assertNotNull($this->accessed('calendars', $default));
        $this->assertNotNull($this->accessed('calendars', $work));
        $this->assertNotNull($this->accessed('addressbooks', $book));
    }

    public function test_a_sharees_request_stamps_the_owners_collection(): void
    {
        $bob = $this->user('bob');
        $bobToken = $this->token($bob);
        $calendar = $this->calendarId('ada', 'default');
        $book = $this->addressBookId('ada', 'default');
        $sharing = app(SharingService::class);
        $calendarShare = $sharing->share(CalendarInstance::query()->where('calendarid', $calendar)->where('access', CalendarInstance::OWNER)->firstOrFail(), $bob, SharingService::READ);
        $bookShare = $sharing->share(AddressBook::query()->findOrFail($book), $bob, SharingService::READ);
        $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $this->token, ['Content-Type' => 'text/calendar'], $this->event('a'))->assertCreated();
        DB::table('calendars')->update(['last_accessed_at' => null]);

        $this->dav('GET', '/dav/calendars/bob/'.$calendarShare->uri.'/a.ics', 'bob', $bobToken)->assertOk();
        $this->dav('PROPFIND', '/dav/addressbooks/bob/'.$bookShare->uri.'/', 'bob', $bobToken, ['Depth' => '0'], self::NAME_ONLY)->assertStatus(207);

        $this->assertNotNull($this->accessed('calendars', $calendar));
        $this->assertNotNull($this->accessed('addressbooks', $book));
        $this->assertNull($this->accessed('calendars', $this->calendarId('bob', 'default')));
        $this->assertNull($this->accessed('addressbooks', $this->addressBookId('bob', 'default')));
    }

    public function test_a_calendar_link_read_stamps_the_calendar(): void
    {
        app(SettingsService::class)->save(['calendar_links' => true]);
        $id = $this->calendarId('ada', 'default');
        $secret = app(CalendarLinks::class)->create($this->ada, $id)->token;

        $this->get('/ical/'.$secret.'.ics')->assertOk();

        $this->assertNotNull($this->accessed('calendars', $id));
    }

    public function test_a_refused_or_rolled_back_request_stamps_nothing(): void
    {
        $id = $this->calendarId('ada', 'default');

        $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $this->token, ['Content-Type' => 'text/calendar'], 'not a calendar')->assertStatus(415);
        $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $this->token, ['Content-Type' => 'text/calendar', 'If-Match' => '"nope"'], $this->event('a'))->assertStatus(412);
        $this->dav('PROPFIND', '/dav/calendars/ada/default/', 'ada', 'ada.wrong', ['Depth' => '0'], self::NAME_ONLY)->assertUnauthorized();

        $this->assertNull($this->accessed('calendars', $id));
        $this->assertSame(0, DB::table('calendarobjects')->count());

        $this->dav('PUT', '/dav/calendars/ada/default/a.ics', 'ada', $this->token, ['Content-Type' => 'text/calendar'], $this->event('a'))->assertCreated();
        $this->assertNotNull($this->accessed('calendars', $id));
    }

    public function test_the_portal_does_not_stamp(): void
    {
        app(SettingsService::class)->save(['portal' => true]);
        $this->ada->forceFill(['password' => Hash::make('ada-password-1234')])->save();
        $this->actingAs($this->ada);

        $this->get('/calendar')->assertOk();
        $this->get('/contacts')->assertOk();

        $this->assertNull($this->accessed('calendars', $this->calendarId('ada', 'default')));
        $this->assertNull($this->accessed('addressbooks', $this->addressBookId('ada', 'default')));
    }

    public function test_the_diagnostics_list_shows_never_and_old_collections_and_hides_fresh_ones(): void
    {
        $fresh = $this->calendarId('ada', 'default');
        $old = $this->addCalendar('ada', 'old-trip');
        $never = $this->addCalendar('ada', 'never-opened');
        DB::table('calendarinstances')->where('calendarid', $fresh)->update(['displayname' => 'Fresh one']);
        DB::table('calendarinstances')->where('calendarid', $old)->update(['displayname' => 'Old trip']);
        DB::table('calendarinstances')->where('calendarid', $never)->update(['displayname' => 'Never opened']);
        DB::table('addressbooks')->where('id', $this->addressBookId('ada', 'default'))->update(['displayname' => 'Ada people', 'last_accessed_at' => now()->subDays(10)]);
        DB::table('calendars')->where('id', $fresh)->update(['last_accessed_at' => now()->subDay()]);
        DB::table('calendars')->where('id', $old)->update(['last_accessed_at' => now()->subDays(45)]);

        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(UnsyncedCollectionsTable::class)
            ->assertSee('Not synced')
            ->assertSee('Old trip')
            ->assertSee('Never opened')
            ->assertSee('Never')
            ->assertDontSee('Fresh one')
            ->assertDontSee('Ada people')
            ->filterTable('period', '7')
            ->assertSee('Ada people')
            ->assertDontSee('Fresh one')
            ->filterTable('period', '365')
            ->assertDontSee('Old trip')
            ->assertSee('Never opened');

        DB::table('calendars')->update(['last_accessed_at' => now()]);
        DB::table('addressbooks')->update(['last_accessed_at' => now()]);
        Livewire::test(UnsyncedCollectionsTable::class)->assertSee('Every collection was synced within this period.');

        $this->get('/admin/diagnostics')->assertOk()->assertSee('Not synced');
    }

    private function accessed(string $table, int $id): ?string
    {
        $value = DB::table($table)->where('id', $id)->value('last_accessed_at');

        return $value === null ? null : (string) $value;
    }

    private function calendarId(string $user, string $uri): int
    {
        return (int) DB::table('calendarinstances')->where('principaluri', 'principals/'.$user)->where('uri', $uri)->value('calendarid');
    }

    private function addressBookId(string $user, string $uri): int
    {
        return (int) DB::table('addressbooks')->where('principaluri', 'principals/'.$user)->where('uri', $uri)->value('id');
    }

    private function addCalendar(string $user, string $uri): int
    {
        $this->dav('MKCALENDAR', '/dav/calendars/'.$user.'/'.$uri.'/', $user, $this->token)->assertCreated();
        $id = $this->calendarId($user, $uri);
        DB::table('calendars')->where('id', $id)->update(['last_accessed_at' => null]);

        return $id;
    }
}
