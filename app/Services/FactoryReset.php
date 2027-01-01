<?php

namespace App\Services;

use App\Exceptions\FilesUnavailableException;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Push\PushKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Returns the server to a fresh install, keeping the admin who runs it
 * (PR 46 of the Version 1.x.x plan).
 *
 * Deleted: every other user, all calendars, address books, their items,
 * shares and sync history, locks and properties, every app password, push
 * subscriptions and keys, diagnostics, saved settings, queued and failed
 * jobs, every session but the one that runs the reset, the cache, and every
 * file. Kept: the admin's account and password, the schema, APP_KEY, the
 * environment and the worker heartbeats. The admin gets fresh default
 * collections, like a new user.
 *
 * Order: a flag closes the server (ResetFlag: DAV and the panel answer 503,
 * the worker waits); requests already past the flag check are waited for
 * (ResetGate); the file storage is moved out of service; the database
 * part runs in one transaction behind the locks DAV writes take; then the
 * moved files are deleted and the flag is removed. A failing database part
 * puts the files back and changes nothing.
 */
final class FactoryReset
{
    /**
     * Emptied, apart from the rows of the admin and the session named in run().
     */
    public const RESET_TABLES = [
        'users', 'principals', 'sessions', 'password_reset_tokens',
        'app_passwords', 'passkeys', 'file_shares',
        'item_index', 'deleted_objects', 'calendar_links', 'holiday_calendars', 'birthday_calendars', 'calendar_reminders', 'external_calendars',
        'calendars', 'calendarinstances', 'calendarobjects', 'calendarchanges', 'calendarsubscriptions', 'schedulingobjects',
        'addressbooks', 'addressbookinstances', 'cards', 'addressbookchanges',
        'locks', 'propertystorage',
        'push_subscriptions', 'push_outbox',
        'diagnostic_events', 'scheduled_task_runs', 'portal_imports', 'file_usage',
        'settings', 'mail_templates',
        'jobs', 'job_batches', 'failed_jobs',
        'cache', 'cache_locks',
    ];

    public const KEPT_TABLES = ['migrations', 'worker_heartbeats'];

    /**
     * The prefix of the entries moved out of service in the storage root.
     * Left behind by a killed reset, they are removed by TemporaryFiles.
     */
    public const QUARANTINE = '.reset-';

    /**
     * Tables whose rows DAV clients write. Locking them waits for a write
     * that started before the flag.
     */
    private const WRITER_TABLES = [
        'calendars', 'calendarinstances', 'calendarobjects', 'calendarchanges',
        'addressbooks', 'addressbookinstances', 'cards', 'addressbookchanges',
        'locks', 'propertystorage',
    ];

    public function __construct(
        private ResetFlag $flag,
        private FileStorage $storage,
        private UserService $users,
        private SettingsService $settings,
        private ResetGate $gate,
    ) {}

    public function run(User $admin, string $keepSessionId): FactoryResetResult
    {
        if (! $admin->exists || ! $admin->is_admin || ! $admin->is_active) {
            throw new InvalidArgumentException('Only an active admin can reset the server.');
        }

        // Its files would stay behind, or another server's would be deleted.
        if (! app(FilesVolume::class)->available()) {
            throw new FilesUnavailableException;
        }

        $counts = $this->counts($admin);
        $this->flag->set();

        try {
            $this->gate->drain();
            $quarantine = $this->moveFilesAway();

            try {
                $this->flag->refresh();
                DB::transaction(function () use ($admin, $keepSessionId): void {
                    $this->lockWriters();

                    // The last-admin rule holds this lock too: an edit of this
                    // admin that passed it while a second admin existed is
                    // committed by now, and is seen here.
                    $this->users->withAdminLock(function () use ($admin): void {
                        $current = DB::table('users')->where('id', $admin->getKey())->first(['is_admin', 'is_active']);

                        if ($current === null || ! $current->is_admin || ! $current->is_active) {
                            throw new InvalidArgumentException('Only an active admin can reset the server.');
                        }
                    });

                    $this->deleteRows($admin, $keepSessionId);
                    DB::table('users')->where('id', $admin->getKey())->update(['collections_provisioned' => false]);
                    $this->users->backfillHomeCollections();
                });
            } catch (Throwable $exception) {
                $this->putFilesBack($quarantine);

                throw $exception;
            }

            $this->flag->refresh();
            $this->settings->forget();
            $this->settings->apply();
            app()->forgetInstance(PushKeys::class);

            // Nothing should have written a file since the rename; anything
            // that did is not left in the fresh install.
            $late = $this->moveFilesAway();
            $bytes = $this->deleteMovedFiles($quarantine) + $this->deleteMovedFiles($late);
        } finally {
            $this->flag->clear();
        }

        $result = new FactoryResetResult($counts['users'], $counts['calendars'], $counts['address_books'], $counts['items'], $bytes);

        Log::warning('Factory reset', [
            'admin' => $admin->username,
            'users' => $result->users,
            'calendars' => $result->calendars,
            'address_books' => $result->addressBooks,
            'items' => $result->items,
            'file_bytes' => $result->fileBytes,
        ]);

        return $result;
    }

