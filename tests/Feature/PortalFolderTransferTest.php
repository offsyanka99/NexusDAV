<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Services\Dav\DiskSpace;
use App\Services\Dav\FileStorage;
use App\Services\Portal\FileStore;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;
use ZipArchive;

/**
 * PR 103: a folder uploaded with its folders, and a folder downloaded as a
 * zip.
 */
class PortalFolderTransferTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-portal-folders-'.bin2hex(random_bytes(6));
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
        FileStorage::forgetFreeSpace();

        parent::tearDown();
    }

    public function test_a_nested_folder_arrives_and_each_new_folder_and_file_pushes(): void
    {
        mkdir($this->root.'/ada/Docs');
        $home = $this->subscribe('/dav/files/ada/Docs/', 'ada', $this->token)->topic;
        Queue::fake();

        $this->upload('Docs', 'Trip/Day 1', 'a.jpg', 'jpeg')->assertOk()->assertJson(['done' => true]);
        $this->assertPushQueued($home);
        $day = $this->subscribe('/dav/files/ada/Docs/Trip/Day%201/', 'ada', $this->token)->topic;
        $trip = $this->subscribe('/dav/files/ada/Docs/Trip/', 'ada', $this->token)->topic;
        DB::table('push_outbox')->delete();

        $this->upload('Docs', 'Trip', 'b.txt', 'b')->assertOk();
        $this->assertPushQueued($trip);
        DB::table('push_outbox')->delete();
        $this->upload('Docs', 'Trip/Day 2', 'c.txt', 'c')->assertOk();
        $this->assertPushQueued($trip);
        $this->assertFalse(DB::table('push_outbox')->where('topic', $day)->exists(), 'A folder that was reused is not pushed.');

        foreach (['Trip/Day%201/a.jpg' => 'jpeg', 'Trip/b.txt' => 'b', 'Trip/Day%202/c.txt' => 'c'] as $path => $content) {
            $this->assertSame($content, $this->body($this->dav('GET', '/dav/files/ada/Docs/'.$path, 'ada', $this->token)->assertOk()));
        }

        $this->assertSame([], glob($this->root.'/'.FileStorage::UPLOADS.'/upload-chunked-*') ?: []);
        Livewire::test(Files::class)->assertSeeHtml('webkitdirectory')->assertSee('Upload folder')
            ->assertSeeHtml('x-on:drop.window="drop($event)"')->assertSee('Drop files or folders to upload them here');
    }

    public function test_a_path_that_leaves_the_folder_is_refused_and_nothing_is_written(): void
    {
        $this->user('bob');
        app(FileStorage::class)->ensureHome('bob');

        foreach (['../bob', 'Trip/../../bob', 'Trip/./x', '/etc', 'Trip//x', '.', 'a'."\0".'b'] as $path) {
            $this->postJson('/files/uploads', ['folder' => '', 'path' => $path, 'name' => 'evil.txt', 'size' => 4])
                ->assertStatus(422);
        }

        $this->postJson('/files/uploads', ['folder' => '../bob', 'path' => 'Trip', 'name' => 'evil.txt', 'size' => 4])->assertNotFound();
        $this->postJson('/files/uploads', ['folder' => '', 'path' => ['Trip'], 'name' => 'evil.txt', 'size' => 4])->assertStatus(422);

        // Too deep or too long: refused before the first folder is made.
        foreach ([implode('/', array_fill(0, 256, 'd')), str_repeat('x', 200).str_repeat('/'.str_repeat('x', 200), 20)] as $path) {
            $this->postJson('/files/uploads', ['folder' => '', 'path' => $path, 'name' => 'deep.txt', 'size' => 4])
                ->assertStatus(422)
                ->assertJsonPath('message', 'This could not be saved. The folder of the upload is not valid.');
        }

        $this->assertSame([], array_values(array_diff(scandir($this->root.'/ada') ?: [], ['.', '..'])));
        $this->assertSame([], array_values(array_diff(scandir($this->root.'/bob') ?: [], ['.', '..'])));

        $deepest = implode('/', array_fill(0, 255, 'd'));
        $this->upload('', $deepest, 'deep.txt', 'deep')->assertOk();
        $this->assertFileExists($this->root.'/ada/'.$deepest.'/deep.txt');
    }

    public function test_an_existing_folder_is_reused_an_existing_file_asks_and_a_file_in_the_way_refuses(): void
    {
        mkdir($this->root.'/ada/Trip');
        file_put_contents($this->root.'/ada/Trip/a.jpg', 'old');
        file_put_contents($this->root.'/ada/Notes', 'a file');

        $this->postJson('/files/uploads', ['path' => 'Trip', 'name' => 'a.jpg', 'size' => 3])
            ->assertStatus(409)
            ->assertJsonPath('code', 'exists');
        $this->upload('', 'Trip', 'a.jpg', 'new', true)->assertOk();
        $this->assertSame('new', file_get_contents($this->root.'/ada/Trip/a.jpg'));

        $this->postJson('/files/uploads', ['path' => 'Notes/2026', 'name' => 'x.txt', 'size' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This could not be saved. A file has the name of a folder of the upload.');
        $this->assertSame('a file', file_get_contents($this->root.'/ada/Notes'));

        // A symbolic link is never followed.
        symlink($this->root.'/ada/Trip', $this->root.'/ada/Link');
        $this->postJson('/files/uploads', ['path' => 'Link', 'name' => 'x.txt', 'size' => 1])->assertStatus(422);
        $this->assertFileDoesNotExist($this->root.'/ada/Trip/x.txt');
    }

    public function test_a_file_over_the_limit_fails_alone_and_makes_no_folder(): void
    {
        config(['nexusdav.files.max_upload_mb' => 1]);

        $this->postJson('/files/uploads', ['path' => 'Big/Inside', 'name' => 'big.bin', 'size' => 1048577])->assertStatus(413);
        $this->assertDirectoryDoesNotExist($this->root.'/ada/Big');

        $this->upload('', 'Big', 'small.txt', 'small')->assertOk();
        $this->assertFileExists($this->root.'/ada/Big/small.txt');
    }

    public function test_a_folder_downloads_as_a_zip_without_links_and_a_lock_does_not_stop_it(): void
    {
        $this->user('bob');
        app(FileStorage::class)->ensureHome('bob');
        file_put_contents($this->root.'/bob/secret.txt', 'bob only');
        mkdir($this->root.'/ada/Docs/Sub/Deeper', 0775, true);
        mkdir($this->root.'/ada/Docs/Empty');
        file_put_contents($this->root.'/ada/Docs/a.txt', 'alpha');
        file_put_contents($this->root.'/ada/Docs/Sub/b.txt', 'beta');
        file_put_contents($this->root.'/ada/Docs/Sub/Deeper/Ç.txt', 'gamma');
        file_put_contents($this->root.'/ada/outside.txt', 'not in the folder');
        symlink($this->root.'/bob/secret.txt', $this->root.'/ada/Docs/linked.txt');
        symlink($this->root.'/bob', $this->root.'/ada/Docs/linked-folder');
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/Docs/a.txt']);
        DB::table('push_outbox')->delete();

        $response = $this->get('/files/download?path=Docs')->assertOk();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=Docs.zip', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $zip = $this->zip($this->body($response));
        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
            $this->assertSame(ZipArchive::CM_STORE, $zip->statIndex($index)['comp_method'] ?? null);
        }

        sort($names);
        $this->assertSame(['Empty/', 'Sub/', 'Sub/Deeper/', 'Sub/Deeper/Ç.txt', 'Sub/b.txt', 'a.txt'], $names);
        $this->assertSame('alpha', $zip->getFromName('a.txt'));
        $this->assertSame('gamma', $zip->getFromName('Sub/Deeper/Ç.txt'));
        $zip->close();

        $this->assertSame([], $this->archives(), 'The archive is removed once sent.');
        $this->assertSame(0, DB::table('push_outbox')->count(), 'A download pushes nothing.');

        // A file is still the file, and an empty folder is an empty zip.
        $this->assertSame('alpha', $this->body($this->get('/files/download?path=Docs%2Fa.txt')->assertOk()));
        $empty = $this->zip($this->body($this->get('/files/download?path=Docs%2FEmpty')->assertOk()));
        $this->assertSame(0, $empty->numFiles);
        $empty->close();

        $this->get('/files/download?path=Docs%2Flinked-folder')->assertNotFound();
        $this->get('/files/download?path=..%2Fbob')->assertNotFound();

        $html = Livewire::test(Files::class)->call('selectEntry', 'Docs')->html();
        $this->assertStringContainsString('files/download?path=Docs', $html);
    }

    public function test_too_many_entries_or_too_little_free_space_is_refused_and_leaves_no_archive(): void
    {
        mkdir($this->root.'/ada/Many/Inside', 0775, true);

        for ($index = 0; $index < FileStore::ARCHIVE_LIMIT; $index++) {
            touch($this->root.'/ada/Many/Inside/'.$index);
        }

        $this->get('/files/download?path=Many')->assertRedirect(Files::getUrl(panel: 'portal'));
        $this->assertSame([], $this->archives());
        Notification::assertNotified(Notification::make()
            ->danger()
            ->title('The folder could not be downloaded.')
            ->body('The folder holds more than 10,000 files and folders, too many for one download.'));

        mkdir($this->root.'/ada/Work/Big', 0775, true);
        file_put_contents($this->root.'/ada/Work/Big/a.bin', str_repeat('x', 4096));
        $this->app->instance(DiskSpace::class, new class extends DiskSpace
        {
            public function free(string $path): ?int
            {
                return 1024 * 1024 * 1024 + 1000;
            }
        });
        FileStorage::forgetFreeSpace();

        $this->get('/files/download?path=Work%2FBig')->assertRedirect(Files::getUrl(['folder' => 'Work'], panel: 'portal'));
        $this->assertSame([], $this->archives());
        Notification::assertNotified(Notification::make()
            ->danger()
            ->title('The folder could not be downloaded.')
            ->body('There is not enough free space on the server.'));
    }

    private function upload(string $folder, string $path, string $name, string $content, bool $replace = false): TestResponse
    {
        $id = (string) $this->postJson('/files/uploads', ['folder' => $folder, 'path' => $path, 'name' => $name, 'size' => strlen($content), 'replace' => $replace])
            ->assertCreated()
            ->json('id');

        return $this->call('PUT', '/files/uploads/'.$id.'?offset=0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $content);
    }

    private function zip(string $data): ZipArchive
    {
        $file = tempnam(sys_get_temp_dir(), 'nexusdav-zip-');
        file_put_contents($file, $data);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file, ZipArchive::RDONLY) === true);
        register_shutdown_function(static fn () => @unlink($file));

        return $zip;
    }

    /**
     * @return list<string>
     */
    private function archives(): array
    {
        return glob($this->root.'/'.FileStorage::UPLOADS.'/upload-archive-*') ?: [];
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }
}
