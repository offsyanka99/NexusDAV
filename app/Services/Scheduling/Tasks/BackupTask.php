<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Backup\BackupFailed;
use App\Services\Backup\Backups;
use App\Services\Backup\BackupWriter;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use Illuminate\Support\Number;

/**
 * Writes a backup archive (BackupWriter) to the backups folder and deletes
 * the archives beyond Backups to keep.
 */
class BackupTask extends ScheduledTask
{
    public function key(): string
    {
        return 'backup';
    }

    public function label(): string
    {
        return __('Back up the server');
    }

    public function description(): string
    {
        return __('Writes an archive of the database, and of the files when Include files in backups is on, to the backups folder, and keeps the newest ones.');
    }

    public function defaultSchedule(): string
    {
        return '0 3 * * *';
    }

    public function timeout(): int
    {
        return 840;
    }

    public function run(): TaskOutcome
    {
        try {
            $backup = app(BackupWriter::class)->create((bool) config('nexusdav.backup.files'));
        } catch (BackupFailed $exception) {
            if ($exception->getMessage() === BackupFailed::NO_SPACE) {
                return TaskOutcome::warning('No backup: the volume has too little free space.');
            }

            throw $exception;
        }

        $deleted = app(Backups::class)->prune((int) config('nexusdav.backup.keep'));
        $parameters = ['size' => Number::fileSize($backup['bytes'], 0, 1), 'deleted' => $deleted];

        if ($backup['skipped'] > 0) {
            return TaskOutcome::warning('Backup of :size written. Files removed while it ran, so not in it: :skipped. Older backups deleted: :deleted.', [...$parameters, 'skipped' => $backup['skipped']]);
        }

        return TaskOutcome::ok('Backup of :size written. Older backups deleted: :deleted.', $parameters);
    }
}
