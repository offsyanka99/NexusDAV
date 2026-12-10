<?php

namespace Tests\Feature;

use App\Filament\Pages\Backups as BackupsPage;
use App\Models\CalendarInstance;
use App\Models\CalendarLink;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\BackupRestorer;
use App\Services\Backup\Backups;
use App\Services\Backup\BackupWriter;
use App\Services\Backup\TarReader;
use App\Services\Backup\TarWriter;
use App\Services\FilesVolume;
use App\Services\Portal\CalendarLinks;
use App\Services\ResetFlag;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\Scheduling\Tasks\BackupTask;
use App\Services\SettingsService;
use App\Services\UserService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Automatic backups: the Back up the server task, the archive, the restore
 * command and the Backups page.
 */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    private string $backups;

    private User $admin;

    private User $ada;

    private string $adaToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/nexusdav-backup-test-'.bin2hex(random_bytes(6));
        $this->root = $this->base.'/files';
        $this->backups = $this->base.'/backups';
        config([
            'nexusdav.files.path' => $this->root,
            'nexusdav.backup.path' => $this->backups,
            'nexusdav.backup.files' => false,
            'nexusdav.features.files' => true,
            'nexusdav.features.calendar_links' => true,
        ]);
        $this->beforeApplicationDestroyed(function (): void {
            if (is_dir($this->base)) {
                File::deleteDirectory($this->base);
            }
        });

        $users = app(UserService::class);
        $this->admin = $users->create(['username' => 'root', 'display_name' => 'Root', 'email' => 'root@example.com', 'is_admin' => true, 'password' => 'correct-horse-battery']);
        $this->ada = $users->create(['username' => 'ada', 'display_name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $this->adaToken = app(AppPasswordService::class)->issue($this->ada, 'phone')['token'];
    }

    public function test_every_table_is_backed_up_or_skipped_on_purpose(): void
    {
        $tables = array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $table): bool => ! str_starts_with($table, 'sqlite_'),
        ));
        sort($tables);
        $listed = [...Backups::TABLES, ...Backups::SKIPPED];
        sort($listed);

        $this->assertSame($tables, $listed);

        foreach (Backups::TABLES as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'id'), $table.' has no id column');
        }
    }

    public function test_the_task_is_on_by_default_and_ends_before_the_queue_hands_the_job_out_again(): void
    {
        $task = ScheduledTasks::find('backup');

        $this->assertInstanceOf(BackupTask::class, $task);
        $this->assertSame('0 3 * * *', app(ScheduledTaskRunner::class)->expression($task));
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $task->timeout());
    }

    public function test_the_task_writes_an_archive_and_keeps_the_newest(): void
    {
        app(SettingsService::class)->save(['backup_keep' => 2]);
        File::ensureDirectoryExists($this->backups);

        foreach (['nexusdav-backup-20200101-000000.tar.gz', 'nexusdav-backup-20200102-000000.tar.gz', 'nexusdav-backup-20200103-000000.tar.gz'] as $old) {
            file_put_contents($this->backups.'/'.$old, 'old');
        }

        file_put_contents($this->backups.'/nexusdav-backup-20200101-000000.tar.gz.part', 'stale');
        touch($this->backups.'/nexusdav-backup-20200101-000000.tar.gz.part', time() - 2 * 86400);
        file_put_contents($this->backups.'/nexusdav-backup-20200104-000000.tar.gz.part', 'running');
        file_put_contents($this->backups.'/notes.txt', 'mine');
        $logged = $this->captureLog();

        $run = app(ScheduledTaskRunner::class)->runNow(new BackupTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame(ScheduledTaskRun::OK, $run->status);
        $this->assertMatchesRegularExpression('/^Backup of \d+(\.\d)? KB written\. Older backups deleted: 2\.$/', (string) $run->summaryText());

        $archives = app(Backups::class)->all();
        $this->assertCount(2, $archives);
        $this->assertMatchesRegularExpression(Backups::PATTERN, $archives[0]['name']);
        $this->assertNotSame('nexusdav-backup-20200103-000000.tar.gz', $archives[0]['name']);
        $this->assertSame('nexusdav-backup-20200103-000000.tar.gz', $archives[1]['name']);
        $this->assertFileDoesNotExist($this->backups.'/nexusdav-backup-20200101-000000.tar.gz.part');
        $this->assertFileExists($this->backups.'/nexusdav-backup-20200104-000000.tar.gz.part');
        $this->assertFileExists($this->backups.'/notes.txt');
        $this->assertSame([], glob($this->backups.'/.work-*'));
        $this->assertSame(0700, fileperms($this->backups) & 0777);
        $this->assertSame(0600, fileperms($this->backups.'/'.$archives[0]['name']) & 0777);

        $manifest = app(BackupRestorer::class)->inspect($this->backups.'/'.$archives[0]['name']);
        $this->assertSame(DB::connection()->getDriverName(), $manifest['driver']);
        $this->assertFalse($manifest['files']);
        $this->assertTrue(app(BackupRestorer::class)->keyMatches($manifest));
        $this->assertSame(Backups::TABLES, array_keys($manifest['tables']));
        $this->assertSame(2, $manifest['tables']['users']['rows']);
        $this->assertSame(1, $manifest['tables']['app_passwords']['rows']);
        $this->assertContains('2026_10_28_000000_create_dav_tables', $manifest['migrations']);

        $this->assertCount(1, $logged->lines);
        $this->assertSame(['archive', 'bytes', 'rows', 'files', 'files_skipped'], array_keys($logged->lines[0]));
    }

    public function test_a_volume_without_free_space_gives_a_warning_and_no_archive(): void
    {
        config(['nexusdav.files.min_free_mb' => PHP_INT_MAX >> 21]);

        $run = app(ScheduledTaskRunner::class)->runNow(new BackupTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame(ScheduledTaskRun::WARNING, $run->status);
        $this->assertSame('No backup: the volume has too little free space.', $run->summaryText());
        $this->assertSame([], app(Backups::class)->all());
        $this->assertSame([], glob($this->backups.'/{.work-*,*.part}', GLOB_BRACE));
    }

    public function test_a_restore_brings_back_the_rows_the_files_and_the_encrypted_values(): void
    {
        config(['nexusdav.backup.files' => true]);
        $event = $this->event('meet', 'Café ☕ meeting');
        $this->dav('PUT', '/dav/calendars/ada/default/meet.ics', ['Content-Type' => 'text/calendar'], $event)->assertCreated();
        $this->dav('PUT', '/dav/addressbooks/ada/default/card.vcf', ['Content-Type' => 'text/vcard'], "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:card\r\nFN:Zoë\r\nEND:VCARD\r\n")->assertCreated();
        $this->dav('MKCOL', '/dav/files/ada/Docs/')->assertCreated();
        $this->dav('PUT', '/dav/files/ada/Docs/hello.txt', [], 'hello world')->assertCreated();
        $this->dav('PUT', '/dav/calendars/ada/default/gone.ics', ['Content-Type' => 'text/calendar'], $this->event('gone', 'Gone'))->assertCreated();
        $this->dav('DELETE', '/dav/calendars/ada/default/gone.ics')->assertNoContent();
        $link = app(CalendarLinks::class)->create($this->ada, $this->calendarId());
        $url = (string) app(CalendarLinks::class)->url($link);
        app(SettingsService::class)->save(['files_max_upload_mb' => 512]);
        $counts = $this->counts();

        $archive = app(BackupWriter::class)->create(true)['name'];

        $this->dav('DELETE', '/dav/calendars/ada/default/meet.ics')->assertNoContent();
        $this->dav('PUT', '/dav/files/ada/Docs/hello.txt', [], 'changed')->assertNoContent();
        $this->dav('PUT', '/dav/files/ada/later.txt', [], 'later')->assertCreated();
        app(CalendarLinks::class)->delete($this->ada, $this->calendarId());
        app(UserService::class)->create(['username' => 'carol', 'display_name' => 'Carol', 'email' => 'carol@example.com']);
        app(SettingsService::class)->save(['files_max_upload_mb' => 64]);
        DB::table('sessions')->insert(['id' => 'signed-in', 'user_id' => $this->ada->getKey(), 'payload' => '', 'last_activity' => time()]);
        $logged = $this->captureLog('Backup restored');

        $this->artisan('nexusdav:restore-backup', ['archive' => $archive, '--force' => true, '--no-backup' => true])
            ->expectsOutputToContain('with files.')
            ->expectsOutputToContain('Restored')
            ->assertSuccessful();

        $this->assertSame($counts, $this->counts());
        $this->assertSame(['ada', 'root'], DB::table('users')->orderBy('username')->pluck('username')->all());
        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(512, config('nexusdav.files.max_upload_mb'));
        $this->assertFalse(app(ResetFlag::class)->active());

        $this->assertSame($event, $this->body($this->dav('GET', '/dav/calendars/ada/default/meet.ics')->assertOk()));
        $this->assertStringContainsString('FN:Zoë', $this->body($this->dav('GET', '/dav/addressbooks/ada/default/card.vcf')->assertOk()));
        $this->assertSame('hello world', file_get_contents($this->root.'/ada/Docs/hello.txt'));
        $this->assertFileDoesNotExist($this->root.'/ada/later.txt');
        $this->assertSame([], glob($this->root.'/.restore-*'));
        $this->assertSame(1, DB::table('deleted_objects')->count());
        $this->assertSame($url, app(CalendarLinks::class)->url(CalendarLink::query()->firstOrFail()));
        $this->assertStringContainsString('Café ☕ meeting', $this->body($this->get((string) parse_url($url, PHP_URL_PATH))->assertOk()));

        // New rows still get free ids.
        $carol = app(UserService::class)->create(['username' => 'carol', 'display_name' => 'Carol', 'email' => 'carol@example.com']);
        $this->assertGreaterThan($this->ada->getKey(), $carol->getKey());
        $this->dav('PUT', '/dav/calendars/ada/default/next.ics', ['Content-Type' => 'text/calendar'], $this->event('next', 'Next'))->assertCreated();

        $this->assertCount(1, $logged->lines);
        $this->assertSame(['created_at', 'rows', 'files', 'two_factor_cleared'], array_keys($logged->lines[0]));
        $this->assertSame([], $logged->lines[0]['two_factor_cleared']);
    }

    public function test_an_archive_without_files_keeps_the_current_files(): void
    {
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'before')->assertCreated();
        $archive = app(BackupWriter::class)->create(false)['name'];
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'after')->assertNoContent();

        $this->artisan('nexusdav:restore-backup', ['archive' => $archive, '--force' => true])
            ->expectsOutputToContain('The archive has no files')
            ->expectsOutputToContain('The current state was backed up first')
            ->assertSuccessful();

        $this->assertSame('after', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertCount(2, app(Backups::class)->all());
    }

    public function test_after_a_restore_every_device_syncs_from_scratch_and_collection_ids_are_not_reused(): void
    {
        $calendar = '/dav/calendars/ada/default/';
        $book = '/dav/addressbooks/ada/default/';
        $this->dav('PUT', $calendar.'meet.ics', ['Content-Type' => 'text/calendar'], $this->event('meet', 'Meet'))->assertCreated();
        $atArchive = $this->syncTokenOf($calendar);
        $archive = app(BackupWriter::class)->create(false)['name'];

        $this->dav('PUT', $calendar.'later.ics', ['Content-Type' => 'text/calendar'], $this->event('later', 'Later'))->assertCreated();
        $this->dav('PUT', $book.'card.vcf', ['Content-Type' => 'text/vcard'], "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:card\r\nFN:Card\r\nEND:VCARD\r\n")->assertCreated();
        $ahead = $this->syncTokenOf($calendar);
        $bookToken = $this->syncTokenOf($book);
        $this->dav('MKCALENDAR', '/dav/calendars/ada/extra/')->assertCreated();
        $extraId = (int) DB::table('calendars')->max('id');

        app(BackupRestorer::class)->restore($this->backups.'/'.$archive);

        // The restored numbers would reach the newer token after one write.
        $this->dav('PUT', $calendar.'next.ics', ['Content-Type' => 'text/calendar'], $this->event('next', 'Next'))->assertCreated();

        foreach ([[$calendar, $atArchive], [$calendar, $ahead], [$book, $bookToken]] as [$url, $token]) {
            $this->assertStringContainsString('valid-sync-token', $this->body($this->sync($url, $token)->assertForbidden()), $url.' '.$token);
        }

        $fresh = $this->syncTokenOf($calendar);
        $this->dav('PUT', $calendar.'after.ics', ['Content-Type' => 'text/calendar'], $this->event('after', 'After'))->assertCreated();
        $changes = $this->body($this->sync($calendar, $fresh)->assertStatus(207));
        $this->assertStringContainsString('after.ics', $changes);
        $this->assertStringNotContainsString('meet.ics', $changes);

        $this->dav('MKCALENDAR', '/dav/calendars/ada/extra/')->assertCreated();
        $this->assertGreaterThan($extraId, (int) DB::table('calendars')->max('id'));
    }

    public function test_the_command_asks_first_and_refuses_an_unknown_archive(): void
    {
        $archive = app(BackupWriter::class)->create(false)['name'];
        app(UserService::class)->create(['username' => 'carol', 'display_name' => 'Carol', 'email' => 'carol@example.com']);

        $this->artisan('nexusdav:restore-backup', ['archive' => $archive])
            ->expectsConfirmation('Every user, calendar, address book, app password and setting on this server is replaced. Continue?', 'no')
            ->expectsOutput('Nothing was changed.')
            ->assertFailed();
        $this->artisan('nexusdav:restore-backup', ['archive' => 'nexusdav-backup-20200101-000000.tar.gz'])->assertFailed();

        $this->assertSame(3, DB::table('users')->count());
    }

    public function test_a_restore_under_another_key_turns_off_two_factor_and_names_the_users(): void
    {
        $this->ada->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP', 'app_authentication_recovery_codes' => ['hash']])->save();
        $source = $this->backups.'/'.app(BackupWriter::class)->create(false)['name'];

        $this->artisan('nexusdav:restore-backup', ['archive' => $source, '--force' => true, '--no-backup' => true])->assertSuccessful();
        $this->assertTrue($this->ada->fresh()?->hasTwoFactor());

        $foreign = $this->rewrite($source, manifest: fn (array $m): array => [...$m, 'key' => str_repeat('0', 64)]);

        $this->artisan('nexusdav:restore-backup', ['archive' => $foreign, '--force' => true, '--no-backup' => true])
            ->expectsOutputToContain('two-factor sign-in is turned off for every user who had it')
            ->expectsOutputToContain('Two-factor sign-in was turned off for these users, as their secrets cannot be read with this APP_KEY: ada.')
            ->assertSuccessful();

        $ada = User::query()->where('username', 'ada')->firstOrFail();
        $this->assertFalse($ada->hasTwoFactor());
        $this->assertNull(DB::table('users')->where('username', 'ada')->value('app_authentication_recovery_codes'));
    }

    public function test_a_damaged_or_foreign_archive_changes_nothing(): void
    {
        config(['nexusdav.backup.files' => true]);
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'kept')->assertCreated();
        $source = $this->backups.'/'.app(BackupWriter::class)->create(true)['name'];
        app(UserService::class)->create(['username' => 'carol', 'display_name' => 'Carol', 'email' => 'carol@example.com']);
        $counts = $this->counts();

        $cases = [
            'another database' => [$this->rewrite($source, manifest: fn (array $m): array => [...$m, 'driver' => 'mysql']), 'The backup was made on another database system.'],
            'newer migrations' => [$this->rewrite($source, manifest: fn (array $m): array => [...$m, 'migrations' => [...$m['migrations'], '2099_01_01_000000_future']]), 'The backup was made by a newer NexusDAV.'],
            'unknown table' => [$this->rewrite($source, manifest: fn (array $m): array => [...$m, 'tables' => [...$m['tables'], 'jobs' => ['columns' => ['id'], 'rows' => 0]]]), 'This is not a NexusDAV backup.'],
            'path outside' => [$this->rewrite($source, extra: ['files/../escape.txt' => 'x']), 'The archive has an entry that a backup does not have.'],
            'unexpected entry' => [$this->rewrite($source, extra: ['database/../../x.jsonl' => 'x']), 'The archive has an entry that a backup does not have.'],
            'symbolic link' => [$this->withEntries($source, $this->entry('files/ada/link', '2')), 'The archive has an entry that a backup does not have.'],
            'hard link' => [$this->withEntries($source, $this->entry('files/ada/link', '1')), 'The archive has an entry that a backup does not have.'],
            'absolute name' => [$this->withEntries($source, $this->entry($this->base.'/escape.txt', '0', 'x')), 'The archive has an entry that a backup does not have.'],
            'pax path outside' => [$this->withEntries($source, $this->entry('PaxHeader', 'x', $this->paxRecord('path', 'files/../../escape.txt')).$this->entry('files/ada/ok.txt', '0', 'x')), 'The archive has an entry that a backup does not have.'],
            'missing table' => [$this->rewrite($source, drop: 'database/users.jsonl'), 'The archive is incomplete.'],
            'bad row' => [$this->rewrite($source, replace: ['database/users.jsonl' => "[1]\n"]), 'The archive is damaged.'],
            'not gzip' => [$this->write('not an archive'), 'This is not a NexusDAV backup.'],
            'cut short' => [$this->write(substr((string) file_get_contents($source), 0, (int) (filesize($source) / 2))), null],
        ];

        foreach ($cases as $case => [$path, $message]) {
            try {
                app(BackupRestorer::class)->restore($path);
                $this->fail($case.': the restore did not stop');
            } catch (BackupFailed $exception) {
                if ($message !== null) {
                    $this->assertSame($message, $exception->getMessage(), $case);
                }

                $this->assertFalse($exception->changed, $case);
            }

            $this->assertSame($counts, $this->counts(), $case);
            $this->assertSame('kept', file_get_contents($this->root.'/ada/a.txt'), $case);
            $this->assertFileDoesNotExist($this->base.'/escape.txt', $case);
            $this->assertSame([], glob($this->root.'/.restore-*'), $case);
            $this->assertFalse(app(ResetFlag::class)->active(), $case);
        }
    }

    public function test_a_restore_without_room_to_unpack_changes_nothing(): void
    {
        config(['nexusdav.backup.files' => true]);
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'kept')->assertCreated();
        $source = $this->backups.'/'.app(BackupWriter::class)->create(true)['name'];
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'changed')->assertNoContent();
        app(UserService::class)->create(['username' => 'carol', 'display_name' => 'Carol', 'email' => 'carol@example.com']);
        $counts = $this->counts();
        $restorer = app(BackupRestorer::class);
        $asked = [];
        // Room for the first entries, then 64 MB plus one byte short.
        $restorer->freeSpace = function (string $folder) use (&$asked): float {
            $asked[] = $folder;

            return count($asked) < 3 ? 1e12 : 67108863.0;
        };

        try {
            $restorer->restore($source);
            $this->fail('The restore did not stop.');
        } catch (BackupFailed $exception) {
            $this->assertSame('Not enough free space to unpack the backup.', $exception->getMessage());
            $this->assertFalse($exception->changed);
        }

        $this->assertCount(3, $asked);
        $this->assertStringStartsWith($this->root.'/.restore-', $asked[0]);
        $this->assertSame($counts, $this->counts());
        $this->assertSame('changed', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertSame([], glob($this->root.'/.restore-*'));
        $this->assertFalse(app(ResetFlag::class)->active());

        $restorer->freeSpace = fn (string $folder): float => 1e12;
        $restorer->restore($source);
        $this->assertSame('kept', file_get_contents($this->root.'/ada/a.txt'));
    }

    public function test_a_restore_keeps_the_storage_root_and_what_else_is_on_its_volume(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can rename a folder inside a read-only folder.');
        }

        config(['nexusdav.backup.files' => true, 'nexusdav.data_path' => $this->base.'/data']);
        File::ensureDirectoryExists($this->base.'/data');
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'kept')->assertCreated();
        File::ensureDirectoryExists($this->root.'/.zfs/snapshot');
        file_put_contents($this->root.'/.zfs/snapshot/old.txt', 'snapshot');
        File::ensureDirectoryExists($this->root.'/lost+found');
        $archive = $this->backups.'/'.app(BackupWriter::class)->create(true)['name'];

        $names = $this->names($archive);
        $this->assertContains('files/ada/a.txt', $names);
        $this->assertSame([], array_values(array_filter($names, fn (string $name): bool => str_starts_with($name, 'files/.zfs') || str_starts_with($name, 'files/lost+found'))));
        $this->assertNotContains('files/'.FilesVolume::MARKER, $names);
        $marker = file_get_contents($this->root.'/'.FilesVolume::MARKER);

        // An archive of an older version can hold entries that are not NexusDAV's.
        $older = $this->rewrite($archive, extra: ['files/lost+found/#12' => 'found', 'files/.uploads/upload-x' => 'x', 'files/'.FilesVolume::MARKER => str_repeat('ef', 16)."\n"]);
        $this->dav('PUT', '/dav/files/ada/a.txt', [], 'changed')->assertNoContent();
        $this->dav('PUT', '/dav/files/ada/later.txt', [], 'later')->assertCreated();
        $inode = fileinode($this->root);

        // Like a mount point, the root cannot be renamed.
        chmod($this->base, 0555);

        try {
            app(BackupRestorer::class)->restore($older);
        } finally {
            chmod($this->base, 0755);
        }

        clearstatcache();
        $this->assertSame($inode, fileinode($this->root));
        $this->assertSame('kept', file_get_contents($this->root.'/ada/a.txt'));
        $this->assertFileDoesNotExist($this->root.'/ada/later.txt');
        $this->assertSame('snapshot', file_get_contents($this->root.'/.zfs/snapshot/old.txt'));
        $this->assertSame([], array_values(array_diff(scandir($this->root.'/lost+found') ?: [], ['.', '..'])));
        $this->assertFileDoesNotExist($this->root.'/.uploads/upload-x');
        $this->assertSame([], glob($this->root.'/.restore-*'));
        $this->assertSame($marker, file_get_contents($this->root.'/'.FilesVolume::MARKER));
        $this->assertTrue(app(FilesVolume::class)->available());
    }

    public function test_the_backups_page_backs_up_lists_and_deletes(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BackupsPage::class)
            ->assertOk()
            ->assertSee('No backups yet')
            ->assertSee($this->backups)
            ->callAction('backUpNow')
            ->assertNotified('Queued');

        $name = app(Backups::class)->all()[0]['name'];

        Livewire::test(BackupsPage::class)
            ->assertSee($name)
            ->assertSee('Last run: OK')
            ->callAction(TestAction::make('delete')->table($name))
            ->assertNotified('Deleted')
            ->assertSee('No backups yet');

        $this->assertSame([], app(Backups::class)->all());
    }

    public function test_backups_turned_off_write_no_archive_and_keep_the_old_ones(): void
    {
        $kept = app(BackupWriter::class)->create(false)['name'];
        app(SettingsService::class)->save(['backup' => false]);

        $run = app(ScheduledTaskRunner::class)->runNow(new BackupTask, ScheduledTaskRun::TRIGGER_SCHEDULED);

        $this->assertSame(ScheduledTaskRun::OK, $run->status);
        $this->assertSame('No backup: backups are off.', $run->summaryText());
        $this->assertSame([$kept], array_column(app(Backups::class)->all(), 'name'));

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BackupsPage::class)
            ->assertOk()
            ->assertSee($kept)
            ->assertSee('Backups are off; turn them on in Settings.')
            ->assertActionHidden('backUpNow');

        app(SettingsService::class)->save(['backup' => true]);

        Livewire::test(BackupsPage::class)->assertActionVisible('backUpNow');
    }

    public function test_only_an_admin_downloads_an_archive_by_its_name(): void
    {
        $name = app(BackupWriter::class)->create(false)['name'];
        $url = route('filament.admin.backups.download', ['name' => $name]);
        $this->assertSame('/admin/backups/'.$name, parse_url($url, PHP_URL_PATH));

        $this->get($url)->assertRedirect();
        $this->actingAs($this->ada)->get($url)->assertForbidden();

        $logged = $this->captureLog('Backup downloaded');
        $response = $this->actingAs($this->admin)->get($url)->assertOk();
        $this->assertSame('application/gzip', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(['admin', 'archive'], array_keys($logged->lines[0]));

        $this->get('/admin/backups/nexusdav-backup-20200101-000000.tar.gz')->assertNotFound();
        $this->get('/admin/backups/..%2F..%2F.env')->assertNotFound();
        $this->get('/admin/backups/notes.txt')->assertNotFound();
    }

    /**
     * Copies an archive with a changed manifest, an extra entry, a dropped
     * one or a replaced one.
     *
     * @param  array<string, string>  $extra
     * @param  array<string, string>  $replace
     */
    private function rewrite(string $source, ?\Closure $manifest = null, array $extra = [], ?string $drop = null, array $replace = []): string
    {
        $target = $this->base.'/rewritten-'.bin2hex(random_bytes(4)).'.tar.gz';
        $reader = new TarReader($source);
        $writer = new TarWriter($target);

        while (($entry = $reader->next()) !== null) {
            $name = $entry['name'];

            if ($entry['type'] === '5') {
                $writer->addDirectory($name, $entry['mtime']);

                continue;
            }

            $contents = $reader->read(16777216);

            if ($name === 'manifest.json' && $manifest !== null) {
                $contents = (string) json_encode($manifest(json_decode($contents, true)));
            }

            if ($name !== $drop) {
                $writer->addString($name, $replace[$name] ?? $contents, $entry['mtime']);
            }
        }

        foreach ($extra as $name => $contents) {
            $writer->addString($name, $contents, time());
        }

        $reader->close();
        $writer->close();

        return $target;
    }

    /**
     * @return list<string>
     */
    private function names(string $archive): array
    {
        $reader = new TarReader($archive);
        $names = [];

        while (($entry = $reader->next()) !== null) {
            $names[] = $entry['name'];
        }

        $reader->close();

        return $names;
    }

    /**
     * Copies an archive with raw tar entries added before its end blocks.
     */
    private function withEntries(string $source, string $entries): string
    {
        $tar = (string) gzdecode((string) file_get_contents($source));

        return $this->write((string) gzencode(substr($tar, 0, -1024).$entries.str_repeat("\0", 1024)));
    }

    /**
     * One tar entry of any type, with its data padded to whole blocks.
     */
    private function entry(string $name, string $type, string $contents = ''): string
    {
        $header = (new \ReflectionMethod(TarWriter::class, 'block'))->invoke(null, $name, strlen($contents), 0o644, time(), $type);
        $padding = (512 - strlen($contents) % 512) % 512;

        return $header.$contents.str_repeat("\0", $padding);
    }

    private function paxRecord(string $key, string $value): string
    {
        return (new \ReflectionMethod(TarWriter::class, 'paxRecord'))->invoke(null, $key, $value);
    }

    private function write(string $contents): string
    {
        $path = $this->base.'/archive-'.bin2hex(random_bytes(4)).'.tar.gz';
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];

        foreach (Backups::TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    private function calendarId(): int
    {
        return (int) CalendarInstance::query()->where('principaluri', 'principals/ada')->where('uri', 'default')->value('calendarid');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function dav(string $method, string $uri, array $headers = [], ?string $body = null): TestResponse
    {
        $server = ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('ada:'.$this->adaToken)];

        foreach ($headers as $name => $value) {
            $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function sync(string $url, string $token): TestResponse
    {
        return $this->dav('REPORT', $url, ['Depth' => '0', 'Content-Type' => 'application/xml'],
            '<?xml version="1.0"?><d:sync-collection xmlns:d="DAV:"><d:sync-token>'.htmlspecialchars($token, ENT_XML1).'</d:sync-token><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>');
    }

    private function syncTokenOf(string $url): string
    {
        $body = $this->body($this->dav('PROPFIND', $url, ['Depth' => '0', 'Content-Type' => 'application/xml'], '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:sync-token/></d:prop></d:propfind>')->assertStatus(207));
        $this->assertSame(1, preg_match('#<[^>]*sync-token>([^<]+)</[^>]*sync-token>#', $body, $matches), $body);

        return html_entity_decode($matches[1], ENT_XML1);
    }

    private function event(string $uid, string $summary): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20270101T100000Z\r\nDTEND:20270101T110000Z\r\nSUMMARY:{$summary}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function captureLog(string $message = 'Backup created'): object
    {
        $logged = new \stdClass;
        $logged->lines = [];

        Log::listen(function (MessageLogged $event) use ($logged, $message): void {
            if ($event->message === $message) {
                $logged->lines[] = $event->context;
            }
        });

        return $logged;
    }
}
