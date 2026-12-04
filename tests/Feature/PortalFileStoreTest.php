<?php

namespace Tests\Feature;

use App\Jobs\SendPushMessages;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Normalizer;
use Tests\Support\PortalHelpers;
use Tests\TestCase;
use Throwable;

/**
 * PR 50a, step 11: the portal's file writes keep the WebDAV rules (names,
 * links, the upload limit, locks) and push like the DAV plugin.
 */
class PortalFileStoreTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/nexusdav-portal-files-'.bin2hex(random_bytes(6));
        mkdir($base);
        $this->root = $base.'/files';
        mkdir($base.'/outside');
        file_put_contents($base.'/outside/secret.txt', 'outside the homes');

        config([
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.files' => true,
            'nexusdav.features.push' => true,
            'nexusdav.push.files' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        $this->fakeDelivery();
        $this->ada = $this->user('ada');
        $this->token = $this->token($this->ada);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree(dirname($this->root));

        parent::tearDown();
    }

    public function test_folders_and_files_are_created_listed_read_and_seen_over_webdav(): void
    {
        $folder = $this->files()->createFolder($this->ada, '', 'Photos');
        $this->assertTrue($folder->folder);
        $this->assertSame('Photos', $folder->path);

        $file = $this->files()->write($this->ada, 'Photos', 'a.txt', 'hello');
        $this->assertSame('Photos/a.txt', $file->path);
        $this->assertSame(5, $file->size);
        $this->files()->write($this->ada, '', 'b.txt', 'b');
        $this->files()->createFolder($this->ada, '', 'Archive');

        $this->assertSame(['Archive', 'Photos', 'b.txt'], array_map(fn ($entry) => $entry->name, $this->files()->list($this->ada)));

        $stream = $this->files()->read($this->ada, 'Photos/a.txt');
        $this->assertSame('hello', stream_get_contents($stream));
        fclose($stream);

        $get = $this->dav('GET', '/dav/files/ada/Photos/a.txt', 'ada', $this->token)->assertOk();
        $this->assertSame($file->etag, $get->headers->get('ETag'));

        $this->files()->write($this->ada, 'Photos', 'a.txt', 'replaced');
        $this->assertSame('replaced', file_get_contents($this->root.'/ada/Photos/a.txt'));
    }

    public function test_names_follow_the_webdav_rules(): void
    {
        // NFD in, NFC on disk, as a WebDAV client's name.
        $entry = $this->files()->write($this->ada, '', "Cafe\u{0301}.txt", 'x');
        $this->assertSame("Caf\u{00E9}.txt", $entry->name);
        $this->assertFileExists($this->root."/ada/Caf\u{00E9}.txt");

        foreach (['', '.', '..', 'a/b', "bad\x01name", str_repeat('n', 256)] as $name) {
            $this->assertRefused(InvalidItem::class, fn () => $this->files()->write($this->ada, '', $name, 'x'));
        }

        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->createFolder($this->ada, '', "Caf\u{00E9}.txt"));
        $this->files()->createFolder($this->ada, '', 'Docs');
        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->write($this->ada, '', 'Docs', 'x'));
    }

    public function test_a_path_outside_the_home_and_a_link_are_refused(): void
    {
        $this->files()->createFolder($this->ada, '', 'Docs');
        symlink(dirname($this->root).'/outside', $this->root.'/ada/link');

        foreach (['..', '../outside/secret.txt', 'Docs/../../outside', '/etc/passwd', '%2e%2e/outside', 'Docs/%2F', 'link', 'link/secret.txt', 'missing', "Docs\0"] as $path) {
            $this->assertRefused(NotFound::class, fn () => $this->files()->read($this->ada, $path));
            $this->assertRefused(NotFound::class, fn () => $this->files()->list($this->ada, $path));
        }

        $this->assertRefused(NotFound::class, fn () => $this->files()->write($this->ada, 'link', 'x.txt', 'x'));
        $this->assertRefused(NotFound::class, fn () => $this->files()->delete($this->ada, '../outside'));
        $this->assertNotContains('link', array_map(fn ($entry) => $entry->name, $this->files()->list($this->ada)));
        $this->assertFileExists(dirname($this->root).'/outside/secret.txt');

        // Another user's home is outside this user's.
        $this->user('bob');
        $this->files()->write($this->user('cleo'), '', 'mine.txt', 'cleo');
        $this->assertRefused(NotFound::class, fn () => $this->files()->read($this->ada, '../cleo/mine.txt'));
    }

    public function test_names_with_percent_sequences_can_be_opened_again(): void
    {
        foreach (['report%2e2026.txt', 'a%2Fb.txt', 'c%5cd.txt', 'e%00f.txt'] as $name) {
            $this->files()->write($this->ada, '', $name, 'x');
            $this->assertSame('x', stream_get_contents($this->files()->read($this->ada, $name)));
            $renamed = $this->files()->rename($this->ada, $name, 'renamed-'.$name);
            $this->files()->delete($this->ada, $renamed->name);
        }

        $this->assertSame([], $this->files()->list($this->ada));
    }

    public function test_the_upload_limit_applies(): void
    {
        config(['nexusdav.files.max_upload_mb' => 1]);

        $this->assertRefused(InvalidItem::class, fn () => $this->files()->write($this->ada, '', 'big.bin', 'x', 2 * 1048576));

        $refused = $this->assertRefused(InvalidItem::class, fn () => $this->files()->write($this->ada, '', 'big.bin', str_repeat('x', 1048577)));
        $this->assertFileDoesNotExist($this->root.'/ada/big.bin');
        $this->assertNotSame('', $refused->getMessage());

        $this->files()->write($this->ada, '', 'fits.bin', str_repeat('x', 1048576));
        $this->assertFileExists($this->root.'/ada/fits.bin');
        $this->assertNull(app(FileStorage::class)->uploadLimit());
    }

    public function test_a_locked_path_is_refused(): void
    {
        $this->files()->createFolder($this->ada, '', 'Shared');
        $this->files()->write($this->ada, 'Shared', 'doc.txt', 'v1');
        $this->files()->write($this->ada, '', 'free.txt', 'free');
        $this->files()->createFolder($this->ada, '', 'Elsewhere');
        $this->lock('files/ada/Shared/doc.txt', 0);

        $locked = $this->assertRefused(LockedItem::class, fn () => $this->files()->write($this->ada, 'Shared', 'doc.txt', 'v2'));
        $this->assertSame('Another app is editing this file.', $locked->title());
        $this->assertRefused(LockedItem::class, fn () => $this->files()->delete($this->ada, 'Shared/doc.txt'));
        $this->assertRefused(LockedItem::class, fn () => $this->files()->rename($this->ada, 'Shared/doc.txt', 'other.txt'));
        // A folder holding a locked file cannot go either.
        $this->assertRefused(LockedItem::class, fn () => $this->files()->delete($this->ada, 'Shared'));
        $this->assertRefused(LockedItem::class, fn () => $this->files()->move($this->ada, 'Shared', 'Elsewhere'));

        // A depth-infinity lock on a folder covers a new file in it.
        $this->lock('files/ada/Shared', 1);
        $this->assertRefused(LockedItem::class, fn () => $this->files()->write($this->ada, 'Shared', 'new.txt', 'x'));
        $this->assertRefused(LockedItem::class, fn () => $this->files()->move($this->ada, 'free.txt', 'Shared'));
        $this->assertSame('v1', file_get_contents($this->root.'/ada/Shared/doc.txt'));

        // An expired lock does not count.
        DB::table('locks')->update(['created' => time() - 3600, 'timeout' => 60]);
        $this->files()->write($this->ada, 'Shared', 'doc.txt', 'v2');
    }

    public function test_rename_move_and_delete_push_the_old_and_the_new_path(): void
    {
        $this->files()->createFolder($this->ada, '', 'A');
        $this->files()->createFolder($this->ada, '', 'B');
        $this->files()->write($this->ada, 'A', 'doc.txt', 'x');
        $a = $this->subscribe('/dav/files/ada/A/', 'ada', $this->token);
        $b = $this->subscribe('/dav/files/ada/B/', 'ada', $this->token);
        Queue::fake();

        $renamed = $this->files()->rename($this->ada, 'A/doc.txt', 'renamed.txt');
        $this->assertSame('A/renamed.txt', $renamed->path);
        $this->assertFileExists($this->root.'/ada/A/renamed.txt');
        $this->assertPushQueued($a->topic);
        $this->assertFalse(DB::table('push_outbox')->where('topic', $b->topic)->exists());

        DB::table('push_outbox')->delete();
        $moved = $this->files()->move($this->ada, 'A/renamed.txt', 'B');
        $this->assertSame('B/renamed.txt', $moved->path);
        $this->assertPushQueued($a->topic);
        $this->assertPushQueued($b->topic);

        DB::table('push_outbox')->delete();
        $this->files()->delete($this->ada, 'B/renamed.txt');
        $this->assertPushQueued($b->topic);
        $this->assertFileDoesNotExist($this->root.'/ada/B/renamed.txt');
        Queue::assertPushed(SendPushMessages::class);

        $this->assertRefused(InvalidItem::class, fn () => $this->files()->move($this->ada, 'A', 'A'));
        $this->files()->createFolder($this->ada, 'A', 'Inner');
        $this->assertRefused(InvalidItem::class, fn () => $this->files()->move($this->ada, 'A', 'A/Inner'));
        $this->assertRefused(InvalidItem::class, fn () => $this->files()->delete($this->ada, ''));
        $this->files()->write($this->ada, 'B', 'renamed.txt', 'y');
        $this->files()->write($this->ada, 'A', 'renamed.txt', 'z');
        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->move($this->ada, 'A/renamed.txt', 'B'));
        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->rename($this->ada, 'A/renamed.txt', 'Inner'));
    }

    public function test_copy_keeps_the_name_rules_and_does_not_replace(): void
    {
        $this->files()->createFolder($this->ada, '', 'A');
        $this->files()->createFolder($this->ada, 'A', 'Inner');
        $this->files()->write($this->ada, 'A', 'a.txt', 'from-a');
        $this->files()->createFolder($this->ada, '', 'B');
        $this->files()->write($this->ada, 'B', 'a.txt', 'already');

        $copied = $this->files()->copy($this->ada, 'A/Inner', 'B');
        $this->assertSame('B/Inner', $copied->path);
        $this->assertDirectoryExists($this->root.'/ada/A/Inner');

        $file = $this->files()->copy($this->ada, 'A/a.txt', '');
        $this->assertSame('a.txt', $file->path);
        $this->assertSame('from-a', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertSame('from-a', file_get_contents($this->root.'/ada/A/a.txt'));

        $taken = $this->assertRefused(AlreadyExists::class, fn () => $this->files()->copy($this->ada, 'A/a.txt', 'B'));
        $this->assertSame('A file or folder with this name already exists.', $taken->title());
        $this->assertSame('already', file_get_contents($this->root.'/ada/B/a.txt'));
        $this->assertRefused(AlreadyExists::class, fn () => $this->files()->copy($this->ada, 'A/a.txt', 'A'));

        $intoItself = $this->assertRefused(InvalidItem::class, fn () => $this->files()->copy($this->ada, 'A', 'A'));
        $this->assertSame('A folder cannot be copied into itself.', $intoItself->getMessage());
        $this->assertRefused(InvalidItem::class, fn () => $this->files()->copy($this->ada, 'A', 'A/Inner'));
        $this->assertDirectoryExists($this->root.'/ada/A/Inner');
    }

    public function test_a_copy_carries_dead_properties_and_skips_a_link(): void
    {
        $this->files()->createFolder($this->ada, '', 'Docs');
        $this->files()->write($this->ada, 'Docs', 'x.txt', 'ex');
        $this->files()->createFolder($this->ada, 'Docs', 'inner');
        $this->files()->write($this->ada, 'Docs/inner', 'y.txt', 'why');
        symlink(dirname($this->root).'/outside', $this->root.'/ada/Docs/link');
        $this->setProperty('Docs/', 'tag', 'folder');
        $this->setProperty('Docs/x.txt', 'color', 'red');
        $this->setProperty('Docs/inner/y.txt', 'color', 'blue');
        $this->files()->createFolder($this->ada, '', 'Dest');

        $this->files()->copy($this->ada, 'Docs', 'Dest');

        $this->assertSame('ex', file_get_contents($this->root.'/ada/Dest/Docs/x.txt'));
        $this->assertSame('why', file_get_contents($this->root.'/ada/Dest/Docs/inner/y.txt'));
        $this->assertFileDoesNotExist($this->root.'/ada/Dest/Docs/link');
        $this->assertSame('outside the homes', file_get_contents(dirname($this->root).'/outside/secret.txt'));
        $this->assertSame('folder', $this->property('Dest/Docs/', 'tag'));
        $this->assertSame('red', $this->property('Dest/Docs/x.txt', 'color'));
        $this->assertSame('blue', $this->property('Dest/Docs/inner/y.txt', 'color'));
        $this->assertSame('red', $this->property('Docs/x.txt', 'color'));
    }

    public function test_a_locked_source_can_be_copied_and_a_locked_target_cannot(): void
    {
        $this->files()->createFolder($this->ada, '', 'A');
        $this->files()->write($this->ada, 'A', 'a.txt', 'locked-source');
        $this->files()->createFolder($this->ada, '', 'B');
        $this->lock('files/ada/A/a.txt', 0);

        $copied = $this->files()->copy($this->ada, 'A/a.txt', 'B');
        $this->assertSame('B/a.txt', $copied->path);
        $this->assertSame('locked-source', file_get_contents($this->root.'/ada/B/a.txt'));

        $this->files()->write($this->ada, '', 'free.txt', 'free');
        $this->lock('files/ada/B', 1);
        $this->assertRefused(LockedItem::class, fn () => $this->files()->copy($this->ada, 'free.txt', 'B'));
        $this->assertFileDoesNotExist($this->root.'/ada/B/free.txt');

        $this->files()->createFolder($this->ada, '', 'C');
        $this->lock('files/ada/C/free.txt', 0);
        $this->assertRefused(LockedItem::class, fn () => $this->files()->copy($this->ada, 'free.txt', 'C'));
        $this->assertFileDoesNotExist($this->root.'/ada/C/free.txt');
    }

    public function test_a_copy_whose_properties_fail_removes_the_new_bytes(): void
    {
        $this->files()->write($this->ada, '', 'a.txt', 'aaa');
        $this->files()->createFolder($this->ada, '', 'B');
        $this->setProperty('a.txt', 'color', 'red');
        $this->refusePropertyWrites();

        $thrown = null;

        try {
            $this->files()->copy($this->ada, 'a.txt', 'B');
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('properties refused', $thrown->getMessage());
        $this->assertFileDoesNotExist($this->root.'/ada/B/a.txt');
        $this->assertSame('aaa', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertSame('red', $this->property('a.txt', 'color'));
    }

    public function test_a_copy_pushes_the_destination_once(): void
    {
        $this->files()->createFolder($this->ada, '', 'A');
        $this->files()->createFolder($this->ada, 'A', 'inner');
        $this->files()->write($this->ada, 'A', 'y.txt', 'y');
        $this->files()->write($this->ada, 'A/inner', 'x.txt', 'x');
        $this->files()->createFolder($this->ada, '', 'B');
        $home = $this->subscribe('/dav/files/ada/', 'ada', $this->token);
        $source = $this->subscribe('/dav/files/ada/A/', 'ada', $this->token);
        $destination = $this->subscribe('/dav/files/ada/B/', 'ada', $this->token);
        Queue::fake();
        DB::table('push_outbox')->delete();

        $this->files()->copy($this->ada, 'A/y.txt', 'B');
        $this->assertPushQueued($destination->topic);
        $this->assertPushQueued($home->topic);
        $this->assertFalse(DB::table('push_outbox')->where('topic', $source->topic)->exists());

        DB::table('push_outbox')->delete();
        $this->files()->copy($this->ada, 'A', 'B');
        $this->assertSame(2, DB::table('push_outbox')->count());
        $this->assertPushQueued($destination->topic);
        $this->assertPushQueued($home->topic);
        $this->assertFalse(DB::table('push_outbox')->where('topic', $source->topic)->exists());
        $this->assertFileExists($this->root.'/ada/B/A/inner/x.txt');
        $this->assertFileExists($this->root.'/ada/A/inner/x.txt');
    }

    public function test_files_off_hides_the_home(): void
    {
        config(['nexusdav.features.files' => false]);

        $this->assertRefused(NotFound::class, fn () => $this->files()->list($this->ada));
        $this->assertRefused(NotFound::class, fn () => $this->files()->write($this->ada, '', 'a.txt', 'x'));
        $this->assertRefused(NotFound::class, fn () => $this->files()->search($this->ada, 'a', 10, 1.0));
    }

    public function test_search_walks_the_whole_home_and_nothing_outside_it(): void
    {
        $this->files()->createFolder($this->ada, '', 'Reports');
        $this->files()->createFolder($this->ada, 'Reports', 'Ёлка 2026');
        $this->files()->write($this->ada, 'Reports/Ёлка 2026', 'Annual REPORT.pdf', 'x');
        $this->files()->write($this->ada, '', 'report draft.txt', 'x');
        $this->files()->write($this->ada, '', 'other.txt', 'x');
        symlink(dirname($this->root).'/outside', $this->root.'/ada/Reports/report-link');
        $this->files()->write($this->user('bob'), '', 'report of bob.txt', 'bob');

        $found = $this->files()->search($this->ada, 'report', 10, 5.0);
        $paths = array_map(fn ($entry) => $entry->path, $found['entries']);
        sort($paths);
        $this->assertTrue($found['complete']);
        $this->assertSame(['Reports', 'Reports/Ёлка 2026/Annual REPORT.pdf', 'report draft.txt'], $paths);

        // Every word must be in the name, in any case; NFD typing finds the NFC name.
        $this->assertSame(['Reports/Ёлка 2026'], array_map(fn ($entry) => $entry->path, $this->files()->search($this->ada, Normalizer::normalize('ёлка', Normalizer::FORM_D).' 2026', 10, 5.0)['entries']));
        $this->assertSame(['report draft.txt'], array_map(fn ($entry) => $entry->path, $this->files()->search($this->ada, 'DRAFT report', 10, 5.0)['entries']));
        $this->assertSame(['entries' => [], 'complete' => true], $this->files()->search($this->ada, '   ', 10, 5.0));

        $limited = $this->files()->search($this->ada, 'report', 2, 5.0);
        $this->assertCount(2, $limited['entries']);
        $this->assertFalse($limited['complete']);
    }

    private function files(): FileStore
    {
        return app(FileStore::class);
    }

    private function lock(string $uri, int $depth): void
    {
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => $depth, 'uri' => $uri]);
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

        if (preg_match('#<x\d+:'.$name.' xmlns:x\d+="urn:test">([^<]*)</x\d+:'.$name.'>#', $response, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private function refusePropertyWrites(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION refuse_property_write() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION 'properties refused'; END; $$ LANGUAGE plpgsql");
            DB::unprepared('CREATE TRIGGER refuse_property_write BEFORE INSERT OR UPDATE ON propertystorage FOR EACH ROW EXECUTE FUNCTION refuse_property_write()');

            return;
        }

        DB::unprepared("CREATE TRIGGER refuse_property_insert BEFORE INSERT ON propertystorage BEGIN SELECT RAISE(ABORT, 'properties refused'); END");
        DB::unprepared("CREATE TRIGGER refuse_property_update BEFORE UPDATE ON propertystorage BEGIN SELECT RAISE(ABORT, 'properties refused'); END");
    }
}
