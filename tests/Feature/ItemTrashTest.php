<?php

namespace Tests\Feature;

use App\Filament\Portal\CalendarTrash;
use App\Filament\Portal\Contacts;
use App\Filament\Portal\ContactsTrash;
use App\Filament\Portal\Notes;
use App\Filament\Portal\NotesTrash;
use App\Filament\Portal\Tasks;
use App\Filament\Portal\TasksTrash;
use App\Models\ItemIndex;
use App\Models\User;
use App\Services\Dav\CalendarBackend;
use App\Services\Dav\ItemTrash;
use App\Services\Dav\SharingService;
use App\Services\FactoryReset;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\ContactStore;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\Portal\TrashedItems;
use App\Services\Scheduling\Tasks\EmptyTrashTask;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 87: a deleted event, task, note or contact, from the portal or a DAV
 * client, keeps a copy in the owner's trash; Restore writes it back as a
 * new item, and the daily task or a deleted collection removes it.
 */
class ItemTrashTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const CALENDAR = '/dav/calendars/ada/default/';

    private const BOOK = '/dav/addressbooks/ada/default/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.features.push' => true, 'app.url' => 'https://dav.example.org']);
        Cache::flush();
        app(SettingsService::class)->save(['portal' => true, 'tasks' => true, 'notes' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->fakeDelivery();
        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_a_dav_delete_of_each_kind_keeps_a_copy_and_a_client_sees_the_delete(): void
    {
        $this->putDav(self::CALENDAR.'e.ics', $this->ada, $this->token, $this->event('e', 'Lunch'))->assertCreated();
        $this->putDav(self::CALENDAR.'t.ics', $this->ada, $this->token, $this->task('t', 'Shop'))->assertCreated();
        $this->putDav(self::CALENDAR.'n.ics', $this->ada, $this->token, $this->note('n', 'Ideas'))->assertCreated();
        $this->putDav(self::BOOK.'c.vcf', $this->ada, $this->token, $this->card('c', 'Cleo'))->assertCreated();
        $calendarToken = $this->syncToken(self::CALENDAR, $this->ada, $this->token);

        foreach ([self::CALENDAR.'e.ics', self::CALENDAR.'t.ics', self::CALENDAR.'n.ics', self::BOOK.'c.vcf'] as $path) {
            $this->dav('DELETE', $path, 'ada', $this->token)->assertNoContent();
            $this->dav('GET', $path, 'ada', $this->token)->assertNotFound();
        }

        $this->assertSame(['e.ics', 'n.ics', 't.ics'], $this->sorted($this->syncedSince(self::CALENDAR, $this->ada, $this->token, $calendarToken)));
        $this->assertSame('Lunch', $this->trashed(ItemIndex::EVENT)[0]['title']);
        $this->assertSame('Shop', $this->trashed(ItemIndex::TASK)[0]['title']);
        $this->assertSame('Ideas', $this->trashed(ItemIndex::NOTE)[0]['title']);
        $this->assertSame('Cleo', $this->trashed(ItemIndex::CONTACT)[0]['title']);
        $this->assertNotSame('', $this->trashed(ItemIndex::EVENT)[0]['collection']);
        $row = DB::table(ItemTrash::TABLE)->where('kind', ItemIndex::EVENT)->first();
        $this->assertSame((int) $this->ada->id, (int) $row->actor_id);
        $this->assertSame('e', $row->uid);
        $this->assertNotIndexed(true, $this->calendarId($this->ada), 'e.ics');
    }

    public function test_a_portal_delete_keeps_a_copy_and_restore_brings_it_back_with_push_and_the_index(): void
    {
        $calendar = $this->calendarId($this->ada);
        $subscription = $this->subscribe(self::CALENDAR, 'ada', $this->token);
        $created = $this->calendarStore()->create($this->ada, $calendar, 'lunch.ics', $this->event('lunch', 'Lunch'));
        $this->calendarStore()->delete($this->ada, $calendar, 'lunch.ics', $created->etag);
        $this->assertNotIndexed(true, $calendar, 'lunch.ics');
        $before = $this->syncToken(self::CALENDAR, $this->ada, $this->token);
        DB::table('push_outbox')->delete();
        Queue::fake();

        $restored = app(TrashedItems::class)->restore($this->ada, $this->trashed(ItemIndex::EVENT)[0]['id']);

        $this->assertSame('lunch.ics', $restored->uri);
        $this->assertSame('lunch', $restored->uid);
        $this->assertStringContainsString('SUMMARY:Lunch', $this->body($this->dav('GET', self::CALENDAR.'lunch.ics', 'ada', $this->token)->assertOk()));
        $this->assertSame(['lunch.ics'], $this->syncedSince(self::CALENDAR, $this->ada, $this->token, $before));
        $this->assertPushQueued($subscription->topic);
        $this->assertIndexed(true, $calendar, 'lunch.ics', ['title' => 'Lunch']);
        $this->assertSame([], $this->trashed(ItemIndex::EVENT));
    }

    public function test_contacts_from_the_portal_and_delete_many_keep_copies(): void
    {
        $book = $this->addressBookId($this->ada);
        $a = $this->contactStore()->create($this->ada, $book, 'a.vcf', $this->card('a', 'Ann'));
        $b = $this->contactStore()->create($this->ada, $book, 'b.vcf', $this->card('b', 'Ben'));

        $this->contactStore()->deleteMany($this->ada, $book, [['uri' => 'a.vcf', 'etag' => $a->etag], ['uri' => 'b.vcf', 'etag' => $b->etag]]);

        $this->assertSame(['Ann', 'Ben'], $this->sorted(array_column($this->trashed(ItemIndex::CONTACT), 'title')));
        $restored = app(TrashedItems::class)->restore($this->ada, $this->trashed(ItemIndex::CONTACT)[0]['id']);
        $this->assertStringContainsString('FN:', $this->body($this->dav('GET', self::BOOK.$restored->uri, 'ada', $this->token)->assertOk()));
        $this->assertCount(1, $this->trashed(ItemIndex::CONTACT));
    }

    public function test_a_taken_uri_restores_under_a_new_name_and_a_taken_uid_refuses_and_keeps_the_row(): void
    {
        $calendar = $this->calendarId($this->ada);
        $this->putDav(self::CALENDAR.'a.ics', $this->ada, $this->token, $this->event('a', 'First'))->assertCreated();
        $this->dav('DELETE', self::CALENDAR.'a.ics', 'ada', $this->token)->assertNoContent();
        $this->putDav(self::CALENDAR.'a.ics', $this->ada, $this->token, $this->event('other', 'Other'))->assertCreated();

        $restored = app(TrashedItems::class)->restore($this->ada, $this->trashed(ItemIndex::EVENT)[0]['id']);
        $this->assertNotSame('a.ics', $restored->uri);
        $this->assertSame('a', $restored->uid);

        $this->dav('DELETE', self::CALENDAR.$restored->uri, 'ada', $this->token)->assertNoContent();
        $this->putDav(self::CALENDAR.'again.ics', $this->ada, $this->token, $this->event('a', 'Again'))->assertCreated();
        $id = $this->trashed(ItemIndex::EVENT)[0]['id'];

        $this->assertRefused(AlreadyExists::class, fn () => app(TrashedItems::class)->restore($this->ada, $id));
        $this->assertCount(1, $this->trashed(ItemIndex::EVENT));
        $this->assertSame(2, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
    }

    public function test_a_sharee_delete_goes_to_the_owners_trash_and_a_read_only_share_refuses(): void
    {
        $bob = $this->user('bob');
        $cleo = $this->user('cleo');
        $this->shareCalendar($this->ada, $bob, SharingService::READ_WRITE);
        $this->shareCalendar($this->ada, $cleo, SharingService::READ);
        $calendar = $this->calendarId($this->ada);
        $one = $this->calendarStore()->create($this->ada, $calendar, 'one.ics', $this->event('one', 'One'));
        $two = $this->calendarStore()->create($this->ada, $calendar, 'two.ics', $this->event('two', 'Two'));

        $this->calendarStore()->delete($bob, $calendar, 'one.ics', $one->etag);
        $this->assertRefused(ReadOnlyCollection::class, fn () => $this->calendarStore()->delete($cleo, $calendar, 'two.ics', $two->etag));

        $this->assertSame(['One'], array_column($this->trashed(ItemIndex::EVENT), 'title'));
        $this->assertSame((int) $bob->id, (int) DB::table(ItemTrash::TABLE)->value('actor_id'));
        $this->assertSame([], app(TrashedItems::class)->list($bob, ItemIndex::EVENT));
        $this->assertRefused(NotFound::class, fn () => app(TrashedItems::class)->restore($bob, $this->trashed(ItemIndex::EVENT)[0]['id']));
        $this->assertRefused(NotFound::class, fn () => app(TrashedItems::class)->forget($bob, $this->trashed(ItemIndex::EVENT)[0]['id']));
    }

    public function test_a_server_side_delete_and_a_move_keep_no_copy(): void
    {
        $calendar = $this->calendarId($this->ada);
        $this->putDav(self::CALENDAR.'h.ics', $this->ada, $this->token, $this->event('h', 'Holiday'))->assertCreated();
        $this->putDav(self::CALENDAR.'m.ics', $this->ada, $this->token, $this->event('m', 'Moved'))->assertCreated();

        // A holiday or birthday refresh deletes through the backend directly.
        app(CalendarBackend::class)->deleteCalendarObject([$calendar, 0], 'h.ics');

        $this->dav('MKCALENDAR', '/dav/calendars/ada/work/', 'ada', $this->token)->assertCreated();
        $this->dav('MOVE', self::CALENDAR.'m.ics', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/calendars/ada/work/m.ics'])->assertCreated();

        $this->assertSame(0, DB::table(ItemTrash::TABLE)->count());
    }

    public function test_a_collection_delete_takes_its_rows_and_the_task_removes_old_ones(): void
    {
        $this->putDav(self::CALENDAR.'old.ics', $this->ada, $this->token, $this->event('old', 'Old'))->assertCreated();
        $this->putDav(self::CALENDAR.'new.ics', $this->ada, $this->token, $this->event('new', 'New'))->assertCreated();
        $this->putDav(self::BOOK.'c.vcf', $this->ada, $this->token, $this->card('c', 'Cleo'))->assertCreated();
        $this->dav('DELETE', self::CALENDAR.'old.ics', 'ada', $this->token)->assertNoContent();
        $this->dav('DELETE', self::CALENDAR.'new.ics', 'ada', $this->token)->assertNoContent();
        $this->dav('DELETE', self::BOOK.'c.vcf', 'ada', $this->token)->assertNoContent();
        DB::table(ItemTrash::TABLE)->where('uri', 'old.ics')->update(['deleted_at' => now()->subDays(31)]);

        (new EmptyTrashTask)->run();

        $this->assertSame(['New'], array_column($this->trashed(ItemIndex::EVENT), 'title'));

        $this->dav('DELETE', self::BOOK, 'ada', $this->token)->assertNoContent();
        $this->assertSame([], $this->trashed(ItemIndex::CONTACT));
        $this->assertSame(1, DB::table(ItemTrash::TABLE)->count());
        $this->assertContains(ItemTrash::TABLE, FactoryReset::RESET_TABLES);
    }

    public function test_the_trash_pages_list_restore_and_delete_for_good(): void
    {
        $this->putDav(self::CALENDAR.'a.ics', $this->ada, $this->token, $this->event('a', 'Lunch'))->assertCreated();
        $this->putDav(self::CALENDAR.'b.ics', $this->ada, $this->token, $this->event('b', 'Dinner'))->assertCreated();
        $this->dav('DELETE', self::CALENDAR.'a.ics', 'ada', $this->token)->assertNoContent();
        $this->dav('DELETE', self::CALENDAR.'b.ics', 'ada', $this->token)->assertNoContent();
        $ids = array_column($this->trashed(ItemIndex::EVENT), 'id', 'title');

        Livewire::test(CalendarTrash::class)
            ->assertOk()
            ->assertSee('Lunch')
            ->assertSee('Dinner')
            ->assertSee('Deleted items are removed for good after 30 days.')
            ->callAction(TestAction::make('restore')->table($ids['Lunch']))
            ->assertNotified('Restored')
            ->callAction(TestAction::make('deleteForever')->table($ids['Dinner']))
            ->assertNotified('Deleted for good')
            ->assertSee('The trash is empty');

        $this->dav('GET', self::CALENDAR.'a.ics', 'ada', $this->token)->assertOk();
        $this->dav('GET', self::CALENDAR.'b.ics', 'ada', $this->token)->assertNotFound();

        foreach (['/calendar/trash', '/tasks/trash', '/notes/trash', '/contacts/trash'] as $url) {
            $this->get($url)->assertOk()->assertSee('The trash is empty');
        }

        Livewire::test(Tasks::class)->assertSee(TasksTrash::getUrl(), false);
        Livewire::test(Notes::class)->assertSee(NotesTrash::getUrl(), false);
        Livewire::test(Contacts::class)->assertSee(ContactsTrash::getUrl(), false);
        $this->get('/calendar')->assertOk()->assertSee(CalendarTrash::getUrl(), false);
    }

    public function test_a_task_restore_is_refused_while_tasks_are_off(): void
    {
        $this->putDav(self::CALENDAR.'t.ics', $this->ada, $this->token, $this->task('t', 'Shop'))->assertCreated();
        $this->dav('DELETE', self::CALENDAR.'t.ics', 'ada', $this->token)->assertNoContent();
        app(SettingsService::class)->save(['tasks' => false]);

        $this->assertRefused(InvalidItem::class, fn () => app(TrashedItems::class)->restore($this->ada, $this->trashed(ItemIndex::TASK)[0]['id']));
        $this->assertCount(1, $this->trashed(ItemIndex::TASK));
    }

    public function test_a_trashed_row_belongs_to_exactly_one_collection_on_both_databases(): void
    {
        $calendar = $this->calendarId($this->ada);
        $book = $this->addressBookId($this->ada);
        $row = ['user_id' => $this->ada->id, 'kind' => 'event', 'uri' => 'x.ics', 'body' => 'x', 'deleted_at' => now()];

        foreach ([['calendar_id' => null, 'addressbook_id' => null], ['calendar_id' => $calendar, 'addressbook_id' => $book]] as $ids) {
            try {
                DB::transaction(fn () => DB::table('deleted_objects')->insert([...$row, ...$ids]));
                $this->fail('A row with '.json_encode($ids).' was stored.');
            } catch (QueryException) {
                $this->assertSame(0, DB::table('deleted_objects')->count());
            }
        }

        DB::table('deleted_objects')->insert([...$row, 'calendar_id' => $calendar, 'addressbook_id' => null]);

        try {
            DB::transaction(fn () => DB::table('deleted_objects')->update(['addressbook_id' => $book]));
            $this->fail('A row was changed to two collections.');
        } catch (QueryException) {
            $this->assertNull(DB::table('deleted_objects')->value('addressbook_id'));
        }
    }

    /**
     * @return list<array{id: int, title: string, collection: string, deleted_at: string}>
     */
    private function trashed(string $kind): array
    {
        return app(TrashedItems::class)->list($this->ada, $kind);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private function note(string $uid, string $summary): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//NexusDAV//test//EN\r\nBEGIN:VJOURNAL\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n";
    }

    private function calendarStore(): CalendarItemStore
    {
        return app(CalendarItemStore::class);
    }

    private function contactStore(): ContactStore
    {
        return app(ContactStore::class);
    }
}
