<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Contacts;
use App\Filament\Portal\Notes;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\TooManySearches;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalSharing;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 67: the small fixes from the review of PR 51 to PR 63.
 */
class PortalReviewFixesTest extends TestCase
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
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'UTC'));

        $this->ada = $this->portalUser('ada', 'Ada Lovelace');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_the_sharee_search_is_limited_to_30_a_minute_per_user(): void
    {
        $this->portalUser('bob', 'Bob Builder');
        $sharing = app(PortalSharing::class);
        $calendar = $this->calendarId($this->ada);

        for ($i = 0; $i < PortalSharing::SEARCHES_PER_MINUTE; $i++) {
            $this->assertSame(['bob'], $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, 'bob')->pluck('username')->all());
        }

        // A term that is too short is not a search and does not count.
        $this->assertCount(0, $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, 'b'));
        $this->assertRefused(TooManySearches::class, fn () => $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, 'bob'));

        // Another user is not affected, and the limit ends with the minute.
        $cleo = $this->portalUser('cleo', 'Cleo');
        $this->assertCount(1, $sharing->search($cleo, CollectionRef::CALENDAR, $this->calendarId($cleo), 'bob'));
        $this->travel(61)->seconds();
        $this->assertCount(1, $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, 'bob'));
    }

    public function test_the_share_field_names_and_shares_only_people_a_search_offered(): void
    {
        // Review, issue 1: an id the browser sends without a search reveals and gets nothing.
        $bob = $this->portalUser('bob', 'Bob Builder');
        $cleo = $this->portalUser('cleo', 'Cleo Secret');
        $calendar = $this->calendarId($this->ada);
        $sharing = app(PortalSharing::class);
        $arguments = ['type' => CollectionRef::CALENDAR, 'id' => $calendar];

        $this->assertCount(0, $sharing->offered($this->ada, CollectionRef::CALENDAR, $calendar, [(int) $cleo->getKey()]));
        Livewire::test(Calendar::class)
            ->callAction('shareCollection', data: ['users' => [(int) $cleo->getKey()], 'access' => SharingService::READ], arguments: $arguments)
            ->assertHasActionErrors(['users.0'])
            ->assertDontSee('Cleo Secret');
        $this->assertRefused(InvalidItem::class, fn () => $sharing->share($this->ada, CollectionRef::CALENDAR, $calendar, [(int) $cleo->getKey()], SharingService::READ));
        $this->assertSame([], $sharing->sharees($this->ada, CollectionRef::CALENDAR, $calendar));

        // Offered for this calendar only, not for another collection.
        $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, 'bob');
        $this->assertCount(0, $sharing->offered($this->ada, CollectionRef::ADDRESS_BOOK, $this->addressBookId($this->ada), [(int) $bob->getKey()]));
        Livewire::test(Calendar::class)
            ->callAction('shareCollection', data: ['users' => [(int) $bob->getKey()], 'access' => SharingService::READ], arguments: $arguments)
            ->assertHasNoActionErrors()
            ->assertNotified('Shared');

        // At most 20 at a time, and a Share counts toward the search limit.
        $this->assertRefused(InvalidItem::class, fn () => $sharing->share($this->ada, CollectionRef::CALENDAR, $calendar, range(1000, 1020), SharingService::READ));
        RateLimiter::clear('portal-share-search:'.$this->ada->getKey());

        for ($i = 0; $i < PortalSharing::SEARCHES_PER_MINUTE; $i++) {
            $sharing->share($this->ada, CollectionRef::CALENDAR, $calendar, [(int) $bob->getKey()], SharingService::READ);
        }

        $this->assertRefused(TooManySearches::class, fn () => $sharing->search($this->ada, CollectionRef::CALENDAR, $calendar, 'cleo'));
    }

    public function test_the_note_date_says_what_it_does_and_the_replace_choice_names_recurring_events(): void
    {
        Livewire::test(Notes::class)->mountAction('createNote')->assertMountedActionModalSee('Without a date it is a note, with a date a journal entry.');

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $this->calendarId($this->ada)])
            ->assertMountedActionModalSee('A recurring event is replaced with all its exceptions from the file.');

        Livewire::test(Contacts::class)
            ->mountAction('importCollection', ['type' => CollectionRef::ADDRESS_BOOK, 'id' => $this->addressBookId($this->ada)])
            ->assertMountedActionModalSee('Replace them with the ones in the file')
            ->assertMountedActionModalDontSee('recurring');
    }

    public function test_an_export_that_leaves_objects_out_logs_the_count_and_tells_the_user(): void
    {
        $calendar = $this->calendarId($this->ada);
        $this->putDav('/dav/calendars/ada/default/ok.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VEVENT\r\nUID:ok\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T143000Z\r\nSUMMARY:Fine\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();

        // A clean export says nothing.
        $this->body($this->get('/calendar/export?id='.$calendar)->assertOk());
        $this->assertSame([], $this->notified());

        DB::table('calendarobjects')->insert(['calendarid' => $calendar, 'uri' => 'broken.ics', 'calendardata' => 'this is not a calendar', 'lastmodified' => time(), 'etag' => md5('x'), 'size' => 22, 'componenttype' => 'VEVENT', 'uid' => 'broken']);
        Log::spy();

        $text = $this->body($this->get('/calendar/export?id='.$calendar)->assertOk());
        $this->assertStringContainsString('SUMMARY:Fine', $text);
        $this->assertStringNotContainsString('broken', $text);
        Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context): bool => $level === 'warning' && $message === 'Portal export left items out' && $context === ['username' => 'ada', 'type' => 'calendar', 'skipped' => 1])->once();
        $this->assertSame('1 item could not be exported.', $this->notified()[0] ?? null);

        // An empty card in an address book is left out the same way.
        DB::table('cards')->insert(['addressbookid' => $this->addressBookId($this->ada), 'uri' => 'empty.vcf', 'carddata' => '', 'lastmodified' => time(), 'etag' => md5('y'), 'size' => 0]);
        $this->body($this->get('/contacts/export?id='.$this->addressBookId($this->ada))->assertOk());
        $this->assertSame('1 item could not be exported.', $this->notified()[0] ?? null);
    }

    public function test_a_received_share_shows_who_it_comes_from(): void
    {
        $bob = $this->portalUser('bob', 'Bob Builder');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);
        $refs = app(PortalCollections::class);

        $own = $refs->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $shared = $refs->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($bob));
        $this->assertNull($own->ownerName);
        $this->assertSame('Bob Builder', $shared->ownerName);
        $this->assertNull($refs->find($this->ada, CollectionRef::ADDRESS_BOOK, $this->addressBookId($this->ada))->ownerName);
        $this->assertSame('Bob Builder', $refs->find($this->ada, CollectionRef::ADDRESS_BOOK, $this->addressBookId($bob))->ownerName);

        // The sharee's own name for it does not hide the owner.
        Livewire::test(Calendar::class)->assertSee('from Bob Builder');
        Livewire::test(Contacts::class)->assertSee('from Bob Builder');

        // Bob sees his own collections without it.
        $this->actingAs($bob);
        Livewire::test(Calendar::class)->assertDontSee('from Bob Builder');

        // A collection whose owner has no display name falls back to the username.
        DB::table('users')->where('username', 'bob')->update(['display_name' => '']);
        $this->actingAs($this->ada);
        $this->assertSame('bob', $refs->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($bob))->ownerName);
    }

    /** @return list<string> */
    private function notified(): array
    {
        $mailbox = app(NotificationMailbox::class);

        $mailbox->flush();

        return collect($mailbox->pull())->pluck('title')->values()->all();
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function portalUser(string $username, string $name): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1', 'display_name' => $name])->save();

        return $user;
    }
}
