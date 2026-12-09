<?php

namespace Tests\Feature;

use App\Filament\Portal\ContactsDuplicates;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Portal\ContactDuplicates;
use App\Services\Portal\ContactMerge;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Sabre\DAV\Sharing\Plugin as SharingPlugin;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 91 of the Version 2 plan: finding duplicate contacts and merging them.
 */
class ContactDuplicatesTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const BOOK = '/dav/addressbooks/ada/default/';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $ada;

    private string $adaToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = $this->user('ada');
        $this->adaToken = $this->token($this->ada);
    }

    public function test_an_email_in_another_case_makes_a_group_across_books(): void
    {
        app(CollectionService::class)->createAddressBook($this->ada, 'work', 'Work', null);
        $this->putCard(self::BOOK, 'grace', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:GRACE@example.com ']);
        $this->putCard('/dav/addressbooks/ada/work/', 'grace2', ['FN:Admiral Hopper', 'N:Hopper;Admiral;;;', 'EMAIL:grace@example.com']);
        $this->putCard(self::BOOK, 'alan', ['FN:Alan Turing', 'N:Turing;Alan;;;', 'EMAIL:alan@example.com']);

        $this->assertSame([['grace.vcf', 'grace2.vcf']], $this->duplicateGroups());
    }

    public function test_a_phone_and_a_name_match_but_a_name_or_a_phone_alone_does_not(): void
    {
        $this->putCard(self::BOOK, 'a', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'TEL:+44 20 7946 0958']);
        $this->putCard(self::BOOK, 'b', ['FN:G. Hopper', 'N:hopper;grace;;;', 'TEL:020 7946 0958']);
        // The same name, another phone.
        $this->putCard(self::BOOK, 'c', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'TEL:555-1234']);
        // The same phone, another name.
        $this->putCard(self::BOOK, 'd', ['FN:Alan Turing', 'N:Turing;Alan;;;', 'TEL:+44 20 7946 0958']);
        // Short numbers are compared whole.
        $this->putCard(self::BOOK, 'e', ['FN:Ada', 'N:Lovelace;Ada;;;', 'TEL:1234']);
        $this->putCard(self::BOOK, 'f', ['FN:Ada', 'N:Lovelace;Ada;;;', 'TEL:91234']);

        $this->assertSame([['a.vcf', 'b.vcf']], $this->duplicateGroups());
    }

    public function test_pairs_chain_into_one_group_and_a_large_group_is_not_offered(): void
    {
        $this->putCard(self::BOOK, 'a', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:grace@example.com']);
        $this->putCard(self::BOOK, 'b', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:grace@example.com', 'TEL:555-1234']);
        $this->putCard(self::BOOK, 'c', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:hopper@navy.mil', 'TEL:5551234']);

        for ($i = 0; $i <= ContactDuplicates::MAX_GROUP; $i++) {
            $this->putCard(self::BOOK, 'same'.$i, ['FN:Same '.$i, 'N:'.$i.';Same;;;', 'EMAIL:same@example.com']);
        }

        $groups = $this->duplicateGroups();
        $this->assertSame(['a.vcf', 'b.vcf', 'c.vcf'], $groups[0]);
        $this->assertCount(ContactDuplicates::MAX_GROUP + 1, $groups[1]);

        $this->portal();
        Livewire::test(ContactsDuplicates::class)
            ->assertSee('Too many contacts to merge at once (more than 20).')
            ->assertActionVisible(TestAction::make('merge')->table($this->groupKey(['a.vcf', 'b.vcf', 'c.vcf'])))
            ->assertActionHidden(TestAction::make('merge')->table($this->groupKey(array_map(static fn (int $i): string => 'same'.$i.'.vcf', range(0, ContactDuplicates::MAX_GROUP)))));
    }

    public function test_the_scan_stops_after_the_first_contacts_and_says_so(): void
    {
        $book = (int) DB::table('addressbooks')->where('principaluri', 'principals/ada')->where('uri', 'default')->value('id');

        foreach (array_chunk(range(1, ContactDuplicates::MAX_SCAN), 500) as $chunk) {
            DB::table('item_index')->insert(array_map(static fn (int $i): array => [
                'addressbook_id' => $book, 'uri' => 'filler'.$i.'.vcf', 'kind' => 'contact', 'title' => 'Filler '.$i, 'etag' => 'e', 'indexer_version' => 1,
            ], $chunk));
        }

        $this->putCard(self::BOOK, 'a', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:grace@example.com']);
        $this->putCard(self::BOOK, 'b', ['FN:G. Hopper', 'N:Hopper;G.;;;', 'EMAIL:grace@example.com']);

        $this->assertSame([], $this->duplicateGroups());
        $this->assertTrue(app(ContactDuplicates::class)->capped($this->ada));
        $this->portal();
        Livewire::test(ContactsDuplicates::class)->assertSee('Only the first 20,000 contacts were compared.');

        DB::table('item_index')->whereIn('uri', ['filler1.vcf', 'filler2.vcf'])->delete();
        $this->assertSame([['a.vcf', 'b.vcf']], $this->duplicateGroups());
        $this->assertFalse(app(ContactDuplicates::class)->capped($this->ada));
        Livewire::test(ContactsDuplicates::class)->assertDontSee('contacts were compared');
    }

    public function test_merge_keeps_one_card_with_the_chosen_fields_and_a_client_sees_one(): void
    {
        $this->putCard(self::BOOK, 'old', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'ORG:Navy', 'EMAIL;TYPE=HOME:grace@example.com', 'TEL;TYPE=CELL:111 111', 'NOTE:Old note', 'X-CUSTOM:keep me']);
        $this->putCard(self::BOOK, 'new', ['FN:G. Hopper', 'N:Hopper;G.;;;', 'TITLE:Admiral', 'EMAIL:Grace@Example.com', 'EMAIL;TYPE=WORK:grace@navy.mil', 'TEL:222 222', 'BDAY:1906-12-09', 'NOTE:New note', 'X-OTHER:not taken', 'PHOTO;ENCODING=b;TYPE=PNG:'.self::PNG]);
        DB::table('cards')->where('uri', 'old.vcf')->update(['lastmodified' => 1000]);
        DB::table('cards')->where('uri', 'new.vcf')->update(['lastmodified' => 2000]);
        $group = $this->groupKey(['old.vcf', 'new.vcf']);

        $this->portal();
        Livewire::test(ContactsDuplicates::class)
            ->mountAction(TestAction::make('merge')->table($group))
            // The newest card is kept by default, with its own values.
            ->assertSchemaStateSet(['keeper' => 'm1', 'name' => 'm1', 'note' => 'm1', 'photo' => 'm1', 'emails' => ['m0-0', 'm1-1'], 'phones' => ['m0-0', 'm1-0']])
            ->fillForm(['keeper' => 'm0', 'name' => 'm1', 'note' => 'm0', 'phones' => ['m0-0']])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Contact merged');

        $this->dav('GET', self::BOOK.'new.vcf', 'ada', $this->adaToken)->assertNotFound();
        $card = Reader::read($this->body($this->dav('GET', self::BOOK.'old.vcf', 'ada', $this->adaToken)->assertOk()));
        $this->assertInstanceOf(VCard::class, $card);
        $this->assertSame('G. Hopper', (string) $card->FN);
        $this->assertSame('Hopper;G.;;;', (string) $card->N);
        $this->assertSame('Navy', (string) $card->ORG);
        $this->assertSame('Admiral', (string) $card->TITLE);
        $this->assertSame('Old note', (string) $card->NOTE);
        $this->assertSame('1906-12-09', (string) $card->BDAY);
        $this->assertSame(['grace@example.com', 'grace@navy.mil'], array_map('strval', $card->select('EMAIL')));
        $this->assertSame(['111 111'], array_map('strval', $card->select('TEL')));
        $this->assertSame('keep me', (string) $card->{'X-CUSTOM'});
        $this->assertFalse(isset($card->{'X-OTHER'}));
        $this->assertSame(base64_decode(self::PNG), $card->PHOTO->getValue());

        $listing = $this->body($this->dav('PROPFIND', self::BOOK, 'ada', $this->adaToken, ['Depth' => '1'], '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>'));
        $this->assertSame(1, substr_count($listing, '.vcf</d:href>'));
    }

    public function test_a_card_changed_since_the_form_opened_refuses_the_merge(): void
    {
        $this->putCard(self::BOOK, 'a', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:grace@example.com']);
        $this->putCard(self::BOOK, 'b', ['FN:G. Hopper', 'N:Hopper;G.;;;', 'EMAIL:grace@example.com']);
        $group = $this->groupKey(['a.vcf', 'b.vcf']);

        $this->portal();
        $page = Livewire::test(ContactsDuplicates::class)->mountAction(TestAction::make('merge')->table($group));
        $this->putCard(self::BOOK, 'b', ['FN:G. Hopper', 'N:Hopper;G.;;;', 'EMAIL:grace@example.com', 'NOTE:changed'], false);
        $page->callMountedAction()->assertNotified(__('This item was changed on another device. Reload to see the new version.'));

        $this->dav('GET', self::BOOK.'a.vcf', 'ada', $this->adaToken)->assertOk();
        $this->dav('GET', self::BOOK.'b.vcf', 'ada', $this->adaToken)->assertOk();
    }

    public function test_a_copy_in_a_read_only_book_stays_and_its_fields_can_be_copied(): void
    {
        $bob = $this->user('bob');
        $bobToken = $this->token($bob);
        $this->putCard(self::BOOK, 'mine', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:grace@example.com']);
        $this->putDav('/dav/addressbooks/bob/default/theirs.vcf', $bob, $bobToken, $this->vcard('theirs', ['FN:Grace Hopper', 'N:Hopper;Grace;;;', 'EMAIL:grace@example.com', 'TITLE:Rear Admiral']))->assertCreated();
        $this->shareAddressBook($bob, $this->ada, SharingPlugin::ACCESS_READ);
        $group = $this->groupKey(['mine.vcf', 'theirs.vcf']);

        // Another user cannot open the group.
        $carol = $this->user('carol');
        $this->assertRefused(NotFound::class, fn () => app(ContactMerge::class)->members($carol, array_map('intval', explode('-', $group))));

        $this->portal();
        Livewire::test(ContactsDuplicates::class)
            ->mountAction(TestAction::make('merge')->table($group))
            ->assertMountedActionModalSee('Also in an address book you cannot change')
            ->callMountedAction()
            ->assertNotified('Contact merged');

        $this->assertStringContainsString('TITLE:Rear Admiral', $this->body($this->dav('GET', self::BOOK.'mine.vcf', 'ada', $this->adaToken)->assertOk()));
        $this->dav('GET', '/dav/addressbooks/bob/default/theirs.vcf', 'bob', $bobToken)->assertOk();
    }

    public function test_the_contacts_page_links_to_the_duplicates(): void
    {
        $this->portal();

        $this->get('/contacts')->assertOk()->assertSee('Find duplicates');
        $this->get('/contacts/duplicates')->assertOk()->assertSee('No duplicates found');
    }

    private function portal(): void
    {
        app(SettingsService::class)->save(['portal' => true]);
        $this->ada->forceFill(['password' => Hash::make('portal-password')])->save();
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
    }

    /**
     * @param  list<string>  $lines
     */
    private function putCard(string $book, string $uid, array $lines, bool $new = true): void
    {
        $response = $this->putDav($book.$uid.'.vcf', $this->ada, $this->adaToken, $this->vcard($uid, $lines));
        $new ? $response->assertCreated() : $response->assertNoContent();
    }

    /**
     * @param  list<string>  $lines
     */
    private function vcard(string $uid, array $lines): string
    {
        return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$uid\r\n".implode("\r\n", $lines)."\r\nEND:VCARD\r\n";
    }

    /**
     * The groups found for Ada, as the URIs of their cards.
     *
     * @return list<list<string>>
     */
    private function duplicateGroups(): array
    {
        return array_map(
            static fn (array $group): array => array_map(static fn (array $contact): string => $contact['uri'], $group),
            app(ContactDuplicates::class)->groups($this->ada),
        );
    }

    /**
     * @param  list<string>  $uris
     */
    private function groupKey(array $uris): string
    {
        return implode('-', DB::table('item_index')->where('kind', 'contact')->whereIn('uri', $uris)->orderBy('id')->pluck('id')->all());
    }
}
