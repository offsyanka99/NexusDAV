<?php

namespace Tests\Feature;

use App\Exceptions\FilesUnavailableException;
use App\Filament\Portal\Files;
use App\Filament\Portal\FilesTrash;
use App\Filament\Widgets\FilesStorageWidget;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\BackupRestorer;
use App\Services\Dav\FileStorage;
use App\Services\FactoryReset;
use App\Services\FilesVolume;
use App\Services\FileUsage;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\FileStore;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\BackupTask;
use App\Services\Scheduling\Tasks\CountFileStorageTask;
use App\Services\Scheduling\Tasks\EmptyTrashTask;
use App\Services\SettingsService;
use App\Services\UserService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\PushHelpers;
use Tests\TestCase;

/**
 * M34 (PR 141): the files volume is checked against the id the data folder
 * keeps, and Files is unavailable while the volume is not mounted or
 * belongs to another server.
 */
class FilesVolumeTest extends TestCase
{
    use PushHelpers, RefreshDatabase;

    private string $root;

    private string $data;

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = (string) config('nexusdav.files.path');
        $this->data = (string) config('nexusdav.data_path');
        config(['nexusdav.env_set' => [], 'nexusdav.features.files' => true]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);

        $this->ada = $this->user('ada');
        $this->token = $this->token($this->ada);
    }

    public function test_a_new_volume_is_marked_and_the_data_folder_remembers_it(): void
    {
        $this->assertFileDoesNotExist($this->root.'/'.FilesVolume::MARKER);

        $this->assertTrue($this->volume()->available());
        $this->assertNull($this->volume()->problem());

        $marker = (string) file_get_contents($this->root.'/'.FilesVolume::MARKER);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\n$/', $marker);
        $this->assertSame($marker, file_get_contents($this->data.'/'.FilesVolume::ID_FILE));
        $this->assertSame(0600, fileperms($this->root.'/'.FilesVolume::MARKER) & 0777);
        $this->assertSame(0600, fileperms($this->data.'/'.FilesVolume::ID_FILE) & 0777);
    }

    public function test_a_marked_volume_is_taken_over_by_a_new_data_folder(): void
    {
        mkdir($this->root, 0775, true);
        file_put_contents($this->root.'/'.FilesVolume::MARKER, str_repeat('ab', 16)."\n");

        $this->assertTrue($this->volume()->available());
        $this->assertSame(str_repeat('ab', 16)."\n", file_get_contents($this->data.'/'.FilesVolume::ID_FILE));
    }

    public function test_files_answers_503_while_the_volume_is_not_mounted_and_the_rest_works(): void
    {
        $this->assertTrue($this->volume()->available());
        unlink($this->root.'/'.FilesVolume::MARKER);

        $response = $this->dav('PROPFIND', '/dav/files/ada/', 'ada', $this->token, ['Depth' => '1']);

        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '60');
        $this->dav('PUT', '/dav/files/ada/a.txt', 'ada', $this->token, [], 'a')->assertStatus(503)->assertHeader('Retry-After', '60');
        $this->dav('GET', '/dav/files/ada/a.txt', 'ada', $this->token)->assertStatus(503);
        $this->dav('MOVE', '/dav/files/ada/a.txt', 'ada', $this->token, ['Destination' => '/dav/files/ada/b.txt'])->assertStatus(503);
        $this->assertDirectoryDoesNotExist($this->root.'/ada');
        $this->dav('PROPFIND', '/dav/calendars/ada/', 'ada', $this->token, ['Depth' => '1'])->assertStatus(207);
        $this->assertStringContainsString('does not hold the files of this server', (string) $this->volume()->problem());
        $this->assertStringContainsString($this->data.'/'.FilesVolume::ID_FILE, (string) $this->volume()->problem());
    }

    public function test_the_volume_of_another_server_is_refused(): void
    {
        $this->assertTrue($this->volume()->available());
        file_put_contents($this->root.'/'.FilesVolume::MARKER, str_repeat('cd', 16)."\n");

        $this->dav('PROPFIND', '/dav/files/ada/', 'ada', $this->token, ['Depth' => '1'])->assertStatus(503);
        $this->assertStringContainsString('holds the files of another NexusDAV server', (string) $this->volume()->problem());
    }

    public function test_the_start_fails_with_files_on_and_only_warns_with_files_off(): void
    {
        $this->unmount();

        $this->artisan('nexusdav:files-check')->expectsOutputToContain('does not hold the files of this server')->assertFailed();
        $this->artisan('nexusdav:prepare')->assertFailed();

        config(['nexusdav.features.files' => false]);

        $this->artisan('nexusdav:files-check')->expectsOutputToContain('does not hold the files of this server')->assertSuccessful();
    }

    public function test_the_portal_says_the_files_are_unavailable(): void
    {
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
        app(FileStore::class)->write($this->ada, '', 'hello.txt', 'hello');
        $this->unmount();

        Livewire::test(Files::class)->assertSeeHtml('data-files-unavailable')->assertSee('The file storage is not available');
        Livewire::test(FilesTrash::class)->assertSeeHtml('data-files-unavailable');
        $this->get('/files/download?path=hello.txt')->assertStatus(503)->assertHeader('Retry-After', '60');
        $this->postJson('/files/uploads', ['folder' => '', 'name' => 'new.txt', 'size' => 3])->assertStatus(503)->assertHeader('Retry-After', '60');

        try {
            app(FileStore::class)->list($this->ada);
            $this->fail('The list was not refused.');
        } catch (InvalidItem $exception) {
            $this->assertSame(FileStore::UNAVAILABLE, $exception->getMessage());
        }
    }

    public function test_the_scheduled_tasks_skip_the_files(): void
    {
        $this->unmount();
        config(['nexusdav.backup.path' => $this->data.'/backups', 'nexusdav.backup.files' => true]);
        $runner = app(ScheduledTaskRunner::class);

        $count = $runner->runNow(new CountFileStorageTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $this->assertSame(ScheduledTaskRun::WARNING, $count->status);
        $this->assertSame('Skipped: the file storage is not available.', $count->summaryText());

        $trash = (new EmptyTrashTask)->run();
        $this->assertSame(ScheduledTaskRun::WARNING, $trash->status);
        $this->assertSame(0, $trash->parameters['count']);

        $backup = $runner->runNow(new BackupTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $this->assertSame(ScheduledTaskRun::WARNING, $backup->status);
        $this->assertSame('No backup: the file storage is not available.', $backup->summaryText());
        $this->assertSame([], glob($this->data.'/backups/*') ?: []);

        $this->assertNull(app(FileUsage::class)->scanUser($this->ada));
    }

    public function test_a_restore_a_factory_reset_and_a_user_deletion_are_refused(): void
    {
        $admin = app(UserService::class)->create(['username' => 'root', 'display_name' => 'Root', 'email' => 'root@example.com', 'password' => 'root-password-123', 'is_admin' => true]);
        $this->unmount();

        try {
            app(BackupRestorer::class)->restore($this->data.'/missing.tar.gz');
            $this->fail('The restore was not refused.');
        } catch (BackupFailed $exception) {
            $this->assertSame(BackupFailed::FILES_UNAVAILABLE, $exception->getMessage());
        }

        $this->assertRefusedWhileUnavailable(fn () => app(FactoryReset::class)->run($admin, 'keep'));
        $this->assertRefusedWhileUnavailable(fn () => app(UserService::class)->delete($this->ada));
        $this->assertNotNull(User::query()->find($this->ada->id));
    }

    public function test_the_dashboard_says_the_volume_is_unavailable(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(app(UserService::class)->create(['username' => 'root', 'display_name' => 'Root', 'email' => 'root@example.com', 'password' => 'root-password-123', 'is_admin' => true]));

        Livewire::test(FilesStorageWidget::class)->assertDontSee('its volume is not mounted');

        $this->unmount();

        Livewire::test(FilesStorageWidget::class)->assertSee('The file storage is not available: its volume is not mounted, or holds the files of another server. Files answers 503 until it is back.');
    }

    private function assertRefusedWhileUnavailable(callable $call): void
    {
        try {
            $call();
            $this->fail('The call was not refused.');
        } catch (FilesUnavailableException $exception) {
            $this->assertSame(FilesUnavailableException::MESSAGE, $exception->getMessage());
        }
    }

    private function unmount(): void
    {
        $this->assertTrue($this->volume()->available());
        (new FileStorage)->deleteTree($this->root);
        mkdir($this->root);
    }

    private function volume(): FilesVolume
    {
        return app(FilesVolume::class);
    }
}
