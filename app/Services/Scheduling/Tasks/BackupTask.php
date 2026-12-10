<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Backup\BackupFailed;
use App\Services\Backup\Backups;
use App\Services\Backup\BackupTargetFailed;
use App\Services\Backup\BackupTargets;
use App\Services\Backup\BackupWriter;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;

/**
 * Writes a backup archive (BackupWriter) to the backups folder, deletes the
 * archives beyond Backups to keep, and copies the new one to the backup
 * target when one is set (BackupTargets).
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
        if (! config('nexusdav.backup.enabled')) {
            return TaskOutcome::ok('No backup: backups are off.');
        }

        try {
            $backup = app(BackupWriter::class)->create((bool) config('nexusdav.backup.files'));
        } catch (BackupFailed $exception) {
            if ($exception->getMessage() === BackupFailed::NO_SPACE) {
                return TaskOutcome::warning('No backup: the volume has too little free space.');
            }

            if ($exception->getMessage() === BackupFailed::FILES_UNAVAILABLE) {
                return TaskOutcome::warning('No backup: the file storage is not available.');
            }

            throw $exception;
        }

        $deleted = app(Backups::class)->prune((int) config('nexusdav.backup.keep'));
        $parameters = ['size' => Number::fileSize($backup['bytes'], 0, 1), 'deleted' => $deleted];

        if (config('nexusdav.backup.target.type') !== 'off') {
            return $this->copy($backup, $parameters);
        }

        if ($backup['skipped'] > 0) {
            return TaskOutcome::warning('Backup of :size written. Files removed while it ran, so not in it: :skipped. Older backups deleted: :deleted.', [...$parameters, 'skipped' => $backup['skipped']]);
        }

        return TaskOutcome::ok('Backup of :size written. Older backups deleted: :deleted.', $parameters);
    }

    /**
     * Copies the new archive to the backup target (PR 112). A failed copy
     * leaves the local archive and makes the run a warning.
     *
     * @param  array{name: string, bytes: int, skipped: int}  $backup
     * @param  array<string, int|string>  $parameters
     */
    private function copy(array $backup, array $parameters): TaskOutcome
    {
        $targets = app(BackupTargets::class);
        $kind = $targets->kind();
        $started = hrtime(true);

        try {
            $target = $targets->current() ?? throw new BackupTargetFailed(BackupTargetFailed::NOT_ALLOWED);
            $remote = $targets->copy($target, (string) app(Backups::class)->path($backup['name']), $backup['name']);
        } catch (BackupTargetFailed $exception) {
            Log::warning('Backup copy failed', ['archive' => $backup['name'], 'target' => $kind, 'reason' => $exception->getMessage()]);

            return TaskOutcome::warning('Backup of :size written, but the copy failed: :reason. Older backups deleted: :deleted.', [...$parameters, 'reason' => $exception->getMessage()]);
        }

        Log::info('Backup copied', [
            'archive' => $backup['name'],
            'bytes' => $backup['bytes'],
            'target' => $kind,
            'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
        ]);
        $parameters['remote'] = $remote;

        if ($backup['skipped'] > 0) {
            return TaskOutcome::warning('Backup of :size written and copied. Files removed while it ran, so not in it: :skipped. Older backups deleted: :deleted, on the target: :remote.', [...$parameters, 'skipped' => $backup['skipped']]);
        }

        return TaskOutcome::ok('Backup of :size written and copied. Older backups deleted: :deleted, on the target: :remote.', $parameters);
    }
}
