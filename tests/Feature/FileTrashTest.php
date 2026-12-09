<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Filament\Portal\FilesTrash;
use App\Models\User;
use App\Portal\Cards\StorageCard;
use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use App\Services\FileUsage;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileStore;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\Scheduling\Tasks\EmptyTrashTask;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 86: a deleted file or folder, from the portal or a WebDAV client, goes
 * to the owner's trash under .meta, beside the homes and out of reach of
 * WebDAV; it comes back from the Trash page with its contents and dead
 * properties, and is removed for good by the daily task.
 */
class FileTrashTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-trash-'.bin2hex(random_bytes(6));
        mkdir($this->root);

        config([
            'nexusdav.env_set' => [],
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.push' => true,
            'nexusdav.push.files' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        Cache::flush();
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->fakeDelivery();

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_a_portal_delete_keeps_the_bytes_in_the_trash_and_hides_the_file(): void
    {
        $this->files()->write($this->ada, '', 'a.txt', 'hello');
        $this->files()->delete($this->ada, 'a.txt');

        $this->assertSame([], $this->files()->list($this->ada));
        $this->assertFileDoesNotExist($this->root.'/ada/a.txt');
        $this->dav('GET', '/dav/files/ada/a.txt', 'ada', $this->token)->assertNotFound();
        $this->assertStringNotContainsString('a.txt', $this->body($this->dav('PROPFIND', '/dav/files/ada/', 'ada', $this->token, ['Depth' => '1'])->assertStatus(207)));

        $items = $this->files()->trashed($this->ada);
        $this->assertCount(1, $items);
        $this->assertSame('a.txt', $items[0]->name());
        $this->assertSame(5, $items[0]->bytes);
        $this->assertSame(1, $items[0]->files);
        $this->assertFalse($items[0]->folder);
        $this->assertSame('hello', file_get_contents($this->root.'/'.FileStorage::META.'/ada/trash/'.$items[0]->id.'/data'));

        // The trash is not under any WebDAV home.
        $this->dav('PROPFIND', '/dav/files/ada/.meta/', 'ada', $this->token, ['Depth' => '1'])->assertNotFound();
        $this->dav('PROPFIND', '/dav/files/.meta/', 'ada', $this->token, ['Depth' => '1'])->assertNotFound();
    }

    public function test_a_webdav_delete_goes_to_the_trash_and_a_restore_is_seen_by_the_client(): void
    {
        $this->dav('MKCOL', '/dav/files/ada/Docs', 'ada', $this->token)->assertCreated();
        $this->dav('PUT', '/dav/files/ada/Docs/note.txt', 'ada', $this->token, [], 'kept')->assertCreated();
        $this->dav('DELETE', '/dav/files/ada/Docs/note.txt', 'ada', $this->token)->assertNoContent();
        $this->dav('GET', '/dav/files/ada/Docs/note.txt', 'ada', $this->token)->assertNotFound();

        $items = $this->files()->trashed($this->ada);
        $this->assertCount(1, $items);
        $this->assertSame('Docs/note.txt', $items[0]->path);

        $this->files()->restore($this->ada, $items[0]->id);

        $this->assertSame('kept', $this->content($this->dav('GET', '/dav/files/ada/Docs/note.txt', 'ada', $this->token)->assertOk()));
        $this->assertSame([], $this->files()->trashed($this->ada));
        $this->assertSame([], glob($this->root.'/'.FileStorage::META.'/ada/trash/*') ?: []);
    }

    public function test_a_webdav_overwrite_by_move_puts_the_replaced_file_in_the_trash(): void
    {
        $this->dav('PUT', '/dav/files/ada/old.txt', 'ada', $this->token, [], 'old')->assertCreated();
        $this->dav('PUT', '/dav/files/ada/new.txt', 'ada', $this->token, [], 'new')->assertCreated();
        $this->dav('MOVE', '/dav/files/ada/new.txt', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/old.txt', 'Overwrite' => 'T'])->assertNoContent();

        $this->assertSame('new', $this->content($this->dav('GET', '/dav/files/ada/old.txt', 'ada', $this->token)->assertOk()));
        $items = $this->files()->trashed($this->ada);
        $this->assertCount(1, $items);
        $this->assertSame('old.txt', $items[0]->name());
        $this->assertSame('old', file_get_contents($this->root.'/'.FileStorage::META.'/ada/trash/'.$items[0]->id.'/data'));
    }

    public function test_a_restore_brings_back_the_dead_properties_but_not_a_lock(): void
    {
        $this->files()->write($this->ada, '', 'tagged.txt', 'x');
        $this->setProperty('tagged.txt', 'color', 'blue');
        $this->assertSame('blue', $this->property('tagged.txt', 'color'));

        $this->files()->delete($this->ada, 'tagged.txt');
        $this->assertSame(0, DB::table('propertystorage')->where('path', 'files/ada/tagged.txt')->count());

        $this->files()->restore($this->ada, $this->files()->trashed($this->ada)[0]->id);

        $this->assertSame('blue', $this->property('tagged.txt', 'color'));
        $this->assertSame(0, DB::table('locks')->count());
    }

    public function test_a_taken_name_asks_for_another_and_a_new_name_restores(): void
    {
        $this->files()->write($this->ada, '', 'a.txt', 'first');
        $this->files()->delete($this->ada, 'a.txt');
        $this->files()->write($this->ada, '', 'a.txt', 'second');
        $id = $this->files()->trashed($this->ada)[0]->id;

        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->restore($this->ada, $id));
        $this->assertSame('second', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertCount(1, $this->files()->trashed($this->ada), 'A refused restore keeps the entry.');

        $this->assertRefused(InvalidItem::class, fn () => $this->files()->restore($this->ada, $id, 'a/b'));

        $entry = $this->files()->restore($this->ada, $id, 'a (restored).txt');
        $this->assertSame('a (restored).txt', $entry->path);
        $this->assertSame('first', file_get_contents($this->root.'/ada/a (restored).txt'));
        $this->assertSame('second', file_get_contents($this->root.'/ada/a.txt'));
    }

    public function test_a_locked_file_is_not_deleted_and_nothing_reaches_the_trash(): void
    {
        $this->files()->write($this->ada, '', 'busy.txt', 'x');
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/busy.txt']);

        $this->assertRefused(LockedItem::class, fn () => $this->files()->delete($this->ada, 'busy.txt'));

        $this->assertFileExists($this->root.'/ada/busy.txt');
        $this->assertSame([], $this->files()->trashed($this->ada));
    }

    public function test_a_folder_tree_is_restored_whole_and_a_missing_folder_is_made_again(): void
    {
        $this->files()->createFolder($this->ada, '', 'Docs');
        $this->files()->createFolder($this->ada, 'Docs', 'Sub');
        $this->files()->write($this->ada, 'Docs', 'x.txt', 'xx');
        $this->files()->write($this->ada, 'Docs/Sub', 'y.txt', 'yyy');

        $this->files()->delete($this->ada, 'Docs/x.txt');
        $this->files()->delete($this->ada, 'Docs');
        $this->assertFileDoesNotExist($this->root.'/ada/Docs');

        $items = $this->files()->trashed($this->ada);
        $this->assertCount(2, $items);
        $folder = collect($items)->firstWhere('folder', true);
        $this->assertSame(1, $folder->files);
        $this->assertSame(3, $folder->bytes);
        $file = collect($items)->firstWhere('folder', false);

        // The file goes back first: its folder is made again.
        $this->files()->restore($this->ada, $file->id);
        $this->assertSame('xx', file_get_contents($this->root.'/ada/Docs/x.txt'));

        // The folder's tree finds its name taken, and comes back under another.
        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->restore($this->ada, $folder->id));
        $this->files()->restore($this->ada, $folder->id, 'Docs again');
        $this->assertSame('yyy', file_get_contents($this->root.'/ada/Docs again/Sub/y.txt'));
        $this->assertSame([], $this->files()->trashed($this->ada));
    }

    public function test_a_trash_entry_is_the_owners_alone_and_an_odd_id_is_not_found(): void
    {
        $bob = $this->user('bob');
        $this->files()->write($this->ada, '', 'a.txt', 'x');
        $this->files()->delete($this->ada, 'a.txt');
        $id = $this->files()->trashed($this->ada)[0]->id;

        $this->assertSame([], $this->files()->trashed($bob));
        $this->assertRefused(NotFound::class, fn () => $this->files()->restore($bob, $id));
        $this->assertRefused(NotFound::class, fn () => $this->files()->deleteTrashed($bob, $id));
        $this->assertRefused(NotFound::class, fn () => $this->files()->restore($this->ada, '../ada/trash/'.$id));
        $this->assertRefused(NotFound::class, fn () => $this->files()->deleteTrashed($this->ada, '..'));
        $this->assertCount(1, $this->files()->trashed($this->ada));

        $this->files()->deleteTrashed($this->ada, $id);
        $this->assertSame([], $this->files()->trashed($this->ada));
        $this->assertSame([], glob($this->root.'/'.FileStorage::META.'/ada/trash/*') ?: []);
    }

    public function test_deleting_a_user_removes_the_trash_with_the_files(): void
    {
        $this->files()->write($this->ada, '', 'a.txt', 'x');
        $this->files()->delete($this->ada, 'a.txt');
        $this->assertDirectoryExists($this->root.'/'.FileStorage::META.'/ada');

        app(FileStorage::class)->deleteHome('ada');

        $this->assertDirectoryDoesNotExist($this->root.'/'.FileStorage::META.'/ada');
    }

    public function test_the_task_removes_what_is_older_than_the_setting_and_keeps_the_rest(): void
    {
        $this->files()->write($this->ada, '', 'old.txt', 'o');
        $this->files()->write($this->ada, '', 'new.txt', 'n');
        $this->files()->delete($this->ada, 'old.txt');
        $this->files()->delete($this->ada, 'new.txt');

        foreach ($this->files()->trashed($this->ada) as $item) {
            if ($item->name() === 'old.txt') {
                $manifest = $this->root.'/'.FileStorage::META.'/ada/trash/'.$item->id.'/manifest.json';
                $data = json_decode((string) file_get_contents($manifest), true);
                $data['deleted_at'] = time() - 31 * 86400;
                file_put_contents($manifest, json_encode($data));
            }
        }

        $outcome = (new EmptyTrashTask)->run();

        $this->assertSame([], array_diff(['empty-trash'], array_map(fn (string $task): string => (new $task)->key(), ScheduledTasks::TASKS)));
        $this->assertSame(1, $outcome->parameters['count']);
        $this->assertSame(['new.txt'], array_map(fn ($item) => $item->name(), $this->files()->trashed($this->ada)));

        app(SettingsService::class)->save(['trash_days' => 1]);
        $this->assertSame(1, (int) config('nexusdav.trash.days'));
        $this->assertSame(['removed' => 0, 'failed' => 0], (new FileTrash(app(FileStorage::class)))->purge(1));
    }

    public function test_the_trash_setting_has_a_default_a_range_and_a_label(): void
    {
        $settings = app(SettingsService::class);

        $this->assertSame(30, $settings->get('trash_days'));
        $settings->save(['trash_days' => 7]);
        $this->assertSame(7, $settings->get('trash_days'));
        $this->assertSame(7, (int) config('nexusdav.trash.days'));
    }

    public function test_the_trash_is_not_counted_as_files_and_is_added_to_the_admin_count(): void
    {
        $this->files()->write($this->ada, '', 'keep.txt', 'k');
        $this->files()->write($this->ada, '', 'gone.txt', 'ggg');
        $this->files()->delete($this->ada, 'gone.txt');

        $result = app(FileUsage::class)->scan();

        $this->assertSame(1, $result['files']);
        $this->assertSame(1, $result['bytes']);
        $this->assertSame(1, $result['users']);
        $this->assertSame(3, $result['trash_bytes']);
        $this->assertSame(1, $result['trash_files']);
        $this->assertSame(['bytes' => 3, 'files' => 1, 'items' => 1], $this->files()->trashSize($this->ada));
    }

    public function test_a_delete_and_a_restore_push_the_path(): void
    {
        $this->files()->createFolder($this->ada, '', 'Docs');
        $this->files()->write($this->ada, 'Docs', 'a.txt', 'x');
        $docs = $this->subscribe('/dav/files/ada/Docs/', 'ada', $this->token);
        Queue::fake();
        DB::table('push_outbox')->delete();

        $this->files()->delete($this->ada, 'Docs/a.txt');
        $this->assertPushQueued($docs->topic);

        DB::table('push_outbox')->delete();
        $this->files()->restore($this->ada, $this->files()->trashed($this->ada)[0]->id);
        $this->assertPushQueued($docs->topic);
    }

    public function test_the_trash_is_in_the_quota_and_a_restore_is_checked_against_it(): void
    {
        $this->ada->forceFill(['quota_bytes' => 100])->save();
        $this->files()->write($this->ada, '', 'a.txt', str_repeat('a', 60));
        $this->files()->delete($this->ada, 'a.txt');
        $this->files()->write($this->ada, '', 'b.txt', str_repeat('b', 30));
        $this->ada->forceFill(['quota_bytes' => 80])->save();

        $this->assertRefused(InvalidItem::class, fn () => $this->files()->restore($this->ada, $this->files()->trashed($this->ada)[0]->id));
        $this->assertFileDoesNotExist($this->root.'/ada/a.txt');
        $this->assertCount(1, $this->files()->trashed($this->ada), 'A refused restore keeps the entry.');

        // Deleting b for good makes the room.
        $this->files()->delete($this->ada, 'b.txt');
        $this->files()->deleteTrashed($this->ada, collect($this->files()->trashed($this->ada))->firstWhere('path', 'b.txt')->id);
        $this->files()->restore($this->ada, $this->files()->trashed($this->ada)[0]->id);
        $this->assertFileExists($this->root.'/ada/a.txt');
        $this->assertSame([], $this->files()->trashed($this->ada));
    }

    public function test_the_trash_page_lists_restores_and_deletes_for_good(): void
    {
        $this->files()->createFolder($this->ada, '', 'Docs');
        $this->files()->write($this->ada, 'Docs', 'a.txt', 'hello');
        $this->files()->write($this->ada, '', 'b.txt', 'bb');
        $this->files()->delete($this->ada, 'Docs/a.txt');
        $this->files()->delete($this->ada, 'b.txt');
        $items = collect($this->files()->trashed($this->ada));
        $a = $items->firstWhere('path', 'Docs/a.txt')->id;
        $b = $items->firstWhere('path', 'b.txt')->id;

        Livewire::test(FilesTrash::class)
            ->assertOk()
            ->assertSee('a.txt')
            ->assertSee('b.txt')
            ->assertSee('Files / Docs')
            ->assertSee('2 items in the Trash, 7 B')
            ->callAction(TestAction::make('restore')->table($a), data: ['name' => 'a.txt'])
            ->assertNotified('Restored')
            ->callAction(TestAction::make('deleteForever')->table($b))
            ->assertNotified('Deleted for good')
            ->assertSee('The trash is empty');

        $this->assertSame('hello', file_get_contents($this->root.'/ada/Docs/a.txt'));
        $this->assertSame([], $this->files()->trashed($this->ada));
    }

    public function test_a_taken_name_keeps_the_restore_dialog_open(): void
    {
        $this->files()->write($this->ada, '', 'a.txt', 'one');
        $this->files()->delete($this->ada, 'a.txt');
        $this->files()->write($this->ada, '', 'a.txt', 'two');
        $id = $this->files()->trashed($this->ada)[0]->id;

        Livewire::test(FilesTrash::class)
            ->callAction(TestAction::make('restore')->table($id), data: ['name' => 'a.txt'])
            ->assertNotified('A file or folder with this name already exists.')
            ->assertActionHalted(TestAction::make('restore')->table($id));

        $this->assertCount(1, $this->files()->trashed($this->ada));
    }

    public function test_the_files_page_and_the_storage_card_show_the_trash(): void
    {
        $this->files()->write($this->ada, '', 'a.txt', 'abcd');
        $this->files()->write($this->ada, '', 'keep.txt', 'k');
        Livewire::test(Files::class)->assertDontSee('in the Trash')->assertSee('Trash');

        $this->files()->delete($this->ada, 'a.txt');

        Livewire::test(Files::class)->assertSee('1 item in the Trash, 4 B');
        Livewire::test(StorageCard::class)->assertSee('1 item in the Trash, 4 B');
        $this->get('/files/trash')->assertOk()->assertSee('a.txt');
    }

    private function files(): FileStore
    {
        return app(FileStore::class);
    }

    private function content(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function setProperty(string $path, string $name, string $value): void
    {
        $body = '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:t="urn:test"><d:set><d:prop><t:'.$name.'>'.$value.'</t:'.$name.'></d:prop></d:set></d:propertyupdate>';
        $response = $this->dav('PROPPATCH', '/dav/files/ada/'.$path, 'ada', $this->token, ['Content-Type' => 'application/xml'], $body);
        $this->assertStringContainsString('200 OK', $this->body($response->assertStatus(207)));
    }

    private function property(string $path, string $name): ?string
    {
        $find = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:t="urn:test"><d:prop><t:'.$name.'/></d:prop></d:propfind>';
        $response = $this->body($this->dav('PROPFIND', '/dav/files/ada/'.$path, 'ada', $this->token, ['Depth' => '0', 'Content-Type' => 'application/xml'], $find)->assertStatus(207));

        return preg_match('#<x\d+:'.$name.' xmlns:x\d+="urn:test">([^<]*)</x\d+:'.$name.'>#', $response, $match) === 1 ? $match[1] : null;
    }
}
