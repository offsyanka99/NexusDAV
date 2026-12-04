<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 102: several files and folders checked on the Files page, moved,
 * copied or deleted together.
 */
class PortalFilesSelectionTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-portal-selection-'.bin2hex(random_bytes(6));
        mkdir($this->root);

        config([
            'nexusdav.env_set' => [],
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.push' => true,
            'nexusdav.push.files' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->fakeDelivery();

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
        app(FileStorage::class)->ensureHome('ada');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_checked_files_and_a_folder_are_copied_moved_and_deleted_and_a_client_sees_each(): void
    {
        $this->putFile('a.txt', 'a');
        $this->putFile('b.txt', 'b');
        $this->putFile('Photos/p.jpg', 'jpeg');
        $this->putFile('Photos/Trip/q.jpg', 'jpeg');
        $this->putFile('Copies/keep.txt', 'k');
        mkdir($this->root.'/ada/Moved');
        $topic = $this->subscribe('/dav/files/ada/', 'ada', $this->token)->topic;
        Queue::fake();

        Livewire::test(Files::class)
            ->assertSeeHtml('wire:model.live="checked"')
            ->assertSeeHtml('wire:click="toggleAllChecked"')
            ->set('checked', ['a.txt', 'Photos', 'b.txt', 'a.txt'])
            ->assertSet('checked', ['a.txt', 'Photos', 'b.txt'])
            ->assertSee(['3 items selected', '2 files, 1 folder']);

        // The open folder and a checked folder are not destinations.
        foreach (['/', 'Photos', 'Photos/Trip'] as $refused) {
            Livewire::test(Files::class)
                ->set('checked', ['a.txt', 'Photos', 'b.txt'])
                ->callAction('copyChecked', data: ['folder' => $refused])
                ->assertHasActionErrors(['folder']);
        }

        Livewire::test(Files::class)
            ->set('checked', ['a.txt', 'Photos', 'b.txt'])
            ->callAction('copyChecked', data: ['folder' => 'Copies'])
            ->assertHasNoActionErrors()
            ->assertNotified('3 items copied')
            ->assertSet('checked', [])
            ->assertSet('selected', null);
        $this->dav('GET', '/dav/files/ada/Copies/a.txt', 'ada', $this->token)->assertOk();
        $this->dav('GET', '/dav/files/ada/Copies/Photos/Trip/q.jpg', 'ada', $this->token)->assertOk();
        $this->dav('GET', '/dav/files/ada/a.txt', 'ada', $this->token)->assertOk();

        DB::table('push_outbox')->delete();
        Livewire::test(Files::class)
            ->set('checked', ['a.txt', 'Photos', 'b.txt'])
            ->callAction('moveChecked', data: ['folder' => 'Moved'])
            ->assertNotified('3 items moved')
            ->assertSet('checked', []);
        $this->dav('GET', '/dav/files/ada/Moved/Photos/p.jpg', 'ada', $this->token)->assertOk();
        $this->dav('GET', '/dav/files/ada/b.txt', 'ada', $this->token)->assertNotFound();
        $this->assertPushQueued($topic);

        DB::table('push_outbox')->delete();
        Livewire::test(Files::class, ['folder' => 'Moved'])
            ->set('checked', ['Moved/a.txt', 'Moved/Photos'])
            ->mountAction('deleteChecked')
            ->assertMountedActionModalSee(['Delete 2 items?', 'These are deleted on every device: 1 file, 1 folder. Inside the folders: 2 files, 1 folder.'])
            ->callMountedAction()
            ->assertNotified('2 items deleted')
            ->assertSet('checked', []);
        $this->dav('PROPFIND', '/dav/files/ada/Moved/Photos/', 'ada', $this->token, ['Depth' => '0'])->assertNotFound();
        $this->dav('GET', '/dav/files/ada/Moved/a.txt', 'ada', $this->token)->assertNotFound();
        $this->dav('GET', '/dav/files/ada/Moved/b.txt', 'ada', $this->token)->assertOk();
        $this->assertPushQueued($topic);
    }

    public function test_one_checked_entry_shows_its_details_and_the_header_checks_the_whole_folder(): void
    {
        $this->putFile('a.txt', 'a');
        $this->putFile('b.txt', 'b');
        $this->putFile('Photos/p.jpg', 'jpeg');

        Livewire::test(Files::class)
            ->set('checked', ['b.txt'])
            ->assertSet('selected', 'b.txt')
            ->assertSee(['text/plain', 'Rename'])
            ->set('checked', [])
            ->assertSet('selected', null)
            ->call('toggleAllChecked')
            ->assertSet('checked', ['Photos', 'a.txt', 'b.txt'])
            ->assertSee('3 items selected')
            ->assertDontSee('Rename')
            ->call('toggleAllChecked')
            ->assertSet('checked', [])
            ->set('checked', ['a.txt', 'b.txt'])
            ->call('selectEntry', 'Photos')
            ->assertSet('checked', [])
            ->assertSet('selected', 'Photos');

        // A search shows no checkboxes and ignores what was checked.
        Livewire::test(Files::class)
            ->set('checked', ['a.txt', 'b.txt'])
            ->set('tableSearch', 'txt')
            ->assertDontSeeHtml('wire:model.live="checked"')
            ->assertDontSee('2 items selected');
    }

    public function test_a_folder_and_an_entry_inside_it_are_one_action_on_the_folder(): void
    {
        $this->putFile('Photos/p.jpg', 'jpeg');
        mkdir($this->root.'/ada/Archive');

        Livewire::test(Files::class)
            ->set('checked', ['Photos/p.jpg', 'Photos'])
            ->callAction('moveChecked', data: ['folder' => 'Archive'])
            ->assertNotified('1 item moved');

        $this->assertFileExists($this->root.'/ada/Archive/Photos/p.jpg');
        $this->assertDirectoryDoesNotExist($this->root.'/ada/Photos');
    }

    public function test_a_drag_of_a_checked_row_moves_the_selection_and_refused_entries_stay_checked(): void
    {
        $this->putFile('Photos/Inner/taken.txt', 'old');
        $this->putFile('a.txt', 'a');
        $this->putFile('taken.txt', 'new');
        $this->putFile('alone.txt', 'alone');

        Livewire::test(Files::class)
            ->set('checked', ['Photos', 'a.txt', 'taken.txt'])
            ->call('dropEntry', 'a.txt', 'Photos/Inner')
            ->assertNotified(Notification::make()
                ->title('1 item moved')
                ->body('Photos: A folder cannot be moved into itself.<br>taken.txt: A file or folder with this name already exists.')
                ->status('warning'))
            ->assertSet('checked', ['Photos', 'taken.txt'])
            ->assertSet('selected', null)
            ->assertSee('2 items selected');

        $this->assertFileExists($this->root.'/ada/Photos/Inner/a.txt');
        $this->assertSame('new', file_get_contents($this->root.'/ada/taken.txt'));
        $this->assertSame('old', file_get_contents($this->root.'/ada/Photos/Inner/taken.txt'));

        // A row outside the selection moves alone; the folder it is in is skipped.
        Livewire::test(Files::class)
            ->set('checked', ['Photos', 'taken.txt'])
            ->call('dropEntry', 'alone.txt', 'Photos')
            ->assertNotified('Moved');
        $this->assertFileExists($this->root.'/ada/Photos/alone.txt');

        Livewire::test(Files::class)
            ->set('checked', ['Photos', 'taken.txt'])
            ->call('dropEntry', 'taken.txt', '')
            ->assertNotNotified()
            ->assertSet('checked', ['Photos', 'taken.txt']);
        $this->assertSame('new', file_get_contents($this->root.'/ada/taken.txt'));
    }

    public function test_a_locked_file_is_copied_but_not_moved_or_deleted_and_a_locked_destination_refuses(): void
    {
        $this->putFile('a.txt', 'v1');
        $this->putFile('b.txt', 'b');
        $this->putFile('c.txt', 'c');
        mkdir($this->root.'/ada/Copies');
        mkdir($this->root.'/ada/Moved');
        mkdir($this->root.'/ada/Holding');
        $this->lock('files/ada/a.txt', 0);

        Livewire::test(Files::class)
            ->set('checked', ['a.txt', 'b.txt'])
            ->callAction('copyChecked', data: ['folder' => 'Copies'])
            ->assertNotified('2 items copied');
        $this->assertFileExists($this->root.'/ada/Copies/a.txt');

        Livewire::test(Files::class)
            ->set('checked', ['a.txt', 'b.txt'])
            ->callAction('moveChecked', data: ['folder' => 'Moved'])
            ->assertNotified('1 item moved')
            ->assertSet('checked', ['a.txt'])
            ->assertSet('selected', 'a.txt');
        $this->assertFileExists($this->root.'/ada/a.txt');
        $this->assertFileExists($this->root.'/ada/Moved/b.txt');

        Livewire::test(Files::class)
            ->set('checked', ['a.txt', 'c.txt'])
            ->callAction('deleteChecked')
            ->assertNotified('1 item deleted')
            ->assertSet('checked', ['a.txt']);
        $this->assertFileExists($this->root.'/ada/a.txt');
        $this->assertFileDoesNotExist($this->root.'/ada/c.txt');

        $this->lock('files/ada/Holding', 1);
        $this->putFile('d.txt', 'd');
        $this->putFile('e.txt', 'e');
        Livewire::test(Files::class)
            ->set('checked', ['d.txt', 'e.txt'])
            ->callAction('moveChecked', data: ['folder' => 'Holding'])
            ->assertNotified('0 items moved')
            ->assertSet('checked', ['d.txt', 'e.txt']);
        $this->assertFileExists($this->root.'/ada/d.txt');
        $this->assertFileExists($this->root.'/ada/e.txt');
    }

    public function test_a_folder_copy_pushes_the_destination_once(): void
    {
        $this->putFile('Photos/a.jpg', 'a');
        $this->putFile('Photos/b.jpg', 'b');
        $this->putFile('Photos/Trip/c.jpg', 'c');
        $this->putFile('note.txt', 'n');
        mkdir($this->root.'/ada/Copies');
        $topic = $this->subscribe('/dav/files/ada/Copies/', 'ada', $this->token)->topic;
        Queue::fake();
        DB::table('push_outbox')->delete();

        Livewire::test(Files::class)
            ->set('checked', ['Photos', 'note.txt'])
            ->callAction('copyChecked', data: ['folder' => 'Copies'])
            ->assertNotified('2 items copied');

        $this->assertSame(1, DB::table('push_outbox')->where('topic', $topic)->count(), 'The changes of one request are one push, none per file inside the folder.');
        $this->assertFileExists($this->root.'/ada/Copies/Photos/Trip/c.jpg');
    }

    private function putFile(string $path, string $content): void
    {
        $absolute = $this->root.'/ada/'.$path;
        @mkdir(dirname($absolute), 0775, true);
        file_put_contents($absolute, $content);
    }

    private function lock(string $uri, int $depth): void
    {
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => $depth, 'uri' => $uri]);
    }
}
