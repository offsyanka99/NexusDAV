<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Jobs\RefreshBirthdayCalendar;
use App\Models\AddressBook;
use App\Models\BirthdayCalendar;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Birthdays\BirthdayCalendarService;
use App\Services\Birthdays\BirthdayEvents;
use App\Services\Dav\SharingService;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\Portal\PortalCollections;
use App\Services\Scheduling\Tasks\BirthdaysRefreshTask;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 92 of the Version 2 plan: a birthday calendar that the server fills
 * from the contacts of the chosen address books and that clients can read
 * but not change.
 */
class BirthdayCalendarsTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const BOOK = '/dav/addressbooks/ada/default/';

    private User $ada;

    private string $adaToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00', 'UTC'));
        $this->ada = $this->user('ada');
        $this->adaToken = $this->token($this->ada);
    }

    public function test_a_birthday_with_a_year_and_one_without_make_yearly_events(): void
    {
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $this->putCard('alan', 'Alan Turing', 'BDAY:--06-23');
        $this->putCard('leap', 'Leap Day', 'BDAY:1992-02-29');
        $this->putCard('none', 'No Birthday');
        $this->putCard('apple', 'Apple Omit', 'BDAY;X-APPLE-OMIT-YEAR=1604:1604-09-01');
        // A card stored without a UID (written before the server checked).
        DB::table('cards')->insert(['addressbookid' => $this->addressBookId($this->ada), 'uri' => 'nouid.vcf', 'lastmodified' => time(), 'etag' => md5('x'), 'size' => 1,
            'carddata' => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:No Uid\r\nN:Uid;No;;;\r\nBDAY:1970-01-01\r\nEND:VCARD\r\n"]);

        $birthday = $this->create();
        $changes = app(BirthdayCalendarService::class)->refresh($birthday);

        $this->assertSame([$this->addressBookId($this->ada)], $birthday->addressbook_ids);
        $this->assertSame(1, $changes->skipped);
        $this->assertSame(4, DB::table('calendarobjects')->where('calendarid', $birthday->calendar_id)->count());
        $this->assertSame('VEVENT', DB::table('calendars')->where('id', $birthday->calendar_id)->value('components'));

        $grace = $this->birthdayEvent('grace');
        $this->assertStringContainsString('UID:birthday-'.$this->addressBookId($this->ada).'-grace@nexusdav', $grace);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:19850412', $grace);
        $this->assertStringContainsString('DTEND;VALUE=DATE:19850413', $grace);
        $this->assertStringContainsString('RRULE:FREQ=YEARLY', $grace);
        $this->assertStringContainsString("SUMMARY:Grace Hopper's birthday", $grace);
        $this->assertStringContainsString('DESCRIPTION:Turns 42', $grace);
        $this->assertStringContainsString('TRANSP:TRANSPARENT', $grace);

        $alan = $this->birthdayEvent('alan');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20000623', $alan);
        $this->assertStringContainsString('RRULE:FREQ=YEARLY', $alan);
        $this->assertStringNotContainsString('DESCRIPTION', $alan);

        $this->assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=-1', $this->birthdayEvent('leap'));
        $this->assertStringContainsString('DESCRIPTION:Turns 35', $this->birthdayEvent('leap'));

        $apple = $this->birthdayEvent('apple');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20000901', $apple);
        $this->assertStringNotContainsString('DESCRIPTION', $apple);

        // The daily task rewrites the age once the birthday has passed.
        $this->travelTo(CarbonImmutable::parse('2027-04-13 12:00', 'UTC'));
        (new BirthdaysRefreshTask)->run();
        $this->assertStringContainsString('DESCRIPTION:Turns 43', $this->birthdayEvent('grace'));
    }

    public function test_contact_changes_move_and_remove_the_events(): void
    {
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $birthday = $this->create();
        $uri = BirthdayEvents::uri(BirthdayEvents::uid($this->addressBookId($this->ada), 'grace'));

        // A changed birthday and name: the same event, moved.
        $this->putCard('grace', 'Grace B. Hopper', 'BDAY:1985-05-01', 'grace.vcf');
        $event = $this->birthdayEvent('grace');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:19850501', $event);
        $this->assertStringContainsString("SUMMARY:Grace B. Hopper's birthday", $event);
        $this->assertSame([$uri], $this->uris($birthday));

        // The card under a new name keeps its UID, so the event stays.
        $data = (string) $this->dav('GET', self::BOOK.'grace.vcf', 'ada', $this->adaToken)->assertOk()->getContent();
        $this->putDav(self::BOOK.'renamed.vcf', $this->ada, $this->adaToken, $data)->assertCreated();
        $this->dav('DELETE', self::BOOK.'grace.vcf', 'ada', $this->adaToken)->assertNoContent();
        $this->assertSame([$uri], $this->uris($birthday));

        // No BDAY: the event goes.
        $this->putCard('grace', 'Grace B. Hopper', null, 'renamed.vcf');
        $this->assertSame([], $this->uris($birthday));

        $this->putCard('alan', 'Alan Turing', 'BDAY:1912-06-23');
        $this->assertCount(1, $this->uris($birthday));
        $this->dav('DELETE', self::BOOK.'alan.vcf', 'ada', $this->adaToken)->assertNoContent();
        $this->assertSame([], $this->uris($birthday));
    }

    public function test_contact_writes_queue_one_refresh_of_the_calendars_that_read_the_book(): void
    {
        $birthday = $this->create();
        $bob = $this->user('bob');
        $bobToken = $this->token($bob);
        Queue::fake([RefreshBirthdayCalendar::class]);

        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $this->putCard('alan', 'Alan Turing', 'BDAY:1912-06-23');
        $this->dav('DELETE', self::BOOK.'alan.vcf', 'ada', $this->adaToken)->assertNoContent();
        $this->putDav('/dav/addressbooks/bob/default/carol.vcf', $bob, $bobToken, $this->vcard('carol', 'Carol', 'BDAY:1990-03-03'))->assertCreated();

        Queue::assertPushed(RefreshBirthdayCalendar::class, 1);
        Queue::assertPushed(RefreshBirthdayCalendar::class, fn (RefreshBirthdayCalendar $job): bool => $job->calendarId === $birthday->calendar_id);
    }

    public function test_a_shared_book_is_read_only_when_chosen_and_while_shared(): void
    {
        $bob = $this->user('bob');
        $bobToken = $this->token($bob);
        $this->putDav('/dav/addressbooks/bob/default/carol.vcf', $bob, $bobToken, $this->vcard('carol', 'Carol', 'BDAY:1990-03-03'))->assertCreated();
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $bobBook = $this->addressBookId($bob);
        $carol = BirthdayEvents::uri(BirthdayEvents::uid($bobBook, 'carol'));

        $birthday = $this->create();
        $this->assertNotContains($bobBook, $birthday->addressbook_ids);
        $this->assertNotContains($carol, $this->uris($birthday));

        app(BirthdayCalendarService::class)->setBooks($birthday, $this->ada, [$this->addressBookId($this->ada), $bobBook]);
        $this->assertContains($carol, $this->uris($birthday));

        // Bob's own change reaches Ada's calendar.
        $this->putDav('/dav/addressbooks/bob/default/carol.vcf', $bob, $bobToken, $this->vcard('carol', 'Carol', 'BDAY:1990-03-04'))->assertNoContent();
        $this->assertStringContainsString('DTSTART;VALUE=DATE:19900304', $this->eventAt($birthday, $carol));

        // Unshared: the book is not read again, so its events go.
        app(SharingService::class)->unshare(AddressBook::query()->findOrFail($bobBook), $this->ada);
        app(BirthdayCalendarService::class)->refresh($birthday);
        $this->assertNotContains($carol, $this->uris($birthday));
        $this->assertCount(1, $this->uris($birthday));

        // A book the user cannot read cannot be chosen.
        $this->expectException(InvalidArgumentException::class);
        app(BirthdayCalendarService::class)->setBooks($birthday, $this->ada, [$bobBook]);
    }

    public function test_clients_can_read_but_not_change_it_and_the_stores_refuse(): void
    {
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $birthday = $this->create();
        $url = '/dav/calendars/ada/birthdays/';
        $uri = $this->uris($birthday)[0];

        $this->dav('GET', $url.$uri, 'ada', $this->adaToken)->assertOk();
        $this->putDav($url.'mine.ics', $this->ada, $this->adaToken, $this->event('mine'))->assertForbidden();
        $this->putDav($url.$uri, $this->ada, $this->adaToken, $this->event('changed'))->assertForbidden();
        $this->dav('DELETE', $url.$uri, 'ada', $this->adaToken)->assertForbidden();

        $ref = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $birthday->calendar_id);
        $this->assertTrue($ref->birthday);
        $this->assertSame([CollectionRef::REASON_BIRTHDAY], $ref->readOnlyReasons);
        $refused = $this->assertRefused(ReadOnlyCollection::class, fn () => app(CalendarItemStore::class)->create($this->ada, $birthday->calendar_id, 'mine.ics', $this->event('mine')));
        $this->assertSame('Birthday calendars are filled from your contacts.', $refused->body());

        // The owner may rename it and delete it.
        $this->dav('PROPPATCH', $url, 'ada', $this->adaToken, ['Content-Type' => 'application/xml'],
            '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><d:displayname>Bdays</d:displayname></d:prop></d:set></d:propertyupdate>')->assertStatus(207);
        $this->assertSame('Bdays', DB::table('calendarinstances')->where('calendarid', $birthday->calendar_id)->value('displayname'));
        $this->dav('DELETE', $url, 'ada', $this->adaToken)->assertNoContent();
        $this->assertSame(0, BirthdayCalendar::query()->count());
    }

    public function test_it_is_shared_read_only(): void
    {
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $birthday = $this->create();
        $bob = $this->user('bob');
        $bobToken = $this->token($bob);
        $instance = CalendarInstance::query()->where('calendarid', $birthday->calendar_id)->where('access', CalendarInstance::OWNER)->firstOrFail();

        try {
            app(SharingService::class)->share($instance, $bob, SharingService::READ_WRITE);
            $this->fail('A read-write share should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('A birthday calendar can only be shared read only.', $exception->getMessage());
        }

        $share = app(SharingService::class)->share($instance, $bob, SharingService::READ);
        $url = '/dav/calendars/bob/'.$share->uri.'/';
        $this->dav('GET', $url.$this->uris($birthday)[0], 'bob', $bobToken)->assertOk();
        $this->dav('DELETE', $url.$this->uris($birthday)[0], 'bob', $bobToken)->assertForbidden();
        $this->assertSame([CollectionRef::REASON_READ_ONLY_SHARE, CollectionRef::REASON_BIRTHDAY], app(PortalCollections::class)->find($bob, CollectionRef::CALENDAR, $birthday->calendar_id)->readOnlyReasons);
    }

    public function test_a_holiday_refresh_leaves_it_alone(): void
    {
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');
        $birthday = $this->create();
        $holiday = app(HolidayCalendarService::class)->create($this->ada, 'holidays', 'Holidays', '#3366CC', 'CA-ON');
        $before = DB::table('calendars')->where('id', $birthday->calendar_id)->value('synctoken');

        app(HolidayCalendarService::class)->refresh($holiday);
        app(HolidayCalendarService::class)->update($holiday, 'CA-QC', 'fr_CA', ['official']);

        $this->assertSame($before, DB::table('calendars')->where('id', $birthday->calendar_id)->value('synctoken'));
        $this->assertCount(1, $this->uris($birthday));
        $this->assertFalse(app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $holiday->calendar_id)->birthday);
    }

    public function test_the_portal_adds_edits_and_refreshes_it(): void
    {
        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
        $this->putCard('grace', 'Grace Hopper', 'BDAY:1985-04-12');

        Livewire::test(Calendar::class)
            ->mountAction('addBirthdayCalendar')
            ->assertSchemaStateSet(['name' => 'Birthdays', 'books' => [$this->addressBookId($this->ada)]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Created with 1 birthday')
            ->assertSee('Birthday calendar: read only');

        $birthday = BirthdayCalendar::query()->firstOrFail();
        $arguments = ['calendar' => $birthday->calendar_id];

        Livewire::test(Calendar::class)
            ->callAction('refreshBirthdays', arguments: $arguments)
            ->assertNotified('Birthdays refreshed')
            ->mountAction('editCalendar', $arguments)
            ->assertSchemaStateSet(['books' => [$this->addressBookId($this->ada)]])
            ->fillForm(['name' => 'Family birthdays'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('Family birthdays', DB::table('calendarinstances')->where('calendarid', $birthday->calendar_id)->value('displayname'));
    }

    private function create(): BirthdayCalendar
    {
        return app(BirthdayCalendarService::class)->create($this->ada, 'birthdays', 'Birthdays', '#DB2777');
    }

    private function putCard(string $uid, string $name, ?string $birthday = null, ?string $uri = null): void
    {
        $response = $this->putDav(self::BOOK.($uri ?? $uid.'.vcf'), $this->ada, $this->adaToken, $this->vcard($uid, $name, $birthday));
        $this->assertContains($response->getStatusCode(), [201, 204]);
    }

    private function vcard(string $uid, string $name, ?string $birthday): string
    {
        [$given, $family] = array_pad(explode(' ', $name, 2), 2, '');

        return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:{$uid}\r\nFN:{$name}\r\nN:{$family};{$given};;;\r\n".($birthday === null ? '' : $birthday."\r\n")."END:VCARD\r\n";
    }

    /**
     * @return list<string>
     */
    private function uris(BirthdayCalendar $birthday): array
    {
        return DB::table('calendarobjects')->where('calendarid', $birthday->calendar_id)->orderBy('uri')->pluck('uri')->map(static fn (mixed $uri): string => (string) $uri)->all();
    }

    private function birthdayEvent(string $contactUid): string
    {
        $birthday = BirthdayCalendar::query()->firstOrFail();

        return $this->eventAt($birthday, BirthdayEvents::uri(BirthdayEvents::uid($this->addressBookId($this->ada), $contactUid)));
    }

    private function eventAt(BirthdayCalendar $birthday, string $uri): string
    {
        $calendar = (string) CalendarInstance::query()->where('calendarid', $birthday->calendar_id)->where('access', CalendarInstance::OWNER)->value('uri');

        return str_replace("\r\n ", '', $this->body($this->dav('GET', '/dav/calendars/ada/'.$calendar.'/'.$uri, 'ada', $this->adaToken)->assertOk()));
    }
}
