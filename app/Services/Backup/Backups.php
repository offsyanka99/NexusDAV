<?php

namespace App\Services\Backup;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The backup archives in the backups folder (nexusdav.backup.path,
 * /data/backups in the image): their names, listing, deletion and pruning.
 * Only names that BackupWriter gives are ever opened, so no request can reach
 * another file through a name.
 */
final class Backups
{
    public const PATTERN = '/^nexusdav-backup-\d{8}-\d{6}(-\d{1,3})?\.tar\.gz$/';

    /**
     * The rows that make up the server. Every other table is listed in
     * SKIPPED (a guard test keeps both lists complete).
     */
    public const TABLES = [
        'settings', 'mail_templates', 'users', 'principals', 'app_passwords', 'passkeys',
        'calendars', 'calendarinstances', 'calendarobjects', 'calendarchanges', 'calendarsubscriptions', 'schedulingobjects',
        'addressbooks', 'addressbookinstances', 'cards', 'addressbookchanges',
        'propertystorage', 'file_shares',
        'holiday_calendars', 'birthday_calendars', 'calendar_reminders', 'calendar_links', 'external_calendars',
        'item_index', 'deleted_objects',
        'push_subscriptions',
    ];

    /**
     * Sessions, queues, caches, locks, imports in progress, the server's own
     * history and the file use (counted again after a restore): not
     * restored, so not saved.
     */
    public const SKIPPED = [
        'migrations', 'sessions', 'password_reset_tokens', 'locks',
        'push_outbox', 'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks',
        'portal_imports', 'worker_heartbeats', 'diagnostic_events', 'scheduled_task_runs',
        'file_usage',
    ];

    private const LEFTOVER_SECONDS = 86400;

    public function directory(): string
    {
        $path = rtrim((string) config('nexusdav.backup.path'), '/');

        if ($path === '') {
            throw new RuntimeException('nexusdav.backup.path is not set.');
        }

        return $path;
    }

    /**
     * Creates the folder, readable by the app user only.
     */
    public function ensureDirectory(): string
    {
        $path = $this->directory();

        if (is_link($path)) {
            throw new RuntimeException('The backups folder is a symbolic link.');
        }

        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Could not create the backups folder.');
        }

        @chmod($path, 0700);

        return $path;
    }

    /**
     * The archives, newest first.
     *
     * @return list<array{name: string, bytes: int, created: int}>
     */
    public function all(): array
    {
        $directory = $this->directory();

        if (! is_dir($directory)) {
            return [];
        }

        $archives = [];

        foreach (new FilesystemIterator($directory) as $file) {
            /** @var \SplFileInfo $file */
            $name = $file->getFilename();

            if (preg_match(self::PATTERN, $name) === 1 && $file->isFile() && ! $file->isLink()) {
                $archives[] = ['name' => $name, 'bytes' => (int) $file->getSize(), 'created' => (int) $file->getMTime()];
            }
        }

        usort($archives, fn (array $a, array $b): int => strcmp($b['name'], $a['name']));

        return $archives;
    }

    /**
     * The path of an archive by its name, or null when there is none.
     */
    public function path(string $name): ?string
    {
        if (preg_match(self::PATTERN, $name) !== 1) {
            return null;
        }

        $path = $this->directory().'/'.$name;

        return is_file($path) && ! is_link($path) ? $path : null;
    }

    public function delete(string $name): bool
    {
        $path = $this->path($name);

        return $path !== null && @unlink($path);
    }

    /**
     * Deletes the archives beyond the newest $keep, and what a stopped run
     * left behind. Returns how many archives were deleted.
     */
    public function prune(int $keep): int
    {
        $deleted = 0;

        foreach (array_slice($this->all(), max(1, $keep)) as $archive) {
            $deleted += $this->delete($archive['name']) ? 1 : 0;
        }

        $directory = $this->directory();

        if (is_dir($directory)) {
            foreach (new FilesystemIterator($directory) as $file) {
                /** @var \SplFileInfo $file */
                $name = $file->getFilename();
                $leftover = str_ends_with($name, '.part') || str_starts_with($name, '.work-');

                if ($leftover && ! $file->isLink() && $file->getMTime() < time() - self::LEFTOVER_SECONDS) {
                    $file->isDir() ? File::deleteDirectory($file->getPathname()) : @unlink($file->getPathname());
                }
            }
        }

        return $deleted;
    }

    /**
     * A name for a new archive, taken from the current UTC time.
     */
    public function newName(): string
    {
        $base = 'nexusdav-backup-'.gmdate('Ymd-His');
        $name = $base.'.tar.gz';

        for ($n = 2; file_exists($this->directory().'/'.$name) || file_exists($this->directory().'/'.$name.'.part'); $n++) {
            $name = $base.'-'.$n.'.tar.gz';
        }

        return $name;
    }

    /**
     * Identifies the APP_KEY without revealing it, so a restore can tell
     * that the encrypted values of an archive cannot be read here.
     */
    public static function keyFingerprint(): string
    {
        return substr(hash('sha256', 'nexusdav-backup|'.config('app.key')), 0, 16);
    }
}
