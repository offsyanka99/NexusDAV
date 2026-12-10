<?php

namespace App\Services;

use App\Jobs\CountFileStorage;
use App\Jobs\CountUserStorage;
use App\Models\User;
use App\Services\Dav\DiskSpace;
use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use UnexpectedValueException;

/**
 * How much space the users' files take, for the Dashboard, and one user's
 * files for the portal's Storage card.
 *
 * The only exact way to know is to walk every file, which is slow on a large
 * library, so a page load never counts while the queue worker runs: it
 * queues a count (CountUserStorage, CountFileStorage; one at a time) and
 * shows "Counting…" until the result is in (PR 75). Without a worker a
 * user's first count is made in the request, within two seconds, and
 * Refresh counts in the request as before. last() only reads the result, and
 * volume() is two cheap system calls. A scan stops after a time budget and
 * says so, so a huge tree cannot hold a worker for ever, and a lock stops two
 * scans at once. It never follows a symbolic link and skips the uploads in
 * progress.
 *
 * A user's use is kept in the file_usage table (PR 122): the last whole
 * count, every change FileStorage and FileTrash made since, and the Trash.
 * FileQuota reserves room in it before a write.
 */
class FileUsage
{
    public const CACHE_KEY = 'nexusdav.files.usage';

    public const BUDGET_SECONDS = 30.0;

    public const USER_BUDGET_SECONDS = 10.0;

    /**
     * A queued count is expected to be done within this; after it the next
     * page load may queue another.
     */
    public const QUEUED_SECONDS = 600;

    /**
     * A queued count no worker has started within this is made in the
     * request instead: the worker may have stopped less than five minutes
     * ago, while its heartbeat still says it runs.
     */
    public const PICKUP_SECONDS = 20;

    private const STARTED = 'started';

    /**
     * A user's count in the worker: longer than one in a request, within
     * the job's timeout.
     */
    public const JOB_BUDGET_SECONDS = 100.0;

    private const TABLE = 'file_usage';

    private const USER_KEY = 'nexusdav.files.usage.user.';

    private const PARTIAL = '.partial';

    private const QUEUED_KEY = 'nexusdav.files.usage.queued';

    private const LOCK_KEY = 'nexusdav.files.usage.scan';

    private const CHECK_EVERY = 500;

    public function __construct(private FileStorage $storage) {}

    /**
     * The result of the last scan. Null until a scan has run.
     *
     * @return array{bytes: int, files: int, users: int, counted_at: int, seconds: float, complete: bool, trash_bytes?: int, trash_files?: int}|null
     */
    public function last(): ?array
    {
        $value = Cache::get(self::CACHE_KEY);

        return is_array($value) && isset($value['bytes'], $value['files'], $value['users'], $value['counted_at']) ? $value : null;
    }

