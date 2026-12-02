<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Filament\Widgets\FilesStorageWidget;
use App\Models\User;
use App\Services\Dav\DiskSpace;
use App\Services\Dav\FileStorage;
use App\Services\Portal\CollectionRef;
use App\Services\SettingsService;
use App\Services\SettingsTransfer;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 76: a write that would leave less than the free space to keep is
 * refused with 507 and leaves nothing behind.
 */
class FreeSpaceTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const KEEP = 1024 * 1024 * 1024;

    private string $root;

    private User $ada;

    private string $token;

    /**
     * The volume's free space before any file is written; what the test
     * writes under the root is taken from it.
     */
    private int $space = self::KEEP * 4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-free-space-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        config(['nexusdav.env_set' => [], 'nexusdav.files.path' => $this->root, 'nexusdav.features.files' => true]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);

        $test = $this;
        $this->app->instance(DiskSpace::class, new class($test) extends DiskSpace
        {
            public function __construct(private FreeSpaceTest $test) {}

            public function free(string $path): ?int
            {
                return $this->test->free();
            }
        });

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        app(FileStorage::class)->ensureHome('ada');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function free(): int
    {
        $used = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $used += $file->isFile() ? $file->getSize() : 0;
        }

        return $this->space - $used;
    }

    public function test_the_setting_has_its_variable_default_label_and_lock(): void
    {
        $definition = SettingsService::DEFINITIONS['files_min_free_mb'];
        $this->assertSame(['NEXUSDAV_FILES_MIN_FREE_MB', 1024, 0], [$definition['env'], $definition['default'], $definition['min']]);
        $this->assertSame(1024, config('nexusdav.files.min_free_mb'));
        $this->assertSame('Keep this much free space', app(SettingsTransfer::class)->label('files_min_free_mb'));

        config(['nexusdav.env_set' => ['NEXUSDAV_FILES_MIN_FREE_MB']]);
        $this->assertTrue(app(SettingsService::class)->isLocked('files_min_free_mb'));
    }

    public function test_a_dav_put_that_would_pass_the_limit_answers_507_and_leaves_nothing(): void
    {
        $this->space = self::KEEP + 100;

        // The length is not known before the body is written: refused after it.
        $this->putFile('big.bin', str_repeat('a', 200))->assertStatus(507);
        $this->putFile('known.bin', str_repeat('a', 200), true)->assertStatus(507);
        $this->assertFileDoesNotExist($this->root.'/ada/big.bin');
        $this->assertSame([], $this->leftovers());

        $this->putFile('small.bin', str_repeat('a', 50))->assertCreated();

        // 0 turns the check off.
        app(SettingsService::class)->save(['files_min_free_mb' => 0]);
        $this->putFile('big.bin', str_repeat('a', 200))->assertCreated();
    }

    public function test_a_chunked_upload_is_refused_at_its_start_or_at_the_chunk_that_passes_the_limit(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
        $this->space = self::KEEP + 1000;

        $this->postJson('/files/uploads', ['name' => 'big.bin', 'size' => 2000])
            ->assertStatus(507)
            ->assertJsonPath('message', 'This could not be saved. There is not enough free space on the server.');

        $id = (string) $this->postJson('/files/uploads', ['name' => 'grow.bin', 'size' => 900])->assertCreated()->json('id');
        $this->space -= 500;
        $this->chunk($id, 0, str_repeat('a', 600))->assertStatus(507);

        $this->assertFileDoesNotExist($this->root.'/ada/grow.bin');
        $this->assertSame([], $this->leftovers());

        $this->space = self::KEEP * 2;
        $id = (string) $this->postJson('/files/uploads', ['name' => 'fits.bin', 'size' => 900])->assertCreated()->json('id');
        $this->chunk($id, 0, str_repeat('a', 900))->assertOk()->assertJson(['done' => true]);
    }

    public function test_an_import_is_refused_below_the_limit(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
        $this->space = self::KEEP + 10;
        $calendar = $this->calendarId($this->ada);
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//EN\r\nBEGIN:VEVENT\r\nUID:i\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T143000Z\r\nSUMMARY:Imported\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        Livewire::test(Calendar::class)
            ->mountAction('importCollection', ['type' => CollectionRef::CALENDAR, 'id' => $calendar])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('a.ics', $ics), 'existing' => 'skip'])
            ->callMountedAction()
            ->assertNotified(Notification::make()->danger()->title('This could not be saved.')->body('There is not enough free space on the server.'));

        $this->assertSame(0, DB::table('calendarobjects')->where('calendarid', $calendar)->count());
    }

    public function test_the_dashboard_warns_below_twice_the_space_to_keep(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]));

        $this->space = self::KEEP * 3;
        Livewire::test(FilesStorageWidget::class)->assertDontSee('Free space is low');

        $this->space = self::KEEP * 2 - 1;
        Livewire::test(FilesStorageWidget::class)->assertSee('Free space is low: uploads and imports are refused below 1 GB.');
    }

    private function putFile(string $name, string $body, bool $withLength = false): TestResponse
    {
        $server = ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('ada:'.$this->token)];

        if ($withLength) {
            $server['CONTENT_LENGTH'] = (string) strlen($body);
        }

        return $this->call('PUT', '/dav/files/ada/'.$name, [], [], [], $server, $body);
    }

    private function chunk(string $id, int $offset, string $data): TestResponse
    {
        return $this->call('PUT', '/files/uploads/'.$id.'?offset='.$offset, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $data);
    }

    /**
     * @return list<string>
     */
    private function leftovers(): array
    {
        $uploads = $this->root.'/'.FileStorage::UPLOADS;

        return is_dir($uploads) ? array_values(array_diff(scandir($uploads) ?: [], ['.', '..'])) : [];
    }
}
