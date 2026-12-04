<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\ChunkedUploads;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Sabre\DAV\Exception\InsufficientStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 61: large uploads from the Files page in chunks.
 */
class PortalChunkedUploadsTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-portal-chunks-'.bin2hex(random_bytes(6));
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
        app(FileStorage::class)->ensureHome('ada');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_a_file_larger_than_one_chunk_arrives_intact_and_pushes(): void
    {
        mkdir($this->root.'/ada/Videos');
        $topic = $this->subscribe('/dav/files/ada/Videos/', 'ada', $this->token)->topic;
        Queue::fake();
        $data = random_bytes(300000);
        $name = "Cafe\u{0301}.bin";

        $start = $this->postJson('/files/uploads', ['folder' => 'Videos', 'name' => $name, 'size' => strlen($data)])->assertCreated();
        $id = (string) $start->json('id');
        $this->assertGreaterThan(0, $start->json('chunk'));

        $this->chunk($id, 0, substr($data, 0, 100000))->assertOk()->assertJson(['received' => 100000, 'done' => false]);
        $this->assertFileDoesNotExist($this->root.'/ada/Videos/Café.bin', 'Nothing is in the folder before the last chunk.');
        $this->getJson('/files/uploads/'.$id)->assertOk()->assertJson(['received' => 100000]);
        $this->chunk($id, 100000, substr($data, 100000, 100000))->assertOk();
        $this->chunk($id, 200000, substr($data, 200000))->assertOk()->assertJson(['received' => 300000, 'done' => true]);

        $this->assertSame(sha1($data), sha1($this->body($this->dav('GET', '/dav/files/ada/Videos/'.rawurlencode("Caf\u{00E9}.bin"), 'ada', $this->token)->assertOk())));
        $this->assertPushQueued($topic);
        $this->assertSame([], $this->leftovers());
        $this->getJson('/files/uploads/'.$id)->assertNotFound();

        // An empty file is one empty chunk.
        $empty = (string) $this->postJson('/files/uploads', ['folder' => '', 'name' => 'empty.txt', 'size' => 0])->json('id');
        $this->chunk($empty, 0, '')->assertOk()->assertJson(['done' => true]);
        $this->assertSame('', file_get_contents($this->root.'/ada/empty.txt'));
    }

    public function test_over_the_limit_is_refused_at_the_first_chunk_that_passes_it(): void
    {
        config(['nexusdav.files.max_upload_mb' => 1]);

        $this->postJson('/files/uploads', ['name' => 'big.bin', 'size' => 1048577])
            ->assertStatus(413)
            ->assertJsonPath('message', 'This could not be saved. The file is larger than the maximum upload size of 1 MB.');

        $id = (string) $this->postJson('/files/uploads', ['name' => 'big.bin', 'size' => 1048576])->assertCreated()->json('id');
        $this->chunk($id, 0, str_repeat('a', 600000))->assertOk();
        $this->chunk($id, 600000, str_repeat('b', 600000))->assertStatus(413);

        $this->assertFileDoesNotExist($this->root.'/ada/big.bin');
        $this->assertSame([], $this->leftovers(), 'A refused upload is removed at once.');
        $this->getJson('/files/uploads/'.$id)->assertNotFound();

        // More than it announced, within the limit.
        $small = (string) $this->postJson('/files/uploads', ['name' => 'small.bin', 'size' => 10])->json('id');
        $this->chunk($small, 0, str_repeat('c', 11))->assertStatus(422)->assertJsonPath('message', 'This could not be saved. The upload is larger than the size it announced.');
        $this->assertSame([], $this->leftovers());
    }

    public function test_cancel_leaves_nothing(): void
    {
        $id = (string) $this->postJson('/files/uploads', ['name' => 'movie.mkv', 'size' => 200])->json('id');
        $this->chunk($id, 0, str_repeat('x', 100))->assertOk();

        $this->deleteJson('/files/uploads/'.$id)->assertOk();

        $this->assertSame([], $this->leftovers());
        $this->assertFileDoesNotExist($this->root.'/ada/movie.mkv');
        $this->chunk($id, 100, str_repeat('x', 100))->assertNotFound();

        // An upload left unfinished goes with the stale uploads, a day after its last chunk.
        $old = (string) $this->postJson('/files/uploads', ['name' => 'old.mkv', 'size' => 200])->json('id');
        $this->chunk($old, 0, str_repeat('x', 100))->assertOk();

        foreach ($this->leftovers() as $path) {
            touch($path, time() - 2 * 86400);
        }

        $fresh = (string) $this->postJson('/files/uploads', ['name' => 'new.mkv', 'size' => 200])->json('id');
        $this->getJson('/files/uploads/'.$old)->assertNotFound();
        $this->getJson('/files/uploads/'.$fresh)->assertOk();
        $this->assertCount(2, $this->leftovers());
    }

    public function test_another_users_upload_is_refused(): void
    {
        $bob = $this->portalUser('bob');
        app(FileStorage::class)->ensureHome('bob');
        $id = app(ChunkedUploads::class)->start($bob, '', 'bob.txt', 4, false)['id'];

        $this->chunk($id, 0, 'evil')->assertNotFound();
        $this->getJson('/files/uploads/'.$id)->assertNotFound();
        $this->deleteJson('/files/uploads/'.$id)->assertNotFound();
        $this->getJson('/files/uploads/not-an-id')->assertNotFound();
        $this->getJson('/files/uploads/..%2F..%2Fada')->assertNotFound();
        $this->assertCount(2, $this->leftovers(), "Bob's upload and its record are untouched.");

        // A folder outside the user's home is not a target.
        $this->postJson('/files/uploads', ['folder' => '../bob', 'name' => 'x.txt', 'size' => 1])->assertNotFound();
    }

    public function test_resuming_after_a_failed_chunk(): void
    {
        $data = random_bytes(3000);
        $id = (string) $this->postJson('/files/uploads', ['name' => 'resume.bin', 'size' => 3000])->json('id');
        $this->chunk($id, 0, substr($data, 0, 1000))->assertOk();

        // The next chunk was lost: one past it is refused with what the server holds.
        $this->chunk($id, 2000, substr($data, 2000))->assertStatus(409)->assertJson(['code' => 'offset', 'received' => 1000]);

        // A chunk that arrived in part is sent again from its offset and replaces the part.
        $this->chunk($id, 1000, substr($data, 1000, 400))->assertOk()->assertJson(['received' => 1400]);
        $this->chunk($id, 1000, substr($data, 1000, 1000))->assertOk()->assertJson(['received' => 2000]);
        $this->chunk($id, 2000, substr($data, 2000))->assertOk()->assertJson(['done' => true]);

        $this->assertSame($data, file_get_contents($this->root.'/ada/resume.bin'));
    }

    public function test_an_existing_name_a_lock_and_a_full_disk(): void
    {
        file_put_contents($this->root.'/ada/report.pdf', 'old');

        $this->postJson('/files/uploads', ['name' => 'report.pdf', 'size' => 3])->assertStatus(409)->assertJsonPath('code', 'exists');
        $id = (string) $this->postJson('/files/uploads', ['name' => 'report.pdf', 'size' => 3, 'replace' => true])->assertCreated()->json('id');

        // Locked by a client after the start: the last chunk is refused and nothing is replaced.
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/report.pdf']);
        $this->chunk($id, 0, 'new')->assertStatus(423);
        $this->assertSame('old', file_get_contents($this->root.'/ada/report.pdf'));
        $this->assertSame([], $this->leftovers());
        $this->postJson('/files/uploads', ['name' => 'report.pdf', 'size' => 3, 'replace' => true])->assertStatus(423);

        $this->postJson('/files/uploads', ['name' => 'a/b', 'size' => 1])->assertStatus(422);
        $this->postJson('/files/uploads', ['name' => 'x.txt', 'size' => 'many'])->assertStatus(422);

        $this->app->instance(FileStorage::class, new class extends FileStorage
        {
            public function appendChunk(string $path, int $offset, mixed $data, int $max): int
            {
                throw new InsufficientStorage('There is not enough free space on the server.');
            }
        });
        $full = (string) $this->postJson('/files/uploads', ['name' => 'full.bin', 'size' => 3])->json('id');
        $this->chunk($full, 0, 'abc')->assertStatus(507)->assertJsonPath('message', 'This could not be saved. There is not enough free space on the server.');
        $this->assertSame([], $this->leftovers());
    }

    public function test_the_tenth_chunk_notices_a_name_taken_meanwhile_and_replace_finishes_it(): void
    {
        $id = (string) $this->postJson('/files/uploads', ['name' => 'movie.bin', 'size' => 10])->json('id');

        for ($i = 0; $i < 4; $i++) {
            $this->chunk($id, $i, 'a')->assertOk()->assertJson(['done' => false]);
        }

        file_put_contents($this->root.'/ada/movie.bin', 'taken');

        // A chunk before the tenth still lands after another client takes the name.
        $this->chunk($id, 4, 'a')->assertOk()->assertJson(['received' => 5, 'done' => false]);

        for ($i = 5; $i < 9; $i++) {
            $this->chunk($id, $i, 'a')->assertOk()->assertJson(['done' => false]);
        }

        // Sending an accepted chunk again does not count as the next one.
        $this->chunk($id, 8, 'a')->assertOk()->assertJson(['received' => 9, 'done' => false]);
        $this->chunk($id, 50, 'b')->assertStatus(409)->assertJson(['code' => 'offset', 'received' => 9]);

        $this->chunk($id, 9, 'b')->assertStatus(409)->assertJsonPath('code', 'exists');
        $this->assertSame('taken', file_get_contents($this->root.'/ada/movie.bin'));
        $this->assertCount(2, $this->leftovers());
        $this->getJson('/files/uploads/'.$id)->assertOk()->assertJson(['received' => 9]);

        $this->chunk($id, 9, 'b', true)->assertOk()->assertJson(['done' => true]);
        $this->assertSame(str_repeat('a', 9).'b', file_get_contents($this->root.'/ada/movie.bin'));
        $this->assertSame([], $this->leftovers());
    }

    public function test_a_short_upload_keeps_its_partial_when_the_name_is_taken_as_it_finishes(): void
    {
        $id = (string) $this->postJson('/files/uploads', ['name' => 'note.txt', 'size' => 3])->json('id');
        $this->chunk($id, 0, 'a')->assertOk();
        $this->chunk($id, 1, 'b')->assertOk();
        file_put_contents($this->root.'/ada/note.txt', 'taken');

        $this->chunk($id, 2, 'c')->assertStatus(409)->assertJsonPath('code', 'exists');
        $this->assertSame('taken', file_get_contents($this->root.'/ada/note.txt'));
        $this->assertCount(2, $this->leftovers());
        $this->getJson('/files/uploads/'.$id)->assertOk()->assertJson(['received' => 3]);

        $this->chunk($id, 2, 'c', true)->assertOk()->assertJson(['done' => true]);
        $this->assertSame('abc', file_get_contents($this->root.'/ada/note.txt'));
        $this->assertSame([], $this->leftovers());
    }

    public function test_a_lock_on_the_tenth_chunk_removes_the_upload(): void
    {
        $id = (string) $this->postJson('/files/uploads', ['name' => 'movie.bin', 'size' => 10])->json('id');

        for ($i = 0; $i < 9; $i++) {
            $this->chunk($id, $i, 'a')->assertOk();
        }

        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/movie.bin']);

        $this->chunk($id, 9, 'b')->assertStatus(423);
        $this->assertSame([], $this->leftovers());
        $this->getJson('/files/uploads/'.$id)->assertNotFound();
        $this->assertFileDoesNotExist($this->root.'/ada/movie.bin');
    }

    public function test_the_page_holds_the_uploader_and_reports_finished_uploads(): void
    {
        $this->get('/files')->assertOk()->assertSee('nexusdavFileUploads', false)->assertSee('__UPLOAD__', false)
            ->assertSee('nexusdav.portal.uploads', false)
            ->assertSee('\u0022user\u0022:'.$this->ada->getKey(), false)
            ->assertSee('\u0022chunk\u0022:', false)
            ->assertSee('data-upload-list', false)->assertSee('max-h-64', false)->assertSee('data-upload-summary', false);

        Livewire::test(Files::class)
            ->call('uploadsFinished', 2, 1)
            ->assertNotified('2 files uploaded');
        Livewire::test(Files::class)
            ->call('uploadsFinished', 0, 1)
            ->assertNotNotified();

        app(SettingsService::class)->save(['files' => false]);
        $this->postJson('/files/uploads', ['name' => 'x.txt', 'size' => 1])->assertNotFound();
    }

    private function chunk(string $id, int $offset, string $data, bool $replace = false): TestResponse
    {
        $query = 'offset='.$offset.($replace ? '&replace=1' : '');

        return $this->call('PUT', '/files/uploads/'.$id.'?'.$query, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $data);
    }

    /**
     * @return list<string>
     */
    private function leftovers(): array
    {
        return glob($this->root.'/'.FileStorage::UPLOADS.'/upload-chunked-*') ?: [];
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
