<?php

namespace App\Listeners;

use App\Services\ResetFlag;
use App\Services\Scheduling\ScheduledTaskRunner;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The scheduler's clock (PR 71): on the queue worker's loop, at most once a
 * minute, queues the scheduled tasks that are due. Not during a factory
 * reset. A failure is logged and never stops the worker.
 */
class DispatchScheduledTasks
{
    public const INTERVAL_SECONDS = 60;

    private static ?float $lastCheck = null;

    public function __construct(private ResetFlag $flag) {}

    public function handle(Looping $event): void
    {
        $now = microtime(true);

        if (self::$lastCheck !== null && $now - self::$lastCheck < self::INTERVAL_SECONDS) {
            return;
        }

        if ($this->flag->active()) {
            return;
        }

        self::$lastCheck = $now;

        try {
            app(ScheduledTaskRunner::class)->dispatchDue();
        } catch (Throwable $exception) {
            Log::warning('Scheduled tasks could not be checked', ['exception' => $exception::class]);
        }
    }

    public static function reset(): void
    {
        self::$lastCheck = null;
    }
}
