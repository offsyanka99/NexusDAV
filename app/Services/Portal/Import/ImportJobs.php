<?php

namespace App\Services\Portal\Import;

use App\Jobs\RunPortalImport;
use App\Models\PortalImport;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\PortalLog;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Queues a large import and runs it on the worker (PR 83). The file is
 * copied under `.meta/<username>/imports/<id>/body`, on the shared files
 * volume, so the worker and a deleted user's cleanup both see it. One
 * import at a time per user. A day after the last change, an import the
 * worker never finished is closed and its file is removed.
 */
final class ImportJobs
{
    /**
     * A queued import the worker has not started after this many seconds
     * was never started.
     */
    public const QUEUED_STALE_SECONDS = 86400;

    /**
     * Lets a test cancel between batches. Null in production.
     */
    public ?Closure $betweenBatches = null;

    public function __construct(private FileStorage $storage) {}

    /**
     * Under the database queue's retry_after, including when this process's
     * own queue is sync (that connection has no retry_after).
     */
    public static function timeout(): int
    {
        $retry = (int) config('queue.connections.database.retry_after', 900);

        return max(60, $retry - 60);
    }

    public function queue(User $user, CollectionRef $ref, string $source, int $bytes, bool $replace): PortalImport
    {
        $this->abandonStale();

        // The user row lock keeps two requests from both passing the check.
        $run = DB::transaction(function () use ($user, $ref, $bytes, $replace): PortalImport {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($this->active($user) !== null) {
                throw new InvalidItem('An import is already running.');
            }

            return PortalImport::query()->create([
                'user_id' => $user->getKey(),
                'type' => $ref->type,
                'collection_id' => $ref->id,
                'collection_name' => mb_substr($ref->name, 0, 255),
                'replace' => $replace,
                'status' => PortalImport::QUEUED,
                'cancel' => false,
                'bytes' => $bytes,
                'processed' => 0,
                'queued_at' => CarbonImmutable::now(),
            ]);
        });

        try {
            $this->store($run, $user, $source, $bytes);
        } catch (Throwable $exception) {
            $run->delete();
            $this->deleteDirectory($user, $run->id);

            throw $exception;
        }

        RunPortalImport::dispatch($run->id);

        return $run;
    }

    /**
     * Claims the import and writes it. A second delivery, after a worker
     * died mid-import, closes it instead of writing the file again.
     */
    public function execute(PortalImport $run): void
    {
        $claimed = PortalImport::query()->whereKey($run->id)->where('status', PortalImport::QUEUED)->update([
            'status' => PortalImport::RUNNING,
            'started_at' => CarbonImmutable::now(),
        ]);
        $run->refresh();

        if ($claimed !== 1) {
            if ($run->status === PortalImport::RUNNING) {
                $this->finish($run, PortalImport::FAILED, PortalImport::REASON_STOPPED);
            }

            return;
        }

        if ($run->cancel) {
            $this->finish($run, PortalImport::CANCELLED, null);

            return;
        }

        $user = User::query()->find($run->user_id);

        if ($user === null) {
            $this->finish($run, PortalImport::FAILED, PortalImport::REASON_STOPPED);

            return;
        }

        $stream = @fopen($this->directory($user, $run->id).'/body', 'rb');

        if ($stream === false) {
            $this->finish($run, PortalImport::FAILED, PortalImport::REASON_STOPPED);

            return;
        }

        $import = app(CollectionImport::class);
        $import->afterBatch = function (ImportResult $result) use ($run): void {
            $run->forceFill([
                'processed' => $result->total(),
                'result' => $result->toArray(),
            ])->save();
            $run->refresh();

            if ($this->betweenBatches !== null) {
                ($this->betweenBatches)($run);
                $run->refresh();
            }

            if ($run->cancel) {
                throw new ImportCancelled;
            }
        };

        try {
            $result = $run->type === CollectionRef::CALENDAR
                ? $import->calendar($user, $run->collection_id, $stream, $run->replace)
                : $import->addressBook($user, $run->collection_id, $stream, $run->replace);

            $run->forceFill([
                'processed' => $result->total(),
                'result' => $result->toArray(),
            ])->save();
            PortalLog::info('Portal import', [
                'username' => $user->username,
                'type' => $run->type,
                'added' => $result->added,
                'replaced' => $result->replaced,
                'skipped' => $result->skipped,
                'not_held' => $result->notHeld,
                'refused' => $result->refusedCount,
            ]);
            $this->finish($run, PortalImport::FINISHED, null);
        } catch (ImportCancelled) {
            $this->finish($run, PortalImport::CANCELLED, null);
        } catch (PortalException $exception) {
            $this->finish($run, PortalImport::FAILED, $exception->getMessage());
        } catch (Throwable $exception) {
            Log::warning('Portal import failed.', ['exception' => $exception::class]);
            $this->finish($run, PortalImport::FAILED, class_basename($exception));
        } finally {
            fclose($stream);
        }
    }

    /**
     * The worker stopped while this import was still open. A row the import
     * already closed stays as it is.
     */
    public function stopped(int $id, string $reason): void
    {
        $run = PortalImport::query()->find($id);

        if ($run === null || $run->isFinished()) {
            return;
        }

        $this->finish($run, PortalImport::FAILED, $reason);
    }

    /**
     * Cancel closes a queued import at once. A running one stops after the
     * batch it is on; what is already written stays.
     */
    public function cancel(PortalImport $run): PortalImport
    {
        $closed = PortalImport::query()->whereKey($run->id)->where('status', PortalImport::QUEUED)->update([
            'cancel' => true,
            'status' => PortalImport::CANCELLED,
            'finished_at' => CarbonImmutable::now(),
        ]);

        if ($closed === 1) {
            $run->refresh();
            $user = User::query()->find($run->user_id);

            if ($user !== null) {
                $this->deleteDirectory($user, $run->id);
            }

            $this->prune($run);

            return $run;
        }

        PortalImport::query()->whereKey($run->id)->where('status', PortalImport::RUNNING)->update(['cancel' => true]);
        $run->refresh();

        return $run;
    }

