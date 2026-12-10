<?php

namespace Tests\Feature;

use App\Models\ScheduledTaskRun;
use App\Services\Dav\FileStorage;
use App\Services\FilesVolume;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\Scheduling\Tasks\CleanExpiredRecordsTask;
use App\Services\Scheduling\Tasks\CleanTemporaryFilesTask;
use App\Services\Scheduling\Tasks\HolidaysRefreshTask;
use App\Services\Scheduling\Tasks\PruneDiagnosticsTask;
use App\Services\Scheduling\Tasks\PrunePushSubscriptionsTask;
use App\Services\TemporaryFiles;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PR 73 and PR 74: the maintenance that runs as scheduled tasks.
 */
class ScheduledMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'nexusdav.default_timezone' => 'UTC']);
        $this->base = sys_get_temp_dir().'/nexusdav-maintenance-test-'.bin2hex(random_bytes(6));
        mkdir($this->base);
        config(['nexusdav.files.path' => $this->base.'/files']);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->base);

        parent::tearDown();
    }

    public function test_the_first_tasks_are_registered_with_their_default_schedules(): void
    {
        $tasks = ScheduledTasks::all();

        $this->assertSame('0 3 1 * *', $tasks['holidays-refresh']->defaultSchedule());
        $this->assertSame('0 4 * * *', $tasks['clean-temporary-files']->defaultSchedule());
        $this->assertSame('0 3 1 * *', app(ScheduledTaskRunner::class)->expression($tasks['holidays-refresh']));
    }

    public function test_temporary_files_are_removed_after_a_day_with_their_own_prefixes_only(): void
    {
        $storage = new FileStorage;
        $uploads = $storage->root().'/'.FileStorage::UPLOADS;
        $storage->ensureHome('ada');
        mkdir($uploads);
        file_put_contents($uploads.'/upload-abc', 'part');
        file_put_contents($uploads.'/upload-chunked-'.str_repeat('a', 32), 'part');
        file_put_contents($uploads.'/upload-chunked-'.str_repeat('a', 32).'.json', '{}');
        mkdir($uploads.'/deleted-bob-123456');
        file_put_contents($uploads.'/deleted-bob-123456/note.txt', 'old');
        file_put_contents($uploads.'/keep.txt', 'not ours');
        file_put_contents($storage->root().'/ada/upload-mine.txt', 'a user file');
        $import = sys_get_temp_dir().'/nexusdav-import-'.bin2hex(random_bytes(8));
        mkdir($import);
        file_put_contents($import.'/order', '1');

        // A link with our prefix is removed as a link; its target stays.
        $outside = $this->base.'/outside';
        mkdir($outside);
        file_put_contents($outside.'/secret.txt', 'outside');
        symlink($outside, $uploads.'/deleted-link');

        $cleaner = app(TemporaryFiles::class);
        $this->assertSame(['files' => 0, 'folders' => 0, 'failed' => 0], $cleaner->clean(time() + TemporaryFiles::MAX_AGE_SECONDS - 60));
        $this->assertDirectoryExists($import);

        $removed = $cleaner->clean(time() + TemporaryFiles::MAX_AGE_SECONDS + 60);

        $this->assertSame(['files' => 4, 'folders' => 2, 'failed' => 0], $removed);
        $this->assertDirectoryDoesNotExist($import);
        $this->assertSame(['keep.txt'], array_values(array_diff(scandir($uploads) ?: [], ['.', '..'])));
        $this->assertFileExists($outside.'/secret.txt');
        $this->assertFileExists($storage->root().'/ada/upload-mine.txt');
    }

    public function test_what_a_killed_reset_or_restore_left_in_the_storage_root_is_removed_after_a_day(): void
    {
        $storage = new FileStorage;
        $root = $storage->root();
        $storage->ensureHome('ada');
        mkdir($root.'/.reset-0123456789ab-bob');
        file_put_contents($root.'/.reset-0123456789ab-bob/a.txt', 'old');
        mkdir($root.'/.restore-0123456789ab');
        mkdir($root.'/.zfs');
        mkdir($root.'/lost+found');

        $cleaner = app(TemporaryFiles::class);
        $this->assertSame(['files' => 0, 'folders' => 0, 'failed' => 0], $cleaner->clean(time() + TemporaryFiles::MAX_AGE_SECONDS - 60));

        $this->assertSame(['files' => 0, 'folders' => 2, 'failed' => 0], $cleaner->clean(time() + TemporaryFiles::MAX_AGE_SECONDS + 60));
        $this->assertSame([FilesVolume::MARKER, '.zfs', 'ada', 'lost+found'], array_values(array_diff(scandir($root) ?: [], ['.', '..'])));
    }

    public function test_the_clean_up_task_reports_counts_only(): void
    {
        $run = app(ScheduledTaskRunner::class)->runNow(new CleanTemporaryFilesTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $this->assertSame('ok', $run->status);
        $this->assertSame('0 files and 0 folders removed.', $run->summaryText());
    }

    public function test_the_start_up_holiday_refresh_is_recorded_so_the_monthly_run_is_not_repeated(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'UTC'));
        $runner = app(ScheduledTaskRunner::class);
        $task = new HolidaysRefreshTask;

        // Never run: the run of December 1 at 03:00 is made up.
        $this->assertSame('catch-up', $runner->due($task));

        $this->artisan('nexusdav:holidays-refresh', ['--start-up' => true])->expectsOutput('Holiday calendars: 0 refreshed, 0 up to date, 0 failed.')->assertSuccessful();
        $run = ScheduledTaskRun::query()->where('task', 'holidays-refresh')->sole();
        $this->assertSame(['start-up', 'ok'], [$run->trigger, $run->status]);
        $this->assertSame('0 calendars refreshed, 0 up to date.', $run->summaryText());
        $this->assertNull($runner->due($task));

        // The next month's run is due on the 1st at 03:00, on time.
        $this->travelTo(CarbonImmutable::parse('2027-01-01 03:00:30', 'UTC'));
        $this->assertSame('scheduled', $runner->due($task));
    }

    public function test_expired_locks_and_lost_push_messages_are_removed_and_app_passwords_stay(): void
    {
        $now = time();
        DB::table('locks')->insert([
            ['owner' => 'a', 'timeout' => 1800, 'created' => $now - 1801, 'token' => 'opaquelocktoken:old', 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/a.txt'],
            ['owner' => 'b', 'timeout' => 1800, 'created' => $now - 60, 'token' => 'opaquelocktoken:live', 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/b.txt'],
        ]);
        DB::table('push_outbox')->insert([
            ['topic' => 'old', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)],
            ['topic' => 'new', 'created_at' => now()->subSeconds(5), 'updated_at' => now()->subSeconds(5)],
        ]);

        $run = app(ScheduledTaskRunner::class)->runNow(new CleanExpiredRecordsTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame('1 expired lock and 1 unsent push messages removed.', $run->summaryText());
        $this->assertSame(['opaquelocktoken:live'], DB::table('locks')->pluck('token')->all());
        $this->assertSame(['new'], DB::table('push_outbox')->pluck('topic')->all());
    }

    public function test_failed_jobs_older_than_thirty_days_are_removed(): void
    {
        DB::table('failed_jobs')->insert([
            ['uuid' => 'old', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'E', 'failed_at' => now()->subDays(31)],
            ['uuid' => 'new', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'E', 'failed_at' => now()->subDays(29)],
        ]);

        $run = app(ScheduledTaskRunner::class)->runNow(ScheduledTasks::all()['prune-failed-jobs'], ScheduledTaskRun::TRIGGER_MANUAL);

        $this->assertSame(['ok', '1 failed job removed.'], [$run->status, $run->summaryText()]);
        $this->assertSame(['new'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    public function test_diagnostics_and_push_subscriptions_are_pruned_by_their_tasks(): void
    {
        config(['nexusdav.diagnostics.retention_days' => 30]);
        DB::table('diagnostic_events')->insert([
            ['occurred_at' => now()->subDays(31), 'source' => 'dav', 'kind' => 'auth_failed', 'ip' => '192.0.2.1', 'username' => 'old', 'method' => 'GET', 'path' => '/dav/', 'status' => 401, 'reason' => 'bad secret', 'repeat_count' => 1, 'bucket' => 1],
            ['occurred_at' => now()->subDays(29), 'source' => 'dav', 'kind' => 'auth_failed', 'ip' => '192.0.2.1', 'username' => 'kept', 'method' => 'GET', 'path' => '/dav/', 'status' => 401, 'reason' => 'bad secret', 'repeat_count' => 1, 'bucket' => 1],
        ]);

        $runner = app(ScheduledTaskRunner::class);
        $this->assertSame('1 diagnostic entry removed.', $runner->runNow(new PruneDiagnosticsTask, ScheduledTaskRun::TRIGGER_MANUAL)->summaryText());
        $this->assertSame(['kept'], DB::table('diagnostic_events')->pluck('username')->all());
        $this->assertSame('0 push subscriptions removed.', $runner->runNow(new PrunePushSubscriptionsTask, ScheduledTaskRun::TRIGGER_MANUAL)->summaryText());
    }
}
