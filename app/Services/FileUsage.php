<?php

namespace App\Services;

use App\Jobs\CountFileStorage;
use App\Jobs\CountUserStorage;
use App\Models\User;
use App\Services\Dav\DiskSpace;
use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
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

    private const USER_KEY = 'nexusdav.files.usage.user.';

    private const SINCE_BYTES = '.since.bytes';

    private const SINCE_FILES = '.since.files';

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
     */
    public function scan(float $budgetSeconds = self::BUDGET_SECONDS, int $checkEvery = self::CHECK_EVERY): ?array
    {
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
     * The cache key of one user's count: the id and when the account was
     * made, so a new user who gets a deleted user's id (SQLite can reuse it)
     * never sees that user's count.
     */
    public static function userKey(User $user): string
    {
        return self::USER_KEY.$user->getKey().'.'.($user->created_at?->getTimestamp() ?? 0);
    }

    /**
     * The last count of one user's files (the portal's Storage card). Null
     * until one has run.
     *
     * @return array{bytes: int, files: int, counted_at: int, complete: bool}|null
     */
    public function lastForUser(User $user): ?array
    {
        $value = Cache::get(self::userKey($user));

        return is_array($value) && isset($value['bytes'], $value['files'], $value['counted_at'], $value['complete']) ? $value : null;
    }

    /**
     * The last count with the changes recorded since (recordUserChange()),
     * for the quota and the Storage card. Null until one count has run.
     *
     * @return array{bytes: int, files: int, counted_at: int, complete: bool}|null
     */
    public function currentForUser(User $user): ?array
    {
        $last = $this->lastForUser($user);

        if ($last === null) {
            return null;
        }

        $last['bytes'] = max(0, $last['bytes'] + (int) Cache::get(self::userKey($user).self::SINCE_BYTES, 0));
        $last['files'] = max(0, $last['files'] + (int) Cache::get(self::userKey($user).self::SINCE_FILES, 0));

        return $last;
    }

    /**
     * Adds a change of the user's files (negative for a delete) to the running
     * total kept until the next count.
     */
    public function recordUserChange(User $user, int $bytes, int $files): void
    {
        foreach ([self::SINCE_BYTES => $bytes, self::SINCE_FILES => $files] as $suffix => $change) {
            if ($change === 0) {
                continue;
            }

            $key = self::userKey($user).$suffix;
            Cache::add($key, 0);
            Cache::increment($key, $change);
        }
    }

    /**
     * Counts one user's files and keeps the result, within the budget; the
     * last count when another count of theirs is running.
     *
     * @return array{bytes: int, files: int, counted_at: int, complete: bool}|null
     */
    public function scanUser(User $user, float $budgetSeconds = self::USER_BUDGET_SECONDS, int $checkEvery = self::CHECK_EVERY): ?array
    {
        $home = $this->storage->homePath((string) $user->username);
        $lock = Cache::lock(self::userKey($user).'.scan', (int) ceil($budgetSeconds) + 60);

        if (! $lock->get()) {
            return $this->currentForUser($user);
        }

        try {
            // A change during the walk may be counted twice until the next count; never missed.
            Cache::forget(self::userKey($user).self::SINCE_BYTES);
            Cache::forget(self::userKey($user).self::SINCE_FILES);
            $seen = 0;
            $tree = is_dir($home) && ! is_link($home)
                ? $this->tree($home, microtime(true) + $budgetSeconds, max(1, $checkEvery), $seen)
                : ['bytes' => 0, 'files' => 0, 'complete' => true];
            $result = [...$tree, 'counted_at' => time()];
            Cache::forever(self::userKey($user), $result);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * The user's count when the worker is not running: made now within the
     * budget. With the worker, a count is queued (once at a time) and null
     * is returned; isCountingUser() says it is on its way.
     *
     * @return array{bytes: int, files: int, counted_at: int, complete: bool}|null
     */
    public function requestUserCount(User $user, float $fallbackBudget): ?array
    {
        if (! $this->workerRuns()) {
            return $this->scanUser($user, $fallbackBudget);
        }

        if (Cache::add(self::userKey($user).'.queued', now()->getTimestamp(), self::QUEUED_SECONDS)) {
            CountUserStorage::dispatch((int) $user->getKey(), self::userKey($user));
        }

        return null;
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
            if (in_array($home->getFilename(), [FileStorage::UPLOADS, FileStorage::META], true) || $home->isLink() || ! $home->isDir()) {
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
    private function tree(string $folder, float $deadline, int $checkEvery, int &$seen): array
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
