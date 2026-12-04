<?php

namespace App\Services;

use App\Support\DatabaseHealth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The health of the server as the Dashboard and Diagnostics show it (PR 94):
 * the database, the disk that holds the data, and the queue. GET /health
 * stays the database only.
 */
class ServerHealth
{
    public const OK = 'ok';

    public const LOW = 'low';

    public const UNAVAILABLE = 'unavailable';

    public function databaseIsUp(): bool
    {
        return app(DatabaseHealth::class)->isUp();
    }

    /**
     * Low below twice Keep this much free space; never low when that is 0.
     *
     * @return array{state: string, free: int|null, total: int|null}
     */
    public function disk(): array
    {
        $volume = app(FileUsage::class)->volume();

        if ($volume === null) {
            return ['state' => self::UNAVAILABLE, 'free' => null, 'total' => null];
        }

        return ['state' => self::spaceIsLow($volume['free']) ? self::LOW : self::OK, 'free' => $volume['free'], 'total' => $volume['total']];
    }

    public static function keepBytes(): int
    {
        return max(0, (int) app(SettingsService::class)->get('files_min_free_mb')) * 1024 * 1024;
    }

    public static function spaceIsLow(int $free): bool
    {
        $keep = self::keepBytes();

        return $keep > 0 && $free < 2 * $keep;
    }

    /**
     * The worker's state, and the jobs waiting and failed (null when the
     * database cannot be read).
     *
     * @return array{state: string, waiting: int|null, failed: int|null}
     */
    public function queue(): array
    {
        try {
            return ['state' => app(WorkerStatus::class)->state(), 'waiting' => $this->waitingJobs(), 'failed' => DB::table('failed_jobs')->count()];
        } catch (Throwable) {
            return ['state' => WorkerStatus::NEVER, 'waiting' => null, 'failed' => null];
        }
    }

    /**
     * Jobs due now. An email reminder waits in the queue until its time
     * (PR 99) and is not counted before then.
     */
    public function waitingJobs(): int
    {
        return DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->count();
    }
}
