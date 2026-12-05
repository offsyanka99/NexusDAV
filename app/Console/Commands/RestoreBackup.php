<?php

namespace App\Console\Commands;

use App\Exceptions\ResetBusyException;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\BackupRestorer;
use App\Services\Backup\Backups;
use App\Services\Backup\BackupWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Restores a backup archive (BackupRestorer) from the container shell. Every
 * user, calendar, address book, app password and setting is replaced, and
 * the files too when the archive has them. Unless --no-backup is given, the
 * current state is backed up first, so a restore can be undone.
 */
class RestoreBackup extends Command
{
    protected $signature = 'nexusdav:restore-backup
        {archive : A file name in the backups folder, or a path}
        {--force : Do not ask for confirmation}
        {--no-backup : Do not back up the current state first}';

    protected $description = 'Replace all data with a backup archive';

    public function handle(BackupRestorer $restorer, Backups $backups, BackupWriter $writer): int
    {
        $argument = (string) $this->argument('archive');
        $path = $backups->path($argument) ?? (is_file($argument) ? $argument : null);

        if ($path === null) {
            $this->error('No such archive. Give a file name from the backups folder or a path to the archive.');

            return self::FAILURE;
        }

        try {
            $manifest = $restorer->inspect($path);
        } catch (BackupFailed $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $rows = array_sum(array_column($manifest['tables'], 'rows'));
        $this->line('Backup of '.$manifest['created_at'].' (NexusDAV '.($manifest['app_version'] !== '' ? $manifest['app_version'] : 'unknown').'), '.$rows.' rows, '.($manifest['files'] ? 'with files.' : 'without files.'));

        if (! $manifest['files']) {
            $this->warn('The archive has no files: the current files are kept as they are.');
        }

        if (! $restorer->keyMatches($manifest)) {
            $this->warn('The backup was made with another APP_KEY. Put that key in /data/app.key first, or calendar links, WebDAV-Push keys and the SMTP password cannot be read after the restore, and two-factor sign-in is turned off for every user who had it.');
        }

        if (! $this->option('force') && ! $this->confirm('Every user, calendar, address book, app password and setting on this server is replaced. Continue?')) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        if (! $this->option('no-backup')) {
            try {
                $current = $writer->create((bool) config('nexusdav.backup.files'));
                $this->line('The current state was backed up first: '.$current['name']);
            } catch (Throwable $exception) {
                $this->error('The current state could not be backed up, so nothing was changed. Use --no-backup to restore anyway.');
                Log::warning('Backup before restore failed', ['exception' => $exception::class]);

                return self::FAILURE;
            }
        }

        $this->line('Restoring. DAV and the panel answer 503 until it is done.');

        try {
            $result = $restorer->restore($path);
        } catch (BackupFailed $exception) {
            $this->error($exception->getMessage().($exception->changed ? '' : ' Nothing was changed.'));

            return self::FAILURE;
        } catch (ResetBusyException) {
            $this->error('Requests were still running after the wait. Nothing was changed; try again.');

            return self::FAILURE;
        } catch (Throwable $exception) {
            Log::error('Restore failed', ['exception' => $exception::class]);
            $this->error('The restore failed and the database was left as it was: '.$exception::class);

            return self::FAILURE;
        }

        $this->info('Restored '.$result['rows'].' rows'.($result['files'] ? ' and the files.' : '.').' Every user signs in again.');

        if ($result['two_factor_cleared'] !== []) {
            $this->warn('Two-factor sign-in was turned off for these users, as their secrets cannot be read with this APP_KEY: '.implode(', ', $result['two_factor_cleared']).'. They sign in with the password and can set it up again.');
        }

        return self::SUCCESS;
    }
}