    /**
     * Walks the file homes and keeps the result. Returns null when another
     * scan is already running. When the budget runs out the numbers are what
     * was counted so far and `complete` is false.
     *
     * @return array{bytes: int, files: int, users: int, counted_at: int, seconds: float, complete: bool, trash_bytes?: int, trash_files?: int}|null
     *
     * @throws RuntimeException when the files volume is not available
     */
    public function scan(float $budgetSeconds = self::BUDGET_SECONDS, int $checkEvery = self::CHECK_EVERY): ?array
    {
        if (! app(FilesVolume::class)->available()) {
            throw new RuntimeException('The file storage is not available.');
        }

        $lock = Cache::lock(self::LOCK_KEY, (int) ceil($budgetSeconds) + 60);

        if (! $lock->get()) {
            return null;
        }

        try {
            $started = microtime(true);
            $result = $this->walk($started + $budgetSeconds, max(1, $checkEvery));
            $result['counted_at'] = time();
            $result['seconds'] = round(microtime(true) - $started, 1);

            Cache::forever(self::CACHE_KEY, $result);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Free and total space of the volume that holds the files. Read on every
     * render: it is one system call, not a walk.
     *
     * @return array{free: int, total: int}|null
     */
    public function volume(): ?array
    {
        $path = $this->storage->root();

        while (! is_dir($path) && dirname($path) !== $path) {
            $path = dirname($path);
        }

        $free = app(DiskSpace::class)->free($path);
        $total = @disk_total_space($path);

        return $free !== null && is_float($total) && $total > 0 ? ['free' => $free, 'total' => (int) $total] : null;
    }

    /**
     * The cache key of one user's queued count: the id and when the account
     * was made, so a new user who gets a deleted user's id (SQLite can reuse
     * it) never sees that user's count.
     */
    public static function userKey(User $user): string
    {
        return self::USER_KEY.$user->getKey().'.'.($user->created_at?->getTimestamp() ?? 0);
    }

    /**
     * The user's use for the Storage card and the Users table: the last
     * whole count with every change since, and what the Trash holds. Before
     * the first whole count, what an unfinished one found (`complete`
     * false); null when none has run.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    public function currentForUser(User $user): ?array
    {
        return $this->countedForUser($user) ?? $this->partialForUser($user);
    }

    /**
     * The user's row once a whole count has filled it; the quota is checked
     * only against this.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    public function countedForUser(User $user): ?array
    {
        $row = DB::table(self::TABLE)->where('user_id', $user->getKey())->whereNotNull('counted_at')->first();

        if ($row === null) {
            return null;
        }

        return [
            'bytes' => max(0, (int) $row->bytes),
            'files' => max(0, (int) $row->files),
            'trash_bytes' => max(0, (int) $row->trash_bytes),
            'trash_files' => max(0, (int) $row->trash_files),
            'counted_at' => CarbonImmutable::parse((string) $row->counted_at)->getTimestamp(),
            'complete' => true,
        ];
    }

    /**
     * Adds a change to the user's use (negative for a delete): the files of
     * the home and those of the Trash. With $limit it is made only when the
     * user has been counted and the home and the Trash stay within the
     * limit, in one statement, so two writes cannot both take the last room;
     * false when it was not made. Without a row the change is left to the
     * first count.
     */
    public function changeUser(User $user, int $bytes, int $files, int $trashBytes = 0, int $trashFiles = 0, ?int $limit = null): bool
    {
        $query = DB::table(self::TABLE)->where('user_id', $user->getKey());

        if ($limit !== null) {
            $query->whereNotNull('counted_at')->whereRaw('bytes + trash_bytes + ? <= ?', [$bytes + $trashBytes, $limit]);
        }

        return $query->incrementEach([
            'bytes' => $bytes,
            'files' => $files,
            'trash_bytes' => $trashBytes,
            'trash_files' => $trashFiles,
            'pending_bytes' => $bytes,
            'pending_files' => $files,
        ], ['updated_at' => now()]) > 0;
    }

    /**
     * Counts one user's files within the budget. A whole count replaces the
     * row, plus the changes made while it ran; an unfinished one leaves the
     * row as it was and is kept only to be shown. Returns the last use when
     * another count of theirs is running, or the files volume is not
     * available.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    public function scanUser(User $user, float $budgetSeconds = self::USER_BUDGET_SECONDS, int $checkEvery = self::CHECK_EVERY): ?array
    {
        if (! app(FilesVolume::class)->available()) {
            return $this->currentForUser($user);
        }

        $home = $this->storage->homePath((string) $user->username);
        $lock = Cache::lock(self::userKey($user).'.scan', (int) ceil($budgetSeconds) + 60);

        if (! $lock->get()) {
            return $this->currentForUser($user);
        }

        try {
            DB::table(self::TABLE)->insertOrIgnore(['user_id' => $user->getKey(), 'updated_at' => now()]);
            DB::table(self::TABLE)->where('user_id', $user->getKey())->update(['pending_bytes' => 0, 'pending_files' => 0]);
            $seen = 0;
            $tree = is_dir($home) && ! is_link($home)
                ? $this->tree($home, microtime(true) + $budgetSeconds, max(1, $checkEvery), $seen)
                : ['bytes' => 0, 'files' => 0, 'complete' => true];
            $trash = (new FileTrash($this->storage))->size((string) $user->username);

            if (! $tree['complete']) {
                $partial = [
                    'bytes' => $tree['bytes'],
                    'files' => $tree['files'],
                    'trash_bytes' => $trash['bytes'],
                    'trash_files' => $trash['files'],
                    'counted_at' => time(),
                    'complete' => false,
                ];
                Cache::forever(self::userKey($user).self::PARTIAL, $partial);

                return $partial;
            }

            // A file written while the walk ran is in pending_*, and may be counted twice until the next count; never missed.
            DB::table(self::TABLE)->where('user_id', $user->getKey())->update([
                'bytes' => DB::raw('pending_bytes + '.(int) $tree['bytes']),
                'files' => DB::raw('pending_files + '.(int) $tree['files']),
                'trash_bytes' => $trash['bytes'],
                'trash_files' => $trash['files'],
                'pending_bytes' => 0,
                'pending_files' => 0,
                'counted_at' => now(),
                'updated_at' => now(),
            ]);
            Cache::forget(self::userKey($user).self::PARTIAL);

            return $this->countedForUser($user);
        } finally {
            $lock->release();
        }
    }

    /**
     * The user's count when the worker is not running: made now within the
     * budget. With the worker, a count is queued (once at a time) and null
     * is returned; isCountingUser() says it is on its way.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    public function requestUserCount(User $user, float $fallbackBudget): ?array
    {
        return $this->queueUserCount($user) ? null : $this->scanUser($user, $fallbackBudget);
    }

    /**
     * Queues a count of the user (once at a time) when the worker runs;
     * false when it does not.
     */
    public function queueUserCount(User $user): bool
    {
        if (! $this->workerRuns()) {
            return false;
        }

        if (Cache::add(self::userKey($user).'.queued', now()->getTimestamp(), self::QUEUED_SECONDS)) {
            CountUserStorage::dispatch((int) $user->getKey(), self::userKey($user));
        }

        return true;
    }

    /**
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    private function partialForUser(User $user): ?array
    {
        $value = Cache::get(self::userKey($user).self::PARTIAL);

        return is_array($value) && isset($value['bytes'], $value['files'], $value['trash_bytes'], $value['trash_files'], $value['counted_at'], $value['complete']) ? $value : null;
    }

    public function isCountingUser(User $user): bool
    {
        return Cache::has(self::userKey($user).'.queued');
    }

    /**
     * A queued count of the user that no worker started in time is made now,
     * within the user budget. Called before the count is shown.
     */
    public function settleUser(User $user): void
    {
        $key = self::userKey($user).'.queued';

        if ($this->waitedTooLong(Cache::get($key))) {
            Cache::forget($key);
            $this->scanUser($user);
        }
    }

    /**
     * Called by the job when the worker takes it.
     */
    public function startedUser(string $userKey): void
    {
        Cache::put($userKey.'.queued', self::STARTED, self::QUEUED_SECONDS);
    }

    /**
     * Called by the job when its count is done or given up.
     */
    public function forgetQueuedUser(string $userKey): void
    {
        Cache::forget($userKey.'.queued');
    }

    /**
     * The admin's count of every home: queued when the worker runs (true),
     * otherwise not started (false), so the caller counts in the request.
     */
    public function queueScan(): bool
    {
        if (! $this->workerRuns()) {
            return false;
        }

        if (Cache::add(self::QUEUED_KEY, now()->getTimestamp(), self::QUEUED_SECONDS)) {
            CountFileStorage::dispatch();
        }

        return true;
    }

    public function isScanning(): bool
    {
        return Cache::has(self::QUEUED_KEY);
    }

    /**
     * A queued count of every home that no worker started in time is made
     * now, within its budget.
     */
    public function settleScan(): void
    {
        if ($this->waitedTooLong(Cache::get(self::QUEUED_KEY))) {
            Cache::forget(self::QUEUED_KEY);
            $this->scan();
        }
    }

    public function startedScan(): void
    {
        Cache::put(self::QUEUED_KEY, self::STARTED, self::QUEUED_SECONDS);
    }

    private function waitedTooLong(mixed $queuedAt): bool
    {
        return is_int($queuedAt) && now()->getTimestamp() - $queuedAt > self::PICKUP_SECONDS;
    }

    public function forgetQueuedScan(): void
    {
        Cache::forget(self::QUEUED_KEY);
    }

    public function workerRuns(): bool
    {
        return app(WorkerStatus::class)->state() === WorkerStatus::RUNNING;
    }

    /**
     * @return array{bytes: int, files: int, users: int, complete: bool, trash_bytes: int, trash_files: int}
     */
    private function walk(float $deadline, int $checkEvery): array
    {
        $root = $this->storage->root();
        $bytes = 0;
        $files = 0;
        $users = 0;
        $seen = 0;
        $complete = true;

        if (! is_dir($root) || is_link($root)) {
            return ['bytes' => 0, 'files' => 0, 'users' => 0, 'complete' => true, 'trash_bytes' => 0, 'trash_files' => 0];
        }

        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $home) {
            /** @var \SplFileInfo $home */
            if ($home->getFilename() === FileStorage::META || ! FileStorage::isRootEntry($home->getFilename()) || $home->isLink() || ! $home->isDir()) {
                continue;
            }

            $tree = $this->tree($home->getPathname(), $deadline, $checkEvery, $seen);
            $bytes += $tree['bytes'];
            $files += $tree['files'];

            if ($tree['files'] > 0) {
                $users++;
            }

            if (! $tree['complete']) {
                $complete = false;

                break;
            }
        }

        return ['bytes' => $bytes, 'files' => $files, 'users' => $users, 'complete' => $complete, ...$this->trash()];
    }

    /**
     * What the trashes hold (PR 86), read from their manifests.
     *
     * @return array{trash_bytes: int, trash_files: int}
     */
    private function trash(): array
    {
        $total = (new FileTrash($this->storage))->totals();

        return ['trash_bytes' => $total['bytes'], 'trash_files' => $total['files']];
    }

    /**
     * The files under one folder, without following links, until the
     * deadline. $seen counts entries across calls, for the deadline check.
     *
     * @return array{bytes: int, files: int, complete: bool}
     */
    protected function tree(string $folder, float $deadline, int $checkEvery, int &$seen): array
    {
        $bytes = 0;
        $files = 0;
        $stack = [$folder];

        while ($stack !== []) {
            $directory = array_pop($stack);

            try {
                $entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
            } catch (UnexpectedValueException) {
                continue;
            }

            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                if (++$seen % $checkEvery === 0 && microtime(true) > $deadline) {
                    return ['bytes' => $bytes, 'files' => $files, 'complete' => false];
                }

                if ($entry->isLink()) {
                    continue;
                }

                if ($entry->isDir()) {
                    $stack[] = $entry->getPathname();

                    continue;
                }

                if ($entry->isFile()) {
                    try {
                        $bytes += $entry->getSize();
                        $files++;
                    } catch (RuntimeException) {
                        // Deleted while it was being counted.
                    }
                }
            }
        }

        return ['bytes' => $bytes, 'files' => $files, 'complete' => true];
    }
}