    public function finish(PortalImport $run, string $status, ?string $summary): void
    {
        if ($run->isFinished()) {
            return;
        }

        $run->forceFill([
            'status' => $status,
            'summary' => $summary === null || $summary === '' ? null : mb_substr($summary, 0, 255),
            'finished_at' => CarbonImmutable::now(),
        ])->save();

        $user = User::query()->find($run->user_id);

        if ($user !== null) {
            $this->deleteDirectory($user, $run->id);
        }

        $this->prune($run);
    }

    public function active(User $user): ?PortalImport
    {
        return PortalImport::query()
            ->where('user_id', $user->getKey())
            ->whereIn('status', [PortalImport::QUEUED, PortalImport::RUNNING])
            ->orderByDesc('id')
            ->first();
    }

    public function abandonStale(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $runningBefore = $now->subSeconds(self::timeout() + 300);
        $queuedBefore = $now->subSeconds(self::QUEUED_STALE_SECONDS);

        $running = PortalImport::query()
            ->where('status', PortalImport::RUNNING)
            ->where(function (Builder $query) use ($runningBefore): void {
                $query->where('started_at', '<', $runningBefore)->orWhereNull('started_at');
            })
            ->pluck('id');

        foreach ($running as $id) {
            $run = PortalImport::query()->find($id);

            if ($run !== null && $run->status === PortalImport::RUNNING) {
                $this->finish($run, PortalImport::FAILED, PortalImport::REASON_STOPPED);
            }
        }

        $queued = PortalImport::query()
            ->where('status', PortalImport::QUEUED)
            ->where('queued_at', '<', $queuedBefore)
            ->pluck('id');

        foreach ($queued as $id) {
            $run = PortalImport::query()->find($id);

            if ($run !== null && $run->status === PortalImport::QUEUED) {
                $this->finish($run, PortalImport::FAILED, PortalImport::REASON_NEVER_STARTED);
            }
        }
    }

    /**
     * Import files left under `.meta` with no import still queued or running,
     * a day after they were written. Stale rows are closed first, so a job
     * that has been waiting almost a day still has its file.
     *
     * @return array{files: int, folders: int, failed: int}
     */
    public function cleanLeftovers(?int $now = null): array
    {
        $counts = ['files' => 0, 'folders' => 0, 'failed' => 0];

        try {
            $this->abandonStale($now === null ? null : CarbonImmutable::createFromTimestamp($now));
            $this->sweep($now ?? time(), $counts);
        } catch (Throwable) {
            $counts['failed']++;
        }

        return $counts;
    }

    /**
     * @param  array{files: int, folders: int, failed: int}  $counts
     */
    private function sweep(int $now, array &$counts): void
    {
        $meta = $this->storage->root().'/'.FileStorage::META;

        if (is_link($meta) || ! is_dir($meta)) {
            return;
        }

        $active = [];

        foreach (PortalImport::query()->whereIn('status', [PortalImport::QUEUED, PortalImport::RUNNING])->pluck('id') as $id) {
            $active[(string) $id] = true;
        }

        $cutoff = $now - self::QUEUED_STALE_SECONDS;

        foreach (glob($meta.'/*/imports/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (is_link($directory) || isset($active[basename($directory)])) {
                continue;
            }

            $mtime = filemtime($directory);

            if ($mtime === false || $mtime > $cutoff) {
                continue;
            }

            $files = is_file($directory.'/body') ? 1 : 0;

            try {
                $this->storage->deleteTree($directory);
                $counts['folders']++;
                $counts['files'] += $files;
            } catch (Throwable) {
                $counts['failed']++;
            }
        }
    }

    private function store(PortalImport $run, User $user, string $source, int $bytes): void
    {
        $directory = $this->directory($user, $run->id);
        $this->storage->makeDirectory($directory, true);
        $from = @fopen($source, 'rb');
        $to = @fopen($directory.'/body', 'xb');

        if ($from === false || $to === false) {
            if (is_resource($from)) {
                fclose($from);
            }

            if (is_resource($to)) {
                fclose($to);
            }

            throw new InvalidItem('There is not enough free space on the server.');
        }

        try {
            $copied = stream_copy_to_stream($from, $to);
        } finally {
            fclose($from);
            fclose($to);
        }

        if ($copied !== $bytes) {
            throw new InvalidItem('There is not enough free space on the server.');
        }
    }

    private function directory(User $user, int $id): string
    {
        $username = (string) $user->username;

        if (preg_match(User::USERNAME_PATTERN, $username) !== 1 || $id < 1) {
            throw new RuntimeException('Not a valid import directory.');
        }

        return $this->storage->root().'/'.FileStorage::META.'/'.$username.'/imports/'.$id;
    }

    private function deleteDirectory(User $user, int $id): void
    {
        $directory = $this->directory($user, $id);

        if (is_link($directory) || ! file_exists($directory)) {
            return;
        }

        $this->storage->deleteTree($directory);
    }

    private function prune(PortalImport $run): void
    {
        $keep = PortalImport::query()->where('user_id', $run->user_id)->orderByDesc('id')->limit(PortalImport::KEEP)->pluck('id');

        if ($keep->count() < PortalImport::KEEP) {
            return;
        }

        PortalImport::query()
            ->where('user_id', $run->user_id)
            ->whereKeyNot($keep)
            ->whereNotIn('status', [PortalImport::QUEUED, PortalImport::RUNNING])
            ->delete();
    }
}
