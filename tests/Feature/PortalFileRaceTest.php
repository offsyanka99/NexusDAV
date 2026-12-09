<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\ChunkedUploads;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\FileStore;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * Review, issue 3: a file write takes its name and checks the DAV lock in
 * one step, so an overlapping write cannot replace it unseen.
 */
class PortalFileRaceTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-file-race-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        config(['nexusdav.env_set' => [], 'nexusdav.files.path' => $this->root, 'nexusdav.features.files' => true]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->ada = $this->user('ada');
        app(FileStorage::class)->ensureHome('ada');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_two_uploads_to_one_new_name_cannot_both_succeed(): void
    {
        $uploads = app(ChunkedUploads::class);
        $first = $uploads->start($this->ada, '', 'report.pdf', 5, false)['id'];
        $second = $uploads->start($this->ada, '', 'report.pdf', 6, false)['id'];

        $uploads->chunk($this->ada, $first, 0, 'first');
        $this->assertRefused(AlreadyExists::class, fn () => $uploads->chunk($this->ada, $second, 0, 'second'));

        $this->assertSame('first', file_get_contents($this->root.'/ada/report.pdf'));

        // The refused upload stays, so the page's Replace can finish it; Skip removes it.
        $this->assertSame(['upload-chunked-'.$second, 'upload-chunked-'.$second.'.json'], array_values(array_diff(scandir($this->root.'/'.FileStorage::UPLOADS) ?: [], ['.', '..'])));
        $uploads->cancel($this->ada, $second);
        $this->assertSame([], array_values(array_diff(scandir($this->root.'/'.FileStorage::UPLOADS) ?: [], ['.', '..'])));
    }

    public function test_a_move_onto_a_name_taken_in_between_is_refused_and_a_folder_moves_whole(): void
    {
        $store = app(FileStore::class);
        file_put_contents($this->root.'/ada/a.txt', 'a');
        mkdir($this->root.'/ada/Docs');
        file_put_contents($this->root.'/ada/Docs/inside.txt', 'inside');
        $storage = app(FileStorage::class);

        // The name appears after the check: the move does not replace it.
        file_put_contents($this->root.'/ada/b.txt', 'b');
        $this->assertFalse($storage->moveToFreeName($this->root.'/ada/a.txt', $this->root.'/ada/b.txt'));
        $this->assertSame('b', file_get_contents($this->root.'/ada/b.txt'));
        $this->assertFileExists($this->root.'/ada/a.txt');

        mkdir($this->root.'/ada/Taken');
        $this->assertFalse($storage->moveToFreeName($this->root.'/ada/Docs', $this->root.'/ada/Taken'));

        $store->rename($this->ada, 'Docs', 'Papers');
        $this->assertSame('inside', file_get_contents($this->root.'/ada/Papers/inside.txt'));
        $store->rename($this->ada, 'a.txt', 'c.txt');
        $this->assertSame('a', file_get_contents($this->root.'/ada/c.txt'));
        $this->assertFileDoesNotExist($this->root.'/ada/a.txt');
    }

    public function test_a_new_folder_whose_name_is_taken_in_between_is_refused(): void
    {
        // PR 123: another request makes a file of that name after the check.
        $this->app->instance(FileStorage::class, new class extends FileStorage
        {
            public function makeNewDirectory(string $path): bool
            {
                file_put_contents($path, 'a file');

                return parent::makeNewDirectory($path);
            }
        });

        $this->assertRefused(AlreadyExists::class, fn () => app(FileStore::class)->createFolder($this->ada, '', 'Docs'));

        $this->assertSame('a file', file_get_contents($this->root.'/ada/Docs'));
    }

    public function test_a_lock_is_checked_again_at_the_change_and_a_delete_goes_through_the_trash(): void
    {
        $store = app(FileStore::class);
        file_put_contents($this->root.'/ada/locked.txt', 'x');
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 1800, 'created' => time(), 'token' => 'opaquelocktoken:1', 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/locked.txt']);

        $this->assertRefused(LockedItem::class, fn () => $store->write($this->ada, '', 'locked.txt', 'new'));
        $this->assertRefused(LockedItem::class, fn () => $store->delete($this->ada, 'locked.txt'));
        $this->assertSame('x', file_get_contents($this->root.'/ada/locked.txt'));

        DB::table('locks')->delete();
        mkdir($this->root.'/ada/Old');
        file_put_contents($this->root.'/ada/Old/f.txt', 'f');
        $store->delete($this->ada, 'Old');
        $this->assertDirectoryDoesNotExist($this->root.'/ada/Old');
        $this->assertDirectoryDoesNotExist($this->root.'/'.FileStorage::UPLOADS);
        $this->assertSame(['Old'], array_map(fn ($item) => $item->name(), $store->trashed($this->ada)));
    }
}
