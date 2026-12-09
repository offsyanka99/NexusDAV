<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\Dav\FileStorage;
use App\Services\FileQuota;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * PR 123: a create, move, rename or MKCOL in a file home takes its name in
 * one step, so a name another request takes between the check and the
 * write is never replaced unseen. The race is made by a storage whose hooks
 * take the name in that gap.
 */
class FilesExclusiveCreateTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = '/dav/files/ada/';

    private string $root;

    private string $token;

    private User $ada;

    /**
     * @var FileStorage&object{beforeFill: ?\Closure, beforeMove: ?\Closure, beforeDirectory: ?\Closure, hardLinks: bool}
     */
    private FileStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/nexusdav-files-test-'.bin2hex(random_bytes(6));
        mkdir($base);
        $this->root = $base.'/files';

        config([
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.files' => true,
        ]);

        $this->storage = new class extends FileStorage
        {
            public ?\Closure $beforeFill = null;

            public ?\Closure $beforeMove = null;

            public ?\Closure $beforeDirectory = null;

            public bool $hardLinks = true;

            protected function openTemporary(string $path)
            {
                [$hook, $this->beforeFill] = [$this->beforeFill, null];
                $hook?->__invoke();

                return parent::openTemporary($path);
            }

            public function moveToFreeName(string $from, string $to): bool
            {
                [$hook, $this->beforeMove] = [$this->beforeMove, null];
                $hook?->__invoke();

                return parent::moveToFreeName($from, $to);
            }

            public function makeNewDirectory(string $path): bool
            {
                [$hook, $this->beforeDirectory] = [$this->beforeDirectory, null];
                $hook?->__invoke();

                return parent::makeNewDirectory($path);
            }

            protected function hardLink(string $from, string $to): bool
            {
                return $this->hardLinks && parent::hardLink($from, $to);
            }
        };
        $this->app->instance(FileStorage::class, $this->storage);

        $this->ada = app(UserService::class)->create([
            'username' => 'ada',
            'display_name' => 'Ada',
            'email' => 'ada@example.com',
        ]);
        $this->token = app(AppPasswordService::class)->issue($this->ada, 'laptop')['token'];
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree(dirname($this->root));

        parent::tearDown();
    }

    public function test_a_create_that_loses_its_name_answers_412_with_if_none_match_and_replaces_without(): void
    {
        $this->ada->forceFill(['quota_bytes' => 1000])->save();

        foreach ([true, false] as $hardLinks) {
            $this->storage->hardLinks = $hardLinks;
            $name = $hardLinks ? 'linked.txt' : 'placeholder.txt';

            // Another client writes the name while this upload is written.
            $this->storage->beforeFill = $this->otherClientWrites($name, 'first');
            $this->dav('PUT', $name, 'second', ['If-None-Match' => '*'])->assertStatus(412);
            $this->assertSame('first', file_get_contents($this->disk($name)));

            // Without If-None-Match the PUT asked to replace: it does, and
            // the file that was there goes to the Trash.
            unlink($this->disk($name));
            app(FileQuota::class)->record('ada', -5, -1);
            $this->storage->beforeFill = $this->otherClientWrites($name, 'first');
            $this->dav('PUT', $name, 'second')->assertCreated();
            $this->assertSame('second', file_get_contents($this->disk($name)));
            $this->assertSame([], $this->leftUploads());
        }

        $trashed = glob($this->root.'/'.FileStorage::META.'/ada/trash/*/data') ?: [];
        $this->assertCount(2, $trashed);
        $this->assertSame(['first', 'first'], array_map(fn (string $path): string => (string) file_get_contents($path), $trashed));

        // Each upload is counted once: two files of 6 bytes, two of 5 in the Trash.
        $row = DB::table('file_usage')->where('user_id', $this->ada->id)->first();
        $this->assertSame([12, 2, 10, 2], [(int) $row->bytes, (int) $row->files, (int) $row->trash_bytes, (int) $row->trash_files]);
    }

    public function test_a_create_whose_name_became_a_folder_is_refused_and_keeps_the_folder(): void
    {
        $this->storage->beforeFill = fn () => mkdir($this->disk('a.txt'));

        $this->dav('PUT', 'a.txt', 'x')->assertForbidden();

        $this->assertDirectoryExists($this->disk('a.txt'));
        $this->assertSame([], $this->leftUploads());
        $this->assertSame([], glob($this->root.'/'.FileStorage::META.'/ada/trash/*') ?: []);
    }

    public function test_a_move_copy_or_rename_without_overwrite_onto_a_name_taken_in_between_answers_412(): void
    {
        $this->dav('PUT', 'a.txt', 'alpha')->assertCreated();
        $this->dav('MKCOL', 'docs/')->assertCreated();

        // A rename inside the folder (setName) and a move into another (moveInto).
        foreach (['b.txt', 'docs/b.txt'] as $target) {
            $this->storage->beforeMove = fn () => file_put_contents($this->disk($target), 'other');

            $this->dav('MOVE', 'a.txt', null, ['Destination' => self::HOME.$target, 'Overwrite' => 'F'])->assertStatus(412);

            $this->assertSame('other', file_get_contents($this->disk($target)));
            $this->assertSame('alpha', file_get_contents($this->disk('a.txt')));
        }

        // A folder too.
        $this->storage->beforeMove = fn () => mkdir($this->disk('papers'));
        $this->dav('MOVE', 'docs/', null, ['Destination' => self::HOME.'papers/', 'Overwrite' => 'F'])->assertStatus(412);
        $this->assertFileExists($this->disk('docs/b.txt'));
        $this->assertSame([], array_values(array_diff(scandir($this->disk('papers')) ?: [], ['.', '..'])));

        // An overwrite still replaces, through the Trash.
        $this->dav('MOVE', 'a.txt', null, ['Destination' => self::HOME.'b.txt'])->assertNoContent();
        $this->assertSame('alpha', file_get_contents($this->disk('b.txt')));

        // A COPY without overwrite does not replace a name taken while it copies.
        $this->storage->beforeFill = fn () => file_put_contents($this->disk('c.txt'), 'other');
        $this->dav('COPY', 'b.txt', null, ['Destination' => self::HOME.'c.txt', 'Overwrite' => 'F'])->assertStatus(412);
        $this->assertSame('other', file_get_contents($this->disk('c.txt')));
        $this->assertSame([], $this->leftUploads());
    }

    public function test_a_mkcol_whose_name_is_taken_in_between_answers_405(): void
    {
        $this->storage->beforeDirectory = fn () => file_put_contents($this->disk('docs'), 'a file');

        $this->dav('MKCOL', 'docs/')->assertStatus(405);

        $this->assertSame('a file', file_get_contents($this->disk('docs')));
        $this->dav('MKCOL', 'other/')->assertCreated();
        $this->assertDirectoryExists($this->disk('other'));
    }

    private function otherClientWrites(string $name, string $content): \Closure
    {
        return function () use ($name, $content): void {
            file_put_contents($this->disk($name), $content);
            app(FileQuota::class)->record('ada', strlen($content), 1);
        };
    }

    private function disk(string $path): string
    {
        return $this->root.'/ada/'.rtrim($path, '/');
    }

    /**
     * @return list<string>
     */
    private function leftUploads(): array
    {
        return array_values(array_diff(scandir($this->root.'/'.FileStorage::UPLOADS) ?: [], ['.', '..']));
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function dav(string $method, string $path, ?string $body = null, array $headers = []): TestResponse
    {
        $server = ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('ada:'.$this->token)];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call($method, self::HOME.$path, [], [], [], $server, $body);
    }
}
