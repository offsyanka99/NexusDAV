<?php

namespace Tests\Feature;

use App\Filament\Portal\Contacts;
use App\Models\User;
use App\Portal\PortalState;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\Portal\ContactFields;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Sabre\VObject\Reader;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 59: contacts in the portal.
 */
class PortalContactsTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const BOOK = '/dav/addressbooks/ada/default/';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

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

    public function test_a_contact_made_and_changed_in_the_portal_reaches_a_card_da_v_client(): void
    {
        Livewire::test(Contacts::class)
            ->callAction('createContact', data: [
                'given' => 'Grace', 'family' => 'Hopper', 'display' => '', 'organization' => 'Navy', 'title' => 'Rear admiral',
                'emails' => [['value' => 'grace@example.com', 'type' => 'work']],
                'phones' => [['value' => '+1 555-1234', 'type' => 'cell'], ['value' => '', 'type' => 'home']],
                'addresses' => [['type' => 'home', 'street' => '1 Main St', 'city' => 'Arlington', 'region' => 'VA', 'postal_code' => '22201', 'country' => 'USA']],
                'birthday' => '1906-12-09', 'note' => 'COBOL', 'book' => $this->addressBookId($this->ada),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Contact created');

        $uri = (string) DB::table('item_index')->where('title', 'Grace Hopper')->value('uri');
        $body = $this->body($this->dav('GET', self::BOOK.$uri, 'ada', $this->token)->assertOk());

        foreach (['VERSION:3.0', 'FN:Grace Hopper', 'N:Hopper;Grace;;;', 'ORG:Navy', 'TITLE:Rear admiral', 'EMAIL;TYPE=WORK:grace@example.com', 'TEL;TYPE=CELL:+1 555-1234', 'ADR;TYPE=HOME:;;1 Main St;Arlington;VA;22201;USA', 'BDAY:1906-12-09', 'NOTE:COBOL'] as $line) {
            $this->assertStringContainsString($line, $body);
        }

        $this->assertStringNotContainsString('TYPE=HOME:'."\r\n", $body, 'An empty phone is not written.');

        // The table of the same page renders the saved change without a reload.
        $page = Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($this->recordKey($uri)))
            ->assertSchemaStateSet(['given' => 'Grace', 'family' => 'Hopper', 'display' => 'Grace Hopper', 'birthday' => '1906-12-09'])
            ->fillForm(['given' => 'Amazing Grace', 'display' => '', 'phones' => [['value' => '+1 555-9999', 'type' => 'work']]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Contact saved')
            ->assertSee('Amazing Grace');

        $body = $this->body($this->dav('GET', self::BOOK.$uri, 'ada', $this->token));
        $this->assertStringContainsString('FN:Amazing Grace Hopper', $body);
        $this->assertStringContainsString('TEL;TYPE=WORK:+1 555-9999', $body);
        $this->assertStringNotContainsString('555-1234', $body);
        $this->assertStringContainsString('EMAIL;TYPE=WORK:grace@example.com', $body);

        // The delete goes through the same page: the list drops the contact at once.
        $page->callAction(TestAction::make('deleteContact')->table($this->recordKey($uri)))
            ->assertNotified('Contact deleted')
            ->assertDontSee('Amazing Grace Hopper');
        $this->dav('GET', self::BOOK.$uri, 'ada', $this->token)->assertNotFound();
    }

    public function test_a_vcard_4_contact_stays_4_and_keeps_its_photo_and_unknown_fields(): void
    {
        // As Thunderbird stores it: vCard 4.0, a photo as a data URI, a custom field and a preferred email.
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nPRODID:-//Thunderbird//EN\r\nUID:tb\r\nFN:Ada Lovelace\r\nN:Lovelace;Ada;;;\r\n"
            ."EMAIL;PREF=1:ada@example.com\r\nTEL;VALUE=TEXT;TYPE=home:020 1234\r\nBDAY:--1210\r\nX-CUSTOM-FIELD:keep me\r\n"
            ."item1.URL:https://example.com/a,b\r\nitem1.X-ABLabel:Blog\r\nPHOTO:data:image/png;base64,".self::PNG."\r\nEND:VCARD\r\n";
        $this->putDav(self::BOOK.'tb.vcf', $this->ada, $this->token, $card)->assertCreated();
        $key = $this->recordKey('tb.vcf');

        $html = Livewire::test(Contacts::class)->assertSee(['ada@example.com', '020 1234', '--1210'])->html();
        $this->assertStringContainsString('contacts/photo?addressbook=', $html);
        $this->assertStringContainsString('>AL<', $html);

        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->assertSchemaStateSet(['birthday' => null, 'birthday_text' => '--1210'])
            ->fillForm(['organization' => 'Analytical Engines', 'phones' => [['value' => '020 1234', 'type' => 'home'], ['value' => '07700 900123', 'type' => 'cell']]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        // The stored card, and what a client asking for vCard 4.0 (Thunderbird) gets.
        $body = BinaryValue::toString(DB::table('cards')->where('uri', 'tb.vcf')->value('carddata'));
        $this->assertSame($body, $this->body($this->dav('GET', self::BOOK.'tb.vcf', 'ada', $this->token, ['Accept' => 'text/vcard; version=4.0'])));
        $unfolded = str_replace("\r\n ", '', $body);
        $this->assertStringContainsString('VERSION:4.0', $body);
        $this->assertStringContainsString('ORG:Analytical Engines', $body);
        $this->assertStringContainsString('TEL;TYPE=cell:07700 900123', $body);
        $this->assertStringContainsString('TEL;VALUE=TEXT;TYPE=home:020 1234', $body, 'An unchanged phone keeps its parameters.');
        $this->assertStringContainsString('EMAIL;PREF=1:ada@example.com', $body);
        $this->assertStringContainsString('BDAY:--1210', $body);
        $this->assertStringContainsString('X-CUSTOM-FIELD:keep me', $body);
        $this->assertStringContainsStringIgnoringCase('item1.X-ABLabel:Blog', $body);
        $this->assertStringContainsStringIgnoringCase('item1.URL;VALUE=URI:https://example.com/a,b', $unfolded);
        $this->assertStringContainsString('data:image/png;base64,'.self::PNG, $unfolded, 'The photo is not escaped.');
        $this->assertStringNotContainsString('base64\,', $unfolded);
    }

    public function test_a_vcard_3_photo_is_shown_and_kept_and_a_removed_email_takes_its_label(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:apple\r\nFN:Bob Apple\r\nN:Apple;Bob;;;\r\n"
            ."item1.EMAIL;type=INTERNET;type=HOME;type=pref:bob@example.com\r\nitem1.X-ABLabel:_\$!<Home>!\$_\r\nEMAIL;type=INTERNET;type=WORK:bob@work.example\r\n"
            .'PHOTO;ENCODING=b;TYPE=PNG:'.self::PNG."\r\nEND:VCARD\r\n";
        $this->putDav(self::BOOK.'apple.vcf', $this->ada, $this->token, $card)->assertCreated();
        $key = $this->recordKey('apple.vcf');

        $html = Livewire::test(Contacts::class)->assertSee('Bob Apple')->html();
        $this->assertStringContainsString('contacts/photo?addressbook=', $html);
        $this->assertStringContainsString('uri=apple.vcf', $html);

        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->fillForm(['emails' => [['value' => 'bob@work.example', 'type' => 'work']]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = str_replace("\r\n ", '', $this->body($this->dav('GET', self::BOOK.'apple.vcf', 'ada', $this->token)));
        $this->assertStringContainsString('VERSION:3.0', $body);
        $this->assertStringContainsString('EMAIL;TYPE=INTERNET,WORK:bob@work.example', $body);
        $this->assertStringNotContainsString('bob@example.com', $body);
        $this->assertStringNotContainsString('X-ABLabel', $body);
        $this->assertStringContainsString('PHOTO;ENCODING=b;TYPE=PNG:'.self::PNG, $body);
    }

    public function test_a_changed_entry_keeps_its_parts_parameters_and_group_and_an_unchanged_one_stays_as_stored(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:keep\r\nFN:Cleo Keep\r\nN:Keep;Cleo;;;\r\n"
            ."EMAIL;TYPE=INTERNET,WORK,PREF:cleo@work.example\r\nitem1.TEL;TYPE=CELL;PREF=1:07700 900123\r\nitem1.X-ABLabel:_\$!<Mobile>!\$_\r\n"
            ."TEL;TYPE=HOME:020 1234\r\nitem2.ADR;TYPE=WORK:PO Box 7;Suite 2;1 Main St;Leeds;;LS1;UK\r\nitem2.X-ABLabel:HQ\r\nEND:VCARD\r\n";
        $this->putDav(self::BOOK.'keep.vcf', $this->ada, $this->token, $card)->assertCreated();
        $key = $this->recordKey('keep.vcf');

        $edit = Livewire::test(Contacts::class)->mountAction(TestAction::make('editContact')->table($key));
        $read = ContactFields::read(Reader::read($card));
        $this->assertSame([0], array_column($read['emails'], 'index'));
        $this->assertSame([0, 1], array_column($read['phones'], 'index'));
        $this->assertSame([0], array_column($read['addresses'], 'index'));

        // The street, a phone number and an email are corrected; the second phone is left alone.
        $edit->fillForm([
            'emails' => [['value' => 'cleo@new.example', 'type' => 'work', 'index' => 0]],
            'phones' => [['value' => '07700 900999', 'type' => 'cell', 'index' => 0], ['value' => '020 1234', 'type' => 'home', 'index' => 1]],
            'addresses' => [['type' => 'work', 'street' => '2 Main St', 'city' => 'Leeds', 'region' => '', 'postal_code' => 'LS1', 'country' => 'UK', 'index' => 0]],
        ])->callMountedAction()->assertHasNoActionErrors();

        $body = str_replace("\r\n ", '', $this->body($this->dav('GET', self::BOOK.'keep.vcf', 'ada', $this->token)));
        $this->assertStringContainsString('EMAIL;TYPE=INTERNET,WORK,PREF:cleo@new.example', $body);
        $this->assertStringContainsStringIgnoringCase('item1.TEL;TYPE=CELL;PREF=1:07700 900999', $body);
        $this->assertStringContainsStringIgnoringCase('item1.X-ABLabel:_$!<Mobile>!$_', $body);
        $this->assertStringContainsString('TEL;TYPE=HOME:020 1234', $body);
        $this->assertStringContainsStringIgnoringCase('item2.ADR;TYPE=WORK:PO Box 7;Suite 2;2 Main St;Leeds;;LS1;UK', $body);
        $this->assertStringContainsStringIgnoringCase('item2.X-ABLabel:HQ', $body);

        // A changed type replaces the type and drops the label; other parameters stay.
        Livewire::test(Contacts::class)->mountAction(TestAction::make('editContact')->table($key))
            ->fillForm(['phones' => [['value' => '07700 900999', 'type' => 'work', 'index' => 0], ['value' => '020 1234', 'type' => 'home', 'index' => 1]]])
            ->callMountedAction()->assertHasNoActionErrors();
        $body = str_replace("\r\n ", '', $this->body($this->dav('GET', self::BOOK.'keep.vcf', 'ada', $this->token)));
        $this->assertStringContainsStringIgnoringCase('item1.TEL;PREF=1;TYPE=WORK:07700 900999', $body);
        $this->assertStringNotContainsString('Mobile', $body);
        $this->assertStringContainsStringIgnoringCase('item2.X-ABLabel:HQ', $body);
    }

    public function test_a_new_a_forged_or_repeated_position_copies_nothing(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:forge\r\nFN:Dan Forge\r\nTEL;PREF=1;TYPE=cell:111\r\nEND:VCARD\r\n";
        $this->putDav(self::BOOK.'forge.vcf', $this->ada, $this->token, $card)->assertCreated();
        $key = $this->recordKey('forge.vcf');

        Livewire::test(Contacts::class)->mountAction(TestAction::make('editContact')->table($key))
            ->fillForm(['phones' => [
                ['value' => '222', 'type' => 'cell', 'index' => null],
                ['value' => '333', 'type' => 'cell', 'index' => 9],
                ['value' => '444', 'type' => 'cell', 'index' => 0],
                ['value' => '555', 'type' => 'cell', 'index' => 0],
            ]])->callMountedAction()->assertHasNoActionErrors();

        $body = BinaryValue::toString(DB::table('cards')->where('uri', 'forge.vcf')->value('carddata'));
        $this->assertStringContainsString('TEL;PREF=1;TYPE=cell:444', $body);

        foreach (['222', '333', '555'] as $number) {
            $this->assertStringContainsString('TEL;TYPE=cell:'.$number, $body);
        }

        $this->assertSame(1, substr_count($body, 'PREF=1'));
    }

    public function test_search_over_name_email_and_phone_sorted_by_name_in_the_ticked_address_books(): void
    {
        app(CollectionService::class)->createAddressBook($this->ada, 'work', 'Work', null);
        $this->putDav(self::BOOK.'z.vcf', $this->ada, $this->token, $this->card('z', 'Zoe Zimmer', "N:Zimmer;Zoe;;;\r\nEMAIL:zoe@example.com\r\n"))->assertCreated();
        $this->putDav(self::BOOK.'a.vcf', $this->ada, $this->token, $this->card('a', 'Al Abel', "N:Abel;Al;;;\r\nTEL:+1 (555) 123-4567\r\n"))->assertCreated();
        $this->putDav('/dav/addressbooks/ada/work/w.vcf', $this->ada, $this->token, $this->card('w', 'Walt Work', "N:Work;Walt;;;\r\n"))->assertCreated();

        $html = Livewire::test(Contacts::class)->assertSee(['Al Abel', 'Walt Work', 'Zoe Zimmer'])->html();
        $this->assertTrue(strpos($html, 'Al Abel') < strpos($html, 'Walt Work') && strpos($html, 'Walt Work') < strpos($html, 'Zoe Zimmer'), 'Sorted by family name.');

        Livewire::test(Contacts::class)->searchTable('zimmer')->assertSee('Zoe Zimmer')->assertDontSee('Al Abel');
        Livewire::test(Contacts::class)->searchTable('zoe@example')->assertSee('Zoe Zimmer')->assertDontSee('Al Abel');
        Livewire::test(Contacts::class)->searchTable('5551234567')->assertSee('Al Abel')->assertDontSee('Zoe Zimmer');

        Livewire::test(Contacts::class)->call('toggleAddressBook', $this->addressBookId($this->ada, 'work'))
            ->assertDontSee('Walt Work')->assertSee('Al Abel');
    }

    public function test_read_only_shares_refuse_and_another_users_contact_is_not_reached(): void
    {
        $bob = $this->portalUser('bob');
        $this->putDav('/dav/addressbooks/bob/default/b.vcf', $bob, $this->token($bob), $this->card('b', 'Bob Friend'))->assertCreated();
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);
        $cleo = $this->portalUser('cleo');
        $this->putDav('/dav/addressbooks/cleo/default/c.vcf', $cleo, $this->token($cleo), $this->card('c', 'Cleo Secret'))->assertCreated();

        $page = Livewire::test(Contacts::class)->assertSee('Bob Friend')->assertDontSee('Cleo Secret');
        $key = $this->recordKey('b.vcf');
        $html = $page->html();
        $this->assertStringContainsString('Read only', $html);
        $this->assertStringContainsString('contacts/card?addressbook='.$this->addressBookId($bob), $html);
        $this->assertStringNotContainsString("mountTableAction('editContact'", $html);
        $this->assertStringNotContainsString("mountTableAction('deleteContact'", $html);
        $page->assertActionHidden(TestAction::make('editContact')->table($key))
            ->assertActionHidden(TestAction::make('deleteContact')->table($key));
        $this->assertNull($page->instance()->getTableRecord((string) DB::table('item_index')->where('uri', 'c.vcf')->value('id')));
        $this->get(Contacts::cardUrl($this->addressBookId($bob), 'b.vcf'))->assertOk();
        $this->get(Contacts::cardUrl($this->addressBookId($cleo), 'c.vcf'))->assertNotFound();

        // Only the user's own address book is offered for a new contact; a forged id is refused.
        Livewire::test(Contacts::class)
            ->callAction('createContact', data: ['given' => 'Sneaky', 'book' => $this->addressBookId($bob)])
            ->assertHasActionErrors(['book']);
        $this->assertSame(1, DB::table('cards')->where('addressbookid', $this->addressBookId($bob))->count());

        // Hiding every address book leaves nothing listed; the state is per user.
        Livewire::test(Contacts::class)->call('toggleAddressBook', $this->addressBookId($bob))->assertDontSee('Bob Friend');
        $this->assertSame([$this->addressBookId($bob)], app(PortalState::class)->get($this->ada, Contacts::STATE_HIDDEN));
    }

    public function test_a_conflict_with_a_dav_write_is_not_overwritten(): void
    {
        $this->putDav(self::BOOK.'k.vcf', $this->ada, $this->token, $this->card('k', 'Kim Old'))->assertCreated();
        $key = $this->recordKey('k.vcf');

        $page = Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->fillForm(['display' => 'Kim Portal']);

        $this->putDav(self::BOOK.'k.vcf', $this->ada, $this->token, $this->card('k', 'Kim Phone'))->assertNoContent();

        $page->callMountedAction()->assertNotified('This item was changed on another device. Reload to see the new version.');
        $this->assertStringContainsString('FN:Kim Phone', $this->body($this->dav('GET', self::BOOK.'k.vcf', 'ada', $this->token)));
    }

    public function test_a_contact_needs_a_name_an_organisation_or_an_email(): void
    {
        Livewire::test(Contacts::class)
            ->callAction('createContact', data: ['given' => '', 'family' => '', 'display' => '', 'organization' => '', 'emails' => [], 'phones' => [['value' => '123', 'type' => 'cell']], 'book' => $this->addressBookId($this->ada)])
            ->assertNotified('This could not be saved.');
        $this->assertSame(0, DB::table('cards')->where('addressbookid', $this->addressBookId($this->ada))->count());

        Livewire::test(Contacts::class)
            ->callAction('createContact', data: ['organization' => 'Acme', 'emails' => [], 'phones' => [], 'book' => $this->addressBookId($this->ada)])
            ->assertNotified('Contact created');
        $this->assertSame('Acme', DB::table('item_index')->where('kind', 'contact')->value('title'));
    }

    public function test_the_list_shows_the_name_and_email_and_the_detail_pane_has_edit_delete_and_export(): void
    {
        $this->putDav(self::BOOK.'ac.vcf', $this->ada, $this->token, $this->card('ac', 'Ada Contact', "EMAIL:ada@example.com\r\nTEL:+44 20 1\r\nORG:Analytical Engines\r\n"))->assertCreated();

        $page = Livewire::test(Contacts::class)->assertSeeInOrder(['Ada Contact', 'ada@example.com', 'Analytical Engines', '+44 20 1']);
        $html = $page->html();
        $this->assertStringContainsString('>AC<', $html);
        $phoneAt = strpos($html, '+44 20 1');
        $editAt = strpos($html, "mountTableAction('editContact'");
        $this->assertNotFalse($phoneAt);
        $this->assertNotFalse($editAt);
        $this->assertLessThan($editAt, $phoneAt);
        $this->assertStringContainsString("mountTableAction('deleteContact'", $html);
        $this->assertStringContainsString('contacts/card?addressbook=', $html);
        $this->assertStringContainsString('uri=ac.vcf', $html);
        $this->assertNull($page->instance()->getTable()->getRecordAction([]));

        $key = $this->recordKey('ac.vcf');
        $page->call('selectContact', $key)->assertSee('Analytical Engines');
        $page->call('selectContact', '999999')->assertSee('Analytical Engines');
    }

    public function test_a_photo_is_added_changed_and_removed_in_the_cards_own_version(): void
    {
        $png = base64_decode(self::PNG, true);
        $this->assertIsString($png);

        Livewire::test(Contacts::class)
            ->mountAction('createContact')
            ->assertMountedActionModalSee('The photo will be resized to fit 512 by 512 and saved as a JPEG.')
            ->fillForm([
                'given' => 'Grace', 'family' => 'Hopper', 'book' => $this->addressBookId($this->ada),
                'photo' => UploadedFile::fake()->createWithContent('photo.png', $png),
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Contact created');

        $uri = (string) DB::table('item_index')->where('title', 'Grace Hopper')->value('uri');
        $stored = $this->unfolded(self::BOOK.$uri);
        $this->assertStringContainsString('VERSION:3.0', $stored);
        $this->assertSame(1, preg_match('/PHOTO;ENCODING=b;TYPE=JPEG:([A-Za-z0-9+\/=]+)/', $stored, $match));
        $jpeg = base64_decode($match[1], true);
        $this->assertIsString($jpeg);
        $this->assertStringStartsWith("\xFF\xD8\xFF", $jpeg);
        $this->assertStringStartsWith('data:image/jpeg;base64,', (string) ContactFields::photo(Reader::read($stored)));

        $key = $this->recordKey($uri);
        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->assertMountedActionModalSee('Remove photo')
            ->fillForm(['organization' => 'Navy'])
            ->callMountedAction()
            ->assertNotified('Contact saved');
        $this->assertStringContainsString('PHOTO;ENCODING=b;TYPE=JPEG:'.$match[1], $this->unfolded(self::BOOK.$uri));

        $replacement = UploadedFile::fake()->createWithContent('next.png', $this->solidPng(8, 8, 0, 180, 40));
        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->fillForm(['photo' => $replacement, 'remove_photo' => true])
            ->callMountedAction()
            ->assertNotified('Contact saved');
        $changed = $this->unfolded(self::BOOK.$uri);
        $this->assertSame(1, preg_match('/PHOTO;ENCODING=b;TYPE=JPEG:([A-Za-z0-9+\/=]+)/', $changed, $next));
        $this->assertNotSame($match[1], $next[1]);

        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->fillForm(['remove_photo' => true])
            ->callMountedAction()
            ->assertNotified('Contact saved');
        $this->assertStringNotContainsString('PHOTO', $this->unfolded(self::BOOK.$uri));
    }

    public function test_a_vcard_4_photo_upload_stays_a_data_uri_with_the_comma(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:photo\r\nFN:Ada Lovelace\r\nN:Lovelace;Ada;;;\r\nEND:VCARD\r\n";
        $this->putDav(self::BOOK.'photo.vcf', $this->ada, $this->token, $card)->assertCreated();
        $png = base64_decode(self::PNG, true);
        $this->assertIsString($png);

        Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($this->recordKey('photo.vcf')))
            ->fillForm(['photo' => UploadedFile::fake()->createWithContent('photo.png', $png)])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $unfolded = str_replace("\r\n ", '', BinaryValue::toString(DB::table('cards')->where('uri', 'photo.vcf')->value('carddata')));
        $this->assertStringContainsString('VERSION:4.0', $unfolded);
        $this->assertStringContainsString('data:image/jpeg;base64,', $unfolded);
        $this->assertStringNotContainsString('base64\,', $unfolded);
        $this->assertStringStartsWith('data:image/jpeg;base64,', (string) ContactFields::photo(Reader::read($unfolded)));
    }

    public function test_a_photo_of_the_wrong_type_is_refused(): void
    {
        Livewire::test(Contacts::class)
            ->callAction('createContact', data: [
                'given' => 'Bad', 'book' => $this->addressBookId($this->ada),
                'photo' => UploadedFile::fake()->createWithContent('photo.png', 'not-an-image'),
            ])
            ->assertNotified('This could not be saved.');

        $this->assertSame(0, DB::table('cards')->count());
    }

    public function test_a_stored_photo_shows_in_the_list_the_details_and_at_the_top_of_edit(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:pic\r\nFN:Ada Photo\r\nN:Photo;Ada;;;\r\n"
            .'PHOTO;ENCODING=b;TYPE=PNG:'.self::PNG."\r\nEND:VCARD\r\n";
        $this->putDav(self::BOOK.'pic.vcf', $this->ada, $this->token, $card)->assertCreated();
        $this->putDav(self::BOOK.'plain.vcf', $this->ada, $this->token, $this->card('plain', 'Bea Plain', "N:Plain;Bea;;;\r\n"))->assertCreated();

        $html = Livewire::test(Contacts::class)->assertSee(['Ada Photo', 'Bea Plain'])->html();
        $this->assertStringContainsString('contacts/photo?addressbook=', $html);
        $this->assertStringContainsString('uri=pic.vcf', $html);
        $this->assertStringNotContainsString('uri=plain.vcf', $html);
        $this->assertStringContainsString('>AP<', $html);
        $this->assertStringContainsString('>BP<', $html);

        $key = $this->recordKey('pic.vcf');

        $edit = Livewire::test(Contacts::class)
            ->mountAction(TestAction::make('editContact')->table($key))
            ->assertMountedActionModalSee(['Change photo', 'Remove photo'], false);
        $modal = $edit->getMountedActionModalHtml();
        $this->assertIsString($modal);
        $photoAt = strpos($modal, 'alt="Photo"');
        $nameAt = strpos($modal, 'First name');
        $this->assertNotFalse($photoAt);
        $this->assertNotFalse($nameAt);
        $this->assertLessThan($nameAt, $photoAt);
        $this->assertStringContainsString('nexusdav-photo-pair', $modal);
        $this->assertStringNotContainsString('type="checkbox"', $modal);

        $edit->fillForm(['remove_photo' => true])
            ->assertMountedActionModalDontSeeHtml('alt="Photo"')
            ->assertMountedActionModalSee('Keep photo');

        $url = Contacts::photoUrl($this->addressBookId($this->ada), 'pic.vcf');
        $response = $this->get($url)->assertOk();
        $this->assertStringStartsWith('image/jpeg', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith("\xFF\xD8", $this->body($response));
        $this->get(Contacts::photoUrl($this->addressBookId($this->ada), 'plain.vcf'))->assertNotFound();
        $this->get(Contacts::photoUrl($this->addressBookId($this->portalUser('bob')), 'pic.vcf'))->assertNotFound();
        $this->get('/contacts/photo')->assertNotFound();

        $exported = $this->get(Contacts::cardUrl($this->addressBookId($this->ada), 'pic.vcf'))->assertOk();
        $this->assertStringStartsWith('text/vcard', (string) $exported->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $exported->headers->get('Content-Disposition'));
        $this->assertStringContainsString('FN:Ada Photo', $this->body($exported));
        $this->assertStringContainsString('PHOTO;ENCODING=b;TYPE=PNG:'.self::PNG, $this->body($exported));
        $this->get('/contacts/card')->assertNotFound();
    }

    public function test_an_uploaded_photo_shows_in_the_circle_before_saving(): void
    {
        $png = base64_decode(self::PNG, true);
        $this->assertIsString($png);

        Livewire::test(Contacts::class)
            ->mountAction('createContact')
            ->assertMountedActionModalDontSeeHtml('alt="Photo"')
            ->fillForm(['photo' => UploadedFile::fake()->createWithContent('photo.png', $png)])
            ->assertMountedActionModalSeeHtml('alt="Photo"')
            ->assertMountedActionModalSeeHtml('/preview-file/');

        $this->assertSame(0, DB::table('cards')->count());
    }

    public function test_initials_are_two_letters_and_choosing_a_row_opens_that_contact(): void
    {
        $this->assertSame('YV', Contacts::initials('Vovchenko, Yury'));
        $this->assertSame('AL', Contacts::initials('Ada Lovelace'));
        $this->assertSame('YU', Contacts::initials('yuryv'));
        $this->assertSame('', Contacts::initials(''));
        $this->assertSame('A', Contacts::initials('A'));

        $this->putDav(self::BOOK.'vov.vcf', $this->ada, $this->token, $this->card('vov', 'Vovchenko, Yury', "N:Vovchenko;Yury;;;\r\nEMAIL:yury@example.com\r\n"))->assertCreated();
        $this->putDav(self::BOOK.'one.vcf', $this->ada, $this->token, $this->card('one', 'yuryv', "N:yuryv;;;;\r\nEMAIL:one@example.com\r\n"))->assertCreated();

        $page = Livewire::test(Contacts::class)->assertSee(['Vovchenko, Yury', 'yury@example.com', 'yuryv', 'one@example.com']);
        $html = $page->html();
        $this->assertStringContainsString('>YV<', $html);
        $this->assertStringContainsString('>YU<', $html);
        $this->assertStringContainsString('uri=vov.vcf', $html);
        $this->assertStringNotContainsString('uri=one.vcf', $html);

        $page->call('selectContact', $this->recordKey('one.vcf'));
        $opened = $page->html();
        $this->assertStringContainsString('uri=one.vcf', $opened);
        $this->assertStringNotContainsString('uri=vov.vcf', $opened);
        $this->assertStringContainsString("mountTableAction('editContact'", $opened);
        $this->assertStringContainsString('Export', $opened);
    }

    private function unfolded(string $path): string
    {
        return str_replace("\r\n ", '', $this->body($this->dav('GET', $path, 'ada', $this->token)->assertOk()));
    }

    private function solidPng(int $width, int $height, int $red, int $green, int $blue): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, $red, $green, $blue);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color === false ? 0 : $color);
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private function card(string $uid, string $name, string $extra = ''): string
    {
        return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$uid\r\nFN:$name\r\n".(str_contains($extra, 'N:') ? '' : "N:;$name;;;\r\n")."{$extra}END:VCARD\r\n";
    }

    private function recordKey(string $uri): string
    {
        return (string) DB::table('item_index')->where('uri', $uri)->value('id');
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
