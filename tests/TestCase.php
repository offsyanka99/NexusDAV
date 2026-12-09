<?php

namespace Tests;

use App\Listeners\DispatchScheduledTasks;
use App\Services\Dav\FileStorage;
use App\Services\Scheduling\ScheduledTasks;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The test jobs do not build the front-end assets (the portal theme).
        $this->withoutVite();

        // A task run (schedule-run --due) must not leave archives in storage/app/backups.
        $backups = sys_get_temp_dir().'/nexusdav-test-backups-'.bin2hex(random_bytes(6));
        config(['nexusdav.backup.path' => $backups]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($backups));

        // The files volume id (FilesVolume) and the reset flag go here, not
        // next to a test's file storage folder, which may be the system temp folder.
        $data = sys_get_temp_dir().'/nexusdav-test-data-'.bin2hex(random_bytes(6));
        $files = $data.'/files';
        config(['nexusdav.data_path' => $data, 'nexusdav.files.path' => $files]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($data));
    }

    protected function tearDown(): void
    {
        ScheduledTasks::forgetRegistered();
        DispatchScheduledTasks::reset();
        FileStorage::forgetFreeSpace();

        parent::tearDown();
    }
}
