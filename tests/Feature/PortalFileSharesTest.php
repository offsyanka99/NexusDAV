<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Filament\Portal\SharedFiles;
use App\Jobs\SendMail;
use App\Models\FileShare;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Dav\SharingService;
use App\Services\Mail\ShareMail;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\FileShares;
use App\Services\Portal\FileStore;
use App\Services\SettingsService;
use App\Services\UserService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * Sharing a file or a folder with other users in the portal (Files, Share;
 * Shared with me).
 */
class PortalFileSharesTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private User $bob;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-file-shares-'.bin2hex(random_bytes(6));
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
        $this->bob = $this->portalUser('bob');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);

        $this->putFile('Shared/Photos/a.txt', 'abc');
        $this->putFile('Shared/b.txt', 'bb');
        $this->putFile('secret.txt', 'private');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_a_shared_folder_is_browsed_and_downloaded_by_the_sharee(): void
    {
        app(FileShares::class)->search($this->ada, 'Shared', 'bob');

        Livewire::test(Files::class)
            ->call('selectEntry', 'Shared')
            ->callAction('shareEntry', data: ['users' => [(int) $this->bob->getKey()], 'access' => SharingService::READ])
            ->assertHasNoActionErrors()
            ->assertNotified('Shared');

        $share = FileShare::query()->sole();
        $this->assertSame(['Shared', SharingService::READ, (int) $this->bob->getKey()], [$share->path, $share->access, $share->sharee_id]);
        Livewire::test(Files::class)->call('selectEntry', 'Shared')->assertSee('Shared with 1 person');

        $this->asUser($this->bob);
        Livewire::test(SharedFiles::class)
            ->assertSee(['Shared', 'Shared by Ada', 'Read only'])
            ->assertDontSee('secret.txt');
        Livewire::test(SharedFiles::class, ['share' => (string) $share->getKey()])
            ->assertSet('share', (string) $share->getKey())
            ->assertSee(['Photos', 'b.txt', 'Shared by Ada'])
            ->assertDontSee('secret.txt');
        Livewire::test(SharedFiles::class, ['share' => (string) $share->getKey(), 'folder' => 'Photos'])
            ->assertSee('a.txt')
            ->assertDontSee('b.txt');

        $this->assertSame('abc', $this->body($this->get('/files/download?share='.$share->getKey().'&path=Photos/a.txt')->assertOk()));
        $this->get('/files/download?share='.$share->getKey().'&path='.rawurlencode('../secret.txt'))->assertNotFound();
        $this->get('/files/download?share='.$share->getKey().'&path='.rawurlencode('Photos/../../secret.txt'))->assertNotFound();
        $this->get('/files/download?share=abc&path=b.txt')->assertNotFound();
        $this->get('/files/download?path=Shared/b.txt')->assertNotFound();

        // Read only: no writes inside it.
        Livewire::test(SharedFiles::class, ['share' => (string) $share->getKey()])
            ->assertDontSee('New folder')
            ->callAction('newFolder', data: ['name' => 'Mine'])
            ->assertNotified('This could not be saved.');
        $this->assertDirectoryDoesNotExist($this->root.'/ada/Shared/Mine');
        $this->postJson('/files/uploads?share='.$share->getKey(), ['folder' => '', 'name' => 'up.txt', 'size' => 2])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This could not be saved. The folder is shared with you read only.');
    }

    public function test_a_share_not_the_users_is_not_found(): void
    {
        $share = $this->share('Shared', SharingService::READ_WRITE);
        $cleo = $this->portalUser('cleo');
        $this->asUser($cleo);

        Livewire::test(SharedFiles::class, ['share' => (string) $share->getKey()])
            ->assertSet('share', '')
            ->assertSee('Nothing is shared with you')
            ->assertDontSee('b.txt');
        $this->get('/files/download?share='.$share->getKey().'&path=b.txt')->assertNotFound();
        $this->get('/files/download?share='.$share->getKey())->assertNotFound();
        $this->postJson('/files/uploads?share='.$share->getKey(), ['folder' => '', 'name' => 'up.txt', 'size' => 2])->assertNotFound();
        $this->postJson('/files/uploads?share=0', ['folder' => '', 'name' => 'up.txt', 'size' => 2])->assertStatus(422);
        $this->assertFileDoesNotExist($this->root.'/ada/Shared/up.txt');

        // Nor is the owner's home open to the sharee over WebDAV.
        $this->dav('PROPFIND', '/dav/files/ada/Shared/', 'bob', $this->token($this->bob), ['Depth' => '0'])->assertNotFound();
    }

    public function test_a_read_and_write_folder_takes_writes_as_the_owner(): void
    {
        $share = $this->share('Shared', SharingService::READ_WRITE);
        $this->asUser($this->bob);
        $id = (string) $share->getKey();

        Livewire::test(SharedFiles::class, ['share' => $id])
            ->assertSee(['New folder', 'Read and write'])
            ->callAction('newFolder', data: ['name' => 'Inbox'])
            ->assertNotified('Folder created');
        $this->assertDirectoryExists($this->root.'/ada/Shared/Inbox');

        Livewire::test(SharedFiles::class, ['share' => $id])
            ->callTableAction('renameShared', 'b.txt', data: ['name' => 'c.txt'])
            ->assertNotified('Renamed');
        $this->assertFileExists($this->root.'/ada/Shared/c.txt');

        Livewire::test(SharedFiles::class, ['share' => $id])
            ->callTableAction('deleteShared', 'c.txt')
            ->assertNotified('Deleted');
        $this->assertFileDoesNotExist($this->root.'/ada/Shared/c.txt');
        $this->assertCount(1, app(FileStore::class)->trashed($this->ada), "It is in the owner's Trash.");
        $this->assertCount(0, app(FileStore::class)->trashed($this->bob));

        $upload = (string) $this->postJson('/files/uploads?share='.$id, ['folder' => 'Inbox', 'name' => 'up.txt', 'size' => 2])->assertCreated()->json('id');
        $this->chunk($upload, 0, 'hi')->assertOk()->assertJson(['done' => true]);
        $this->assertSame('hi', file_get_contents($this->root.'/ada/Shared/Inbox/up.txt'));
        $this->assertFileDoesNotExist($this->root.'/bob/Inbox/up.txt');

        // A path out of the share is not found.
        $this->postJson('/files/uploads?share='.$id, ['folder' => '..', 'name' => 'up.txt', 'size' => 2])->assertNotFound();
        $this->postJson('/files/uploads?share='.$id, ['folder' => 'Inbox/../..', 'name' => 'up.txt', 'size' => 2])->assertNotFound();
        $this->assertFileDoesNotExist($this->root.'/ada/up.txt');

        // Made read only while an upload is open: the next chunk is refused and the upload goes.
        $open = (string) $this->postJson('/files/uploads?share='.$id, ['folder' => '', 'name' => 'late.txt', 'size' => 2])->assertCreated()->json('id');
        app(FileShares::class)->changeAccess($this->ada, 'Shared', (int) $this->bob->getKey(), SharingService::READ);
        $this->chunk($open, 0, 'hi')->assertStatus(422);
        $this->assertFileDoesNotExist($this->root.'/ada/Shared/late.txt');
    }

    public function test_a_file_is_shared_read_only_and_a_share_follows_its_entry(): void
    {
        $this->putFile('doc.txt', 'v1');
        app(FileShares::class)->search($this->ada, 'doc.txt', 'bob');
        $this->assertThrows(
            fn () => app(FileShares::class)->share($this->ada, 'doc.txt', [(int) $this->bob->getKey()], SharingService::READ_WRITE),
            InvalidItem::class,
            'A file is shared read only.',
        );
        $file = $this->share('doc.txt', SharingService::READ);

        Livewire::test(Files::class)
            ->call('selectEntry', 'doc.txt')
            ->callAction('rename', data: ['name' => 'doc2.txt'])
            ->assertNotified('Renamed');
        $this->assertSame('doc2.txt', $file->fresh()?->path);

        mkdir($this->root.'/ada/Sub');
        $this->dav('MOVE', '/dav/files/ada/doc2.txt', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/Sub/doc3.txt'])->assertCreated();
        $this->assertSame('Sub/doc3.txt', $file->fresh()?->path);

        $folder = $this->share('Sub', SharingService::READ_WRITE);
        $this->dav('MOVE', '/dav/files/ada/Sub', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/Moved'])->assertCreated();
        $this->assertSame(['Moved/doc3.txt', 'Moved'], [$file->fresh()?->path, $folder->fresh()?->path]);

        $this->asUser($this->bob);
        $this->assertSame('v1', $this->body($this->get('/files/download?share='.$file->getKey())->assertOk()));
        $this->asUser($this->ada);

        $this->dav('DELETE', '/dav/files/ada/Moved', 'ada', $this->token)->assertNoContent();
        $this->assertSame(0, FileShare::query()->count());

        $other = $this->share('secret.txt', SharingService::READ);
        app(FileStore::class)->delete($this->ada, 'secret.txt');
        $this->assertNull($other->fresh());

        // A MOVE over a shared entry drops the share of the entry it replaced.
        $this->putFile('one.txt', '1');
        $this->putFile('two.txt', '2');
        $replaced = $this->share('two.txt', SharingService::READ);
        $this->dav('MOVE', '/dav/files/ada/one.txt', 'ada', $this->token, ['Destination' => 'https://dav.example.org/dav/files/ada/two.txt', 'Overwrite' => 'T'])->assertNoContent();
        $this->assertNull($replaced->fresh());
    }

    public function test_leave_unshare_and_account_deletion(): void
    {
        $share = $this->share('Shared', SharingService::READ);
        $this->asUser($this->bob);
        Livewire::test(SharedFiles::class)
            ->callTableAction('leaveShared', 'share-'.$share->getKey())
            ->assertNotified('You left the share');
        $this->assertNull($share->fresh());
        $this->assertDirectoryExists($this->root.'/ada/Shared');

        $this->asUser($this->ada);
        $this->share('Shared', SharingService::READ);
        Livewire::test(Files::class)
            ->call('selectEntry', 'Shared')
            ->call('setFileShareAccess', (int) $this->bob->getKey(), SharingService::READ_WRITE)
            ->assertNotified('Access changed');
        $this->assertSame(SharingService::READ_WRITE, FileShare::query()->sole()->access);
        Livewire::test(Files::class)
            ->call('selectEntry', 'Shared')
            ->call('removeFileShare', (int) $this->bob->getKey())
            ->assertNotified('Share removed');
        $this->assertSame(0, FileShare::query()->count());

        $this->share('Shared', SharingService::READ);
        app(UserService::class)->delete($this->bob);
        $this->assertSame(0, FileShare::query()->count());
    }

    public function test_the_sharee_gets_one_mail(): void
    {
        app(SettingsService::class)->save(['mail' => true, 'smtp_host' => 'smtp.example.com', 'mail_from_address' => 'dav@example.com']);
        Bus::fake([SendMail::class]);

        $this->share('Shared', SharingService::READ_WRITE);
        $this->share('Shared', SharingService::READ);
        $this->share('secret.txt', SharingService::READ);

        $mails = Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === ShareMail::TYPE)->values()->all();
        $this->assertCount(2, $mails);
        $this->assertSame('A folder was shared with you', $mails[0]->message->subject);
        $this->assertStringStartsWith('Ada (ada) shared the folder "Shared" with you, read and write.', $mails[0]->message->text);
        $this->assertStringContainsString('Open Files in the user portal and choose Shared with me.', $mails[0]->message->text);
        $this->assertSame('A file was shared with you', $mails[1]->message->subject);
    }

    public function test_sharing_off_hides_share_and_shared_with_me(): void
    {
        $share = $this->share('Shared', SharingService::READ);
        app(SettingsService::class)->save(['sharing' => false]);

        $this->assertStringNotContainsString('Shared with me', Livewire::test(Files::class)->html());
        $this->get('/files/shared')->assertNotFound();
        $this->asUser($this->bob);
        $this->get('/files/download?share='.$share->getKey())->assertNotFound();
    }

    private function share(string $path, int $access): FileShare
    {
        app(FileShares::class)->search($this->ada, $path, 'bob');
        app(FileShares::class)->share($this->ada, $path, [(int) $this->bob->getKey()], $access);

        return FileShare::query()->where('path', $path)->latest('id')->firstOrFail();
    }

    private function asUser(User $user): void
    {
        $this->flushSession();
        $this->actingAs($user);
    }

    private function putFile(string $path, string $content): void
    {
        $absolute = $this->root.'/ada/'.$path;
        app(FileStorage::class)->ensureHome('ada');
        @mkdir(dirname($absolute), 0775, true);
        file_put_contents($absolute, $content);
    }

    private function chunk(string $id, int $offset, string $data): TestResponse
    {
        return $this->call('PUT', '/files/uploads/'.$id.'?offset='.$offset, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $data);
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