    /**
     * What a reset would delete, for the confirmation and the log line.
     *
     * @return array{users: int, calendars: int, address_books: int, items: int}
     */
    public function counts(User $admin): array
    {
        return [
            'users' => DB::table('users')->where('id', '!=', $admin->getKey())->count(),
            'calendars' => DB::table('calendars')->count(),
            'address_books' => DB::table('addressbooks')->count(),
            'items' => DB::table('calendarobjects')->count() + DB::table('cards')->count(),
        ];
    }

    /**
     * SQLite took its one write lock at BEGIN (transaction mode IMMEDIATE).
     * On PostgreSQL an EXCLUSIVE table lock waits for every open write to
     * these tables and lets plain reads through.
     */
    private function lockWriters(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '10s'");
        DB::statement('LOCK TABLE '.implode(', ', self::WRITER_TABLES).' IN EXCLUSIVE MODE');
    }

    private function deleteRows(User $admin, string $keepSessionId): void
    {
        $principal = $admin->principal_uri;

        foreach (self::RESET_TABLES as $table) {
            $query = DB::table($table);

            match ($table) {
                'users' => $query->where('id', '!=', $admin->getKey()),
                'principals' => $query->where('uri', '!=', $principal),
                'passkeys' => $query->where('user_id', '!=', $admin->getKey()),
                'sessions' => $query->where('id', '!=', $keepSessionId),
                default => null,
            };

            $query->delete();
        }
    }

    /**
     * Renames NexusDAV's entries of the storage root (the homes, the trash
     * and the uploads) to QUARANTINE<id>-<name> beside them, so no file is
     * served from here on, also not to the admin, whose username stays. The
     * root stays: it can be a mount point, which cannot be renamed. An entry
     * keeps its parent folder, so a read-only folder can be moved too.
     *
     * @return list<array{0: string, 1: string}> the old and the new path of each entry
     */
    private function moveFilesAway(): array
    {
        $root = $this->storage->root();
        $prefix = $root.'/'.self::QUARANTINE.bin2hex(random_bytes(6)).'-';
        $moved = [];

        foreach ($this->storage->rootEntries(true) as $name) {
            if (! @rename($root.'/'.$name, $prefix.$name)) {
                $this->putFilesBack($moved);

                throw new RuntimeException('Could not move the files out of the way.');
            }

            $moved[] = [$root.'/'.$name, $prefix.$name];
        }

        return $moved;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $moved
     */
    private function putFilesBack(array $moved): void
    {
        $failed = 0;

        foreach (array_reverse($moved) as [$original, $path]) {
            clearstatcache(true, $original);

            if (is_link($original) || file_exists($original) || ! @rename($path, $original)) {
                $failed++;
            }
        }

        if ($failed > 0) {
            Log::error('Factory reset failed, and its files could not be put back', ['entries' => $failed]);
        }
    }

    /**
     * Deletes the moved files and returns their size. An error is logged:
     * the files are already out of service.
     *
     * @param  list<array{0: string, 1: string}>  $moved
     */
    private function deleteMovedFiles(array $moved): int
    {
        $bytes = 0;
        $failed = null;

        foreach ($moved as [, $path]) {
            try {
                $bytes += $this->storage->measure($path)['bytes'];
                $this->flag->refresh();
                $this->storage->deleteTree($path);
            } catch (Throwable $exception) {
                $failed = $exception;
            }
        }

        if ($failed !== null) {
            Log::error('Factory reset could not delete all files', ['exception' => $failed]);
        }

        return $bytes;
    }
}
