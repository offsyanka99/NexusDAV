<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Portal\Cards\StorageCard;
use App\Services\Dav\FileStorage;
use App\Services\FileUsage;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 60: the Files app in the portal.
 */
class PortalFilesTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-portal-files-'.bin2hex(random_bytes(6));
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

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_new_opens_upload_file_upload_folder_and_new_folder(): void
    {
        $html = Livewire::test(Files::class)->html();

        $trigger = strpos($html, 'fi-ac-btn-group');
        $uploadFile = strpos($html, "\$dispatch('nexusdav-choose-files'); close()");
        $uploadFolder = strpos($html, "\$dispatch('nexusdav-choose-folder'); close()");
        $newFolder = strpos($html, "mountAction('newFolder')");

        $this->assertNotFalse($trigger);
        $this->assertGreaterThan($trigger, $uploadFile);
        $this->assertGreaterThan($uploadFile, $uploadFolder);
        $this->assertGreaterThan($uploadFolder, $newFolder);
        $this->assertStringContainsString('New', substr($html, $trigger, $uploadFile - $trigger));
        $this->assertStringContainsString('nexusdav-files-new', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*(?:w-full[^"]*fi-dropdown|fi-dropdown[^"]*w-full)/', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*(?:w-full[^"]*fi-ac-btn-group|fi-ac-btn-group[^"]*w-full)/', $html);
        $this->assertStringContainsString('Upload file', $html);
        $this->assertStringContainsString('Upload folder', $html);
        $this->assertStringContainsString('New folder', $html);
        $this->assertStringContainsString('webkitdirectory', $html);
        $this->assertStringNotContainsString('x-on:click="$dispatch(\'nexusdav-choose-files\')"', $html);
    }

    public function test_new_folder_rename_and_delete_reach_a_webdav_client_and_push(): void
    {
        $topic = $this->subscribe('/dav/files/ada/', 'ada', $this->token)->topic;
        Queue::fake();

        Livewire::test(Files::class)
            ->callAction('newFolder', data: ['name' => 'Photos'])
            ->assertHasNoActionErrors()
            ->assertNotified('Folder created')
            ->assertSet('selected', 'Photos');

        $this->dav('PROPFIND', '/dav/files/ada/Photos/', 'ada', $this->token, ['Depth' => '0'])->assertStatus(207);
        $this->assertPushQueued($topic);
        $this->putFile('Photos/a.jpg', 'jpeg');
        $this->putFile('Photos/Trip/b.jpg', 'jpeg', true);

        DB::table('push_outbox')->delete();
        Livewire::test(Files::class)
            ->call('selectEntry', 'Photos')
            ->callAction('rename', data: ['name' => 'Pictures'])
            ->assertNotified('Renamed')
            ->assertSet('selected', 'Pictures');

        $this->dav('GET', '/dav/files/ada/Pictures/a.jpg', 'ada', $this->token)->assertOk();
        $this->dav('PROPFIND', '/dav/files/ada/Photos/', 'ada', $this->token, ['Depth' => '0'])->assertNotFound();
        $this->assertPushQueued($topic);

        DB::table('push_outbox')->delete();
        Livewire::test(Files::class)
            ->call('selectEntry', 'Pictures')
            ->mountAction('delete')
            ->assertMountedActionModalSee('The folder and everything in it is deleted on every device: 2 files, 1 folder.')
            ->callMountedAction()
            ->assertNotified('Deleted')
            ->assertSet('selected', null);

        $this->dav('PROPFIND', '/dav/files/ada/Pictures/', 'ada', $this->token, ['Depth' => '0'])->assertNotFound();
        $this->assertPushQueued($topic);
    }

    public function test_a_refused_folder_name(): void
    {
        Livewire::test(Files::class)
            ->callAction('newFolder', data: ['name' => 'a/b'])
            ->assertNotified('This could not be saved.');
        $this->assertDirectoryDoesNotExist($this->root.'/ada/a');
    }

    public function test_locked_files_are_refused(): void
    {
        $this->putFile('doc.txt', 'v1');
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/doc.txt']);

        Livewire::test(Files::class)
            ->call('selectEntry', 'doc.txt')
            ->callAction('rename', data: ['name' => 'other.txt'])
            ->assertNotified('Another app is editing this file.');

        Livewire::test(Files::class)
            ->call('selectEntry', 'doc.txt')
            ->callAction('delete')
            ->assertNotified('Another app is editing this file.');

        $this->assertFileExists($this->root.'/ada/doc.txt');
    }

    public function test_download_is_streamed_and_another_users_path_is_refused(): void
    {
        $this->putFile('Docs/report.pdf', '%PDF-1.4 data', true);
        $this->portalUser('bob');
        app(FileStorage::class)->ensureHome('bob');
        file_put_contents($this->root.'/bob/secret.txt', 'bob only');

        $response = $this->get('/files/download?path='.rawurlencode('Docs/report.pdf'))->assertOk();
        $this->assertSame('%PDF-1.4 data', $this->body($response));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=report.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        // A folder is a zip (PR 103), tested in PortalFolderTransferTest.
        $folder = $this->get('/files/download?path=Docs')->assertOk();
        $this->assertSame('application/zip', $folder->headers->get('Content-Type'));
        $this->assertStringStartsWith('PK', $this->body($folder));
        $this->get('/files/download?path=../bob/secret.txt')->assertNotFound();
        $this->get('/files/download?path=missing.txt')->assertNotFound();

        // The selection and the folder come from the browser and are looked up again.
        Livewire::test(Files::class)
            ->call('selectEntry', '../bob/secret.txt')
            ->callAction('delete')
            ->assertNotified('This item no longer exists, or you cannot open it.');
        Livewire::test(Files::class, ['folder' => '../bob'])->assertSet('folder', '')->assertDontSee('secret.txt');
        $this->assertFileExists($this->root.'/bob/secret.txt');
    }

    public function test_move_and_copy_dialogs_and_a_drop_reach_a_client(): void
    {
        $this->putFile('a.txt', 'hello');
        $this->putFile('Photos/old.txt', 'old', true);
        $this->putFile('Archive/x.txt', 'x', true);

        $page = Livewire::test(Files::class)->call('selectEntry', 'a.txt');
        $html = $page->html();
        $this->assertStringContainsString('data-file-path="a.txt"', $html);
        $this->assertStringContainsString('data-drop-folder=""', $html);
        $this->assertStringContainsString('data-drop-folder="Photos"', $html);
        $this->assertStringContainsString('nexusdavFileDrag', $html);

        $page->callAction('moveTo', data: ['folder' => 'Photos'])
            ->assertHasNoActionErrors()
            ->assertNotified('Moved')
            ->assertSet('selected', 'Photos/a.txt');
        $this->dav('GET', '/dav/files/ada/Photos/a.txt', 'ada', $this->token)->assertOk();
        $this->dav('GET', '/dav/files/ada/a.txt', 'ada', $this->token)->assertNotFound();

        Livewire::test(Files::class)
            ->call('selectEntry', 'Photos/a.txt')
            ->callAction('copyTo', data: ['folder' => '/'])
            ->assertNotified('Copied')
            ->assertSet('selected', 'a.txt');
        $this->assertSame('hello', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertSame('hello', file_get_contents($this->root.'/ada/Photos/a.txt'));

        Livewire::test(Files::class)
            ->call('dropEntry', 'a.txt', 'Archive')
            ->assertNotified('Moved')
            ->assertSet('selected', 'Archive/a.txt');
        $this->assertFileDoesNotExist($this->root.'/ada/a.txt');

        Livewire::test(Files::class, ['folder' => 'Photos'])
            ->call('dropEntry', 'Photos', 'Archive')
            ->assertNotified('Moved')
            ->assertSet('folder', 'Archive/Photos')
            ->assertSet('selected', 'Archive/Photos');
        $this->assertFileExists($this->root.'/ada/Archive/Photos/a.txt');

        Livewire::test(Files::class)
            ->call('dropEntry', 'Archive', 'Archive')
            ->assertNotified('This could not be saved.');
        $this->assertDirectoryExists($this->root.'/ada/Archive/Photos');
    }

    public function test_a_locked_file_can_be_copied_and_a_locked_folder_refuses_a_move(): void
    {
        $this->putFile('a.txt', 'v1');
        $this->putFile('free.txt', 'free');
        $this->putFile('Photos/old.txt', 'old', true);
        $this->putFile('Holding/x.txt', 'x', true);
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/a.txt']);

        Livewire::test(Files::class)
            ->call('selectEntry', 'a.txt')
            ->callAction('copyTo', data: ['folder' => 'Photos'])
            ->assertNotified('Copied');
        $this->assertFileExists($this->root.'/ada/Photos/a.txt');
        $this->assertSame('v1', file_get_contents($this->root.'/ada/a.txt'));

        Livewire::test(Files::class)
            ->call('selectEntry', 'a.txt')
            ->callAction('moveTo', data: ['folder' => 'Holding'])
            ->assertNotified('Another app is editing this file.');
        $this->assertFileExists($this->root.'/ada/a.txt');

        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 1, 'uri' => 'files/ada/Holding']);
        Livewire::test(Files::class)
            ->call('selectEntry', 'free.txt')
            ->callAction('moveTo', data: ['folder' => 'Holding'])
            ->assertNotified('Another app is editing this file.');
        $this->assertFileExists($this->root.'/ada/free.txt');
    }

    public function test_the_list_tree_breadcrumb_and_details(): void
    {
        $this->putFile('Work/2026/plan.txt', 'abc', true);
        $this->putFile('Work/notes.md', 'x');
        $this->putFile('zeta.txt', 'z');

        $page = Livewire::test(Files::class, ['folder' => 'Work/2026'])
            ->assertSeeInOrder(['Files', 'Work', '2026'])
            ->assertSee('plan.txt')
            ->assertDontSee('zeta.txt')
            ->call('selectEntry', 'Work/2026/plan.txt')
            ->assertSee(['text/plain', '3 B', 'Download']);
        $this->assertStringContainsString('files/download?path=Work%2F2026%2Fplan.txt', $page->html());

        $html = Livewire::test(Files::class)->html();
        $this->assertTrue(strpos($html, 'Work') < strpos($html, 'zeta.txt'), 'Folders come first.');
    }

    public function test_the_header_search_finds_files_in_every_folder(): void
    {
        $this->putFile('Work/2026/plan.txt', 'abc', true);
        $this->putFile('Work/notes.md', 'x');
        $this->putFile('planets.txt', 'z');

        $page = Livewire::test(Files::class, ['folder' => 'Work'])
            ->assertSeeHtml('placeholder="Search files"')
            ->assertDontSeeHtml('fi-ta-search-field')
            ->assertDontSee('planets.txt')
            ->set('tableSearch', 'PLAN')
            ->assertSee(['Search results in all files', 'plan.txt', 'Files / Work / 2026', 'planets.txt'])
            ->assertDontSee('notes.md')
            ->call('selectEntry', 'Work/2026/plan.txt')
            ->assertSee(['text/plain', 'Download']);

        $page->set('tableSearch', 'nothing like it')->assertSee('No files found');
        $page->set('tableSearch', '')->assertSee('notes.md')->assertDontSee('planets.txt');
    }

    public function test_the_storage_count_and_the_files_switch(): void
    {
        $this->putFile('a.bin', str_repeat('x', 1000));
        $this->putFile('Sub/b.bin', str_repeat('y', 500), true);

        Livewire::test(Files::class)->assertSee('1.5 KB in 2 files');
        $this->assertSame(1500, app(FileUsage::class)->currentForUser($this->ada)['bytes'] ?? null);

        $this->putFile('c.bin', str_repeat('z', 500));
        Livewire::test(Files::class)->assertSee('1.5 KB in 2 files')
            ->callAction('refreshStorage')
            ->assertSee('2 KB in 3 files');
        Livewire::test(StorageCard::class)->assertSee(['2 KB', 'in 3 files']);

        $this->get('/files')->assertOk();
        app(SettingsService::class)->save(['files' => false]);
        $this->get('/files')->assertNotFound();
        $this->get('/files/download?path=a.bin')->assertNotFound();
    }

    private function putFile(string $path, string $content, bool $folders = false): void
    {
        $absolute = $this->root.'/ada/'.$path;

        if ($folders || ! is_dir(dirname($absolute))) {
            app(FileStorage::class)->ensureHome('ada');
            @mkdir(dirname($absolute), 0775, true);
        }

        file_put_contents($absolute, $content);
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
