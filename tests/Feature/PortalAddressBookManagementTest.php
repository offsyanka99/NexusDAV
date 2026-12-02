<?php

namespace Tests\Feature;

use App\Filament\Portal\Contacts;
use App\Models\AddressBook;
use App\Models\AddressBookInstance;
use App\Models\User;
use App\Portal\PortalState;
use App\Services\Dav\SharingService;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\PortalAddressBooks;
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
 * PR 58: a user manages and shares their own address books in the portal.
 */
class PortalAddressBookManagementTest extends TestCase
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

    public function test_create_edit_and_delete_an_address_book_and_the_uri_rules(): void
    {
        Livewire::test(Contacts::class)
            ->assertSee('My address books')
            ->callAction('newAddressBook', data: ['name' => 'Work', 'description' => 'Colleagues'])
            ->assertHasNoActionErrors()
            ->assertNotified('Address book created')
            ->assertSee('Work');

        $work = AddressBook::query()->where('principaluri', 'principals/ada')->where('uri', 'work')->firstOrFail();
        $this->assertSame(['Work', 'Colleagues'], [$work->displayname, $work->description]);
        $this->dav('PROPFIND', '/dav/addressbooks/ada/work/', 'ada', $this->token, ['Depth' => '0'])->assertStatus(207);

        $books = app(PortalAddressBooks::class);
        $this->assertSame('work-2', $books->uri($this->ada, 'Work'));
        $this->assertSame('rabota', $books->uri($this->ada, 'Работа'));
        $this->assertSame('contacts', $books->uri($this->ada, '!!!'));
        $this->assertLessThanOrEqual(60, strlen($books->uri($this->ada, str_repeat('long name ', 20))));

        Livewire::test(Contacts::class)
            ->mountAction('editAddressBook', ['addressBook' => (int) $work->getKey()])
            ->assertSchemaStateSet(['name' => 'Work', 'description' => 'Colleagues'])
            ->fillForm(['name' => 'Office', 'description' => ''])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Address book saved');

        $work->refresh();
        $this->assertSame(['Office', null, 'work'], [$work->displayname, $work->description, $work->uri]);

        $this->putDav('/dav/addressbooks/ada/work/c.vcf', $this->ada, $this->token, "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:c\r\nFN:Grace\r\nN:;Grace;;;\r\nEND:VCARD\r\n")->assertCreated();
        Livewire::test(Contacts::class)
            ->mountAction('deleteAddressBook', ['addressBook' => (int) $work->getKey()])
            ->assertMountedActionModalSee('It is deleted on every device, with 1 contact.')
            ->callMountedAction()
            ->assertNotified('Address book deleted');

        $this->dav('PROPFIND', '/dav/addressbooks/ada/work/', 'ada', $this->token, ['Depth' => '0'])->assertNotFound();
        $this->assertSame(0, DB::table('item_index')->where('addressbook_id', $work->getKey())->count());
    }

    public function test_another_users_address_book_and_a_received_share_are_refused(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $cleo = $this->portalUser('cleo', 'Cleo');
        $this->shareAddressBook($bob, $this->ada, SharingService::READ_WRITE);
        $bobs = $this->addressBookId($bob);
        $cleos = $this->addressBookId($cleo);

        foreach ([$bobs, $cleos] as $id) {
            Livewire::test(Contacts::class)->callAction('deleteAddressBook', arguments: ['addressBook' => $id])->assertNotified('This item no longer exists, or you cannot open it.');
        }

        $this->assertSame(2, AddressBook::query()->whereKey([$bobs, $cleos])->count());
        $this->assertRefused(NotFound::class, fn () => app(PortalAddressBooks::class)->update($this->ada, $cleos, 'Mine', null));
        $this->assertRefused(NotFound::class, fn () => app(PortalAddressBooks::class)->summary($this->ada, $bobs));
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->share($this->ada, CollectionRef::ADDRESS_BOOK, $bobs, [(int) $cleo->getKey()], SharingService::READ));
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->sharees($this->ada, CollectionRef::ADDRESS_BOOK, $cleos));
    }

    public function test_sharing_an_own_address_book(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $cleo = $this->portalUser('cleo', 'Cleo');
        $book = $this->addressBookId($this->ada);
        $arguments = ['type' => CollectionRef::ADDRESS_BOOK, 'id' => $book];
        $this->offer(CollectionRef::ADDRESS_BOOK, $book, ['bob', 'cleo']);

        Livewire::test(Contacts::class)
            ->callAction('shareCollection', data: ['users' => [(int) $bob->getKey(), (int) $cleo->getKey()], 'access' => SharingService::READ], arguments: $arguments)
            ->assertHasNoActionErrors()
            ->assertNotified('Shared');

        $this->assertSame([['bob', SharingService::READ], ['cleo', SharingService::READ]], $this->shares($book));
        $this->assertFalse(app(PortalCollections::class)->find($bob, CollectionRef::ADDRESS_BOOK, $book)->isWritable());

        Livewire::test(Contacts::class)
            ->mountAction('shareCollection', $arguments)
            ->assertMountedActionModalSee(['Bob (bob)', 'Cleo (cleo)', 'Read and write'])
            ->call('setShareAccess', CollectionRef::ADDRESS_BOOK, $book, (int) $bob->getKey(), SharingService::READ_WRITE)
            ->assertNotified('Access changed')
            ->call('removeShare', CollectionRef::ADDRESS_BOOK, $book, (int) $cleo->getKey())
            ->assertNotified('Share removed');

        $this->assertSame([['bob', SharingService::READ_WRITE]], $this->shares($book));
        $this->assertTrue(app(PortalCollections::class)->find($bob, CollectionRef::ADDRESS_BOOK, $book)->isWritable());

        Livewire::test(Contacts::class)
            ->mountAction('deleteAddressBook', ['addressBook' => $book])
            ->assertMountedActionModalSee('The 1 person it is shared with loses it too.');
    }

    public function test_shared_with_me_has_its_own_name_and_can_be_left(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);
        $bobs = $this->addressBookId($bob);
        $ownerName = AddressBook::query()->findOrFail($bobs)->displayname;

        Livewire::test(Contacts::class)
            ->assertSee(['Shared with me', 'Read only'])
            ->mountAction('editAddressBook', ['addressBook' => $bobs])
            ->assertMountedActionModalSee('Only you see this name and description.')
            ->fillForm(['name' => 'Bob family', 'description' => 'His'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Address book saved');

        $mine = AddressBookInstance::query()->where('addressbookid', $bobs)->where('principaluri', 'principals/ada')->firstOrFail();
        $this->assertSame(['Bob family', 'His'], [$mine->displayname, $mine->description]);
        $this->assertSame($ownerName, AddressBook::query()->findOrFail($bobs)->displayname);

        Livewire::test(Contacts::class)
            ->mountAction('leaveCollection', ['type' => CollectionRef::ADDRESS_BOOK, 'id' => $bobs])
            ->assertMountedActionModalSee('It is removed from your address books and devices.')
            ->callMountedAction()
            ->assertNotified('You left the share');

        $this->assertSame([], $this->shares($bobs));
        $this->assertNotNull(AddressBook::query()->find($bobs));
        $this->assertRefused(NotFound::class, fn () => app(PortalCollections::class)->find($this->ada, CollectionRef::ADDRESS_BOOK, $bobs));
        $this->assertRefused(NotFound::class, fn () => app(PortalSharing::class)->leave($this->ada, CollectionRef::ADDRESS_BOOK, $this->addressBookId($this->ada)));
    }

    public function test_the_checkboxes_are_kept_for_the_user(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);
        $own = $this->addressBookId($this->ada);
        $bobs = $this->addressBookId($bob);
        $cleos = $this->addressBookId($this->portalUser('cleo', 'Cleo'));

        Livewire::test(Contacts::class)
            ->call('toggleAddressBook', $bobs)
            ->call('toggleAddressBook', $cleos)
            ->call('toggleAddressBook', $own)
            ->call('toggleAddressBook', $own);

        $this->assertSame([$bobs], app(PortalState::class)->get($this->ada, Contacts::STATE_HIDDEN));
        $html = Livewire::test(Contacts::class)->html();
        $this->assertMatchesRegularExpression('/id="address-book-'.$own.'"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="address-book-'.$bobs.'"[^>]*checked/', $html);
    }

    public function test_sharing_off_hides_share_and_shared_with_me_and_carddav_off_hides_the_app(): void
    {
        $bob = $this->portalUser('bob', 'Bob');
        $this->shareAddressBook($bob, $this->ada, SharingService::READ);
        $own = app(PortalCollections::class)->find($this->ada, CollectionRef::ADDRESS_BOOK, $this->addressBookId($this->ada));
        $this->assertContains('shareCollection', array_column(Livewire::test(Contacts::class)->instance()->addressBookMenu($own), 'action'));

        config(['nexusdav.features.sharing' => false]);

        $page = Livewire::test(Contacts::class)->assertDontSee('Shared with me');
        $this->assertNotContains('shareCollection', array_column($page->instance()->addressBookMenu($own), 'action'));

        $this->get('/contacts')->assertOk()->assertSee('My address books');
        app(SettingsService::class)->save(['carddav' => false]);
        $this->get('/contacts')->assertNotFound();
    }

    /**
     * @return list<array{0: string, 1: int}>
     */
    private function shares(int $addressBookId): array
    {
        return AddressBookInstance::query()->where('addressbookid', $addressBookId)->orderBy('principaluri')->get()
            ->map(fn (AddressBookInstance $share): array => [substr((string) $share->principaluri, strlen('principals/')), (int) $share->access])->all();
    }

    private function portalUser(string $username, string $name): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1', 'display_name' => $name])->save();

        return $user;
    }
}
