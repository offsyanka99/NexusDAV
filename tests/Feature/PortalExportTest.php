<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Portal\Contacts;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Sabre\VObject\Reader;
use Sabre\VObject\Splitter\VCard;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 62: export of calendars (.ics) and address books (.vcf).
 */
class PortalExportTest extends TestCase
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

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_a_calendar_exports_every_event_task_and_note_with_each_timezone_once(): void
    {
        $zone = "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";
        app(CollectionService::class)->createCalendar($this->ada, 'work', 'Work / "Plans"', null, '#3366CC', true, true);

        foreach ([
            ['a', "{$zone}BEGIN:VEVENT\r\nUID:a\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261102T143000\r\nSUMMARY:Meeting\r\nEND:VEVENT\r\n"],
            ['b', "{$zone}BEGIN:VEVENT\r\nUID:b\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261103T090000\r\nSUMMARY:Standup\r\nRRULE:FREQ=DAILY\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:b\r\nRECURRENCE-ID;TZID=Europe/Berlin:20261104T090000\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20261104T100000\r\nSUMMARY:Standup late\r\nEND:VEVENT\r\n"],
            ['c', "BEGIN:VTODO\r\nUID:c\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Pay rent\r\nEND:VTODO\r\n"],
            ['d', "BEGIN:VJOURNAL\r\nUID:d\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Ideas\r\nDESCRIPTION:Line one\\nLine two\r\nEND:VJOURNAL\r\n"],
        ] as [$uid, $body]) {
            $this->putDav("/dav/calendars/ada/work/$uid.ics", $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\n$body"."END:VCALENDAR\r\n")->assertCreated();
        }

        $response = $this->get('/calendar/export?id='.$this->calendarId($this->ada, 'work'))->assertOk();
        $this->assertStringStartsWith('text/calendar', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString("filename*=utf-8''Work%20%20%20%22Plans%22.ics", (string) $response->headers->get('Content-Disposition'));
        $text = $this->body($response);

        $this->assertSame(1, substr_count($text, 'BEGIN:VTIMEZONE'), 'Each time zone is in the file once.');
        $this->assertSame(1, substr_count($text, 'BEGIN:VCALENDAR'));
        $this->assertSame(3, substr_count($text, 'BEGIN:VEVENT'), 'A recurring event and its override are both there.');
        $this->assertStringContainsString('Line one\nLine two', $text);

        // It is a valid calendar a client can import, and every item is in it.
        $calendar = Reader::read($text);
        $this->assertSame([], $calendar->validate());
        $this->assertSame(['Meeting', 'Standup', 'Standup late'], array_map('strval', array_column(array_map(fn ($event) => ['s' => $event->SUMMARY], $calendar->select('VEVENT')), 's')));
        $this->assertSame('Pay rent', (string) $calendar->VTODO->SUMMARY);
        $this->assertSame('Ideas', (string) $calendar->VJOURNAL->SUMMARY);
        $this->assertSame('Europe/Berlin', (string) $calendar->VTIMEZONE->TZID);

        // An empty calendar is a file that parses and holds nothing.
        $empty = Reader::read($this->body($this->get('/calendar/export?id='.$this->calendarId($this->ada))->assertOk()));
        $this->assertCount(0, $empty->getComponents());
    }

    public function test_an_address_book_exports_every_card_as_stored(): void
    {
        $v4 = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:tb\r\nFN:Ada Lovelace\r\nN:Lovelace;Ada;;;\r\nPHOTO:data:image/png;base64,iVBORw0KGgo=\r\nX-CUSTOM:keep\r\nEND:VCARD\r\n";
        $v3 = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:ap\r\nFN:Bob Apple\r\nN:Apple;Bob;;;\r\nEND:VCARD\r\n";
        $this->putDav('/dav/addressbooks/ada/default/tb.vcf', $this->ada, $this->token, $v4)->assertCreated();
        $this->putDav('/dav/addressbooks/ada/default/ap.vcf', $this->ada, $this->token, $v3)->assertCreated();

        $response = $this->get('/contacts/export?id='.$this->addressBookId($this->ada))->assertOk();
        $this->assertStringStartsWith('text/vcard', (string) $response->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/filename=.*\.vcf/', (string) $response->headers->get('Content-Disposition'));
        $text = $this->body($response);

        $this->assertSame(2, substr_count($text, 'BEGIN:VCARD'));
        $this->assertStringContainsString('VERSION:4.0', $text);
        $this->assertStringContainsString('VERSION:3.0', $text);
        $this->assertStringContainsString('data:image/png;base64,iVBORw0KGgo=', $text);
        $this->assertStringContainsString('X-CUSTOM:keep', $text);

        $cards = [];
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $splitter = new VCard($stream);
        while ($card = $splitter->getNext()) {
            $cards[] = (string) $card->FN;
        }
        sort($cards);
        $this->assertSame(['Ada Lovelace', 'Bob Apple'], $cards);
    }

    public function test_received_shares_export_and_another_users_collection_is_refused(): void
    {
        $bob = $this->portalUser('bob');
        $cleo = $this->portalUser('cleo');
        $this->putDav('/dav/calendars/bob/default/e.ics', $bob, $this->token($bob), "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T143000Z\r\nSUMMARY:Bob event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();
        $this->putDav('/dav/addressbooks/bob/default/c.vcf', $bob, $this->token($bob), "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:c\r\nFN:Bob Friend\r\nN:;Bob Friend;;;\r\nEND:VCARD\r\n")->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);

        $this->assertStringContainsString('Bob event', $this->body($this->get('/calendar/export?id='.$this->calendarId($bob))->assertOk()));
        $this->assertStringContainsString('bob friend', mb_strtolower($this->body($this->get('/contacts/export?id='.$this->addressBookId($bob))->assertOk())));

        // Another user's collection, a missing id and a bad id answer 404.
        $this->get('/calendar/export?id='.$this->calendarId($cleo))->assertNotFound();
        $this->get('/contacts/export?id='.$this->addressBookId($cleo))->assertNotFound();
        $this->get('/calendar/export?id=999999')->assertNotFound();
        $this->get('/calendar/export?id=abc')->assertNotFound();
        $this->get('/calendar/export')->assertNotFound();

        // After the share is gone, so is the export.
        app(SharingService::class)->unshare(CalendarInstance::query()->where('calendarid', $this->calendarId($bob))->where('access', CalendarInstance::OWNER)->firstOrFail(), $this->ada);
        $this->get('/calendar/export?id='.$this->calendarId($bob))->assertNotFound();
    }

    public function test_the_menus_offer_export_for_own_collections_and_received_shares(): void
    {
        $bob = $this->portalUser('bob');
        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);

        $calendar = Livewire::test(Calendar::class);
        $contacts = Livewire::test(Contacts::class);

        foreach ([$this->calendarId($this->ada), $this->calendarId($bob)] as $id) {
            $calendar->assertSeeHtml('calendar/export?id='.$id);
        }

        foreach ([$this->addressBookId($this->ada), $this->addressBookId($bob)] as $id) {
            $contacts->assertSeeHtml('contacts/export?id='.$id);
        }

        $calendar->assertSee('Export ICS');
        $contacts->assertSee('Export VCF');

        app(SettingsService::class)->save(['caldav' => false]);
        $this->get('/calendar/export?id='.$this->calendarId($this->ada))->assertNotFound();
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
