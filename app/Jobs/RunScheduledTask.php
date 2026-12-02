<?php

namespace App\Jobs;

use App\Models\ScheduledTaskRun;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Runs one queued run of a scheduled task on the worker (PR 71). One try:
 * a failure is recorded in the history and the task waits for its next
 * time. The task's own timeout replaces the worker's --timeout; the queue's
 * retry_after is above every task's timeout, so a long run is never handed
 * out twice. The worker pauses during a factory reset and reloads the saved
 * settings before the job (PauseWorkerWhileResetting, ReloadSettingsForJob).
 */
class RunScheduledTask implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public string $task, public int $runId)
    {
        $this->timeout = ScheduledTasks::find($task)?->timeout() ?? ScheduledTask::DEFAULT_TIMEOUT;
    }

    public function handle(ScheduledTaskRunner $runner): void
    {
        $run = ScheduledTaskRun::query()->find($this->runId);

        // A factory reset removed the history while the job waited.
        if ($run === null || $run->isFinished()) {
            return;
        }

        $task = ScheduledTasks::find($this->task);

        if ($task === null) {
            $runner->abandon($this->runId, ScheduledTaskRun::REASON_UNKNOWN_TASK);

            return;
        }

        $runner->execute($task, $run);
    }

    public function failed(?Throwable $exception): void
    {
        app(ScheduledTaskRunner::class)->abandon(
            $this->runId,
            $exception instanceof TimeoutExceededException ? ScheduledTaskRun::REASON_TIMEOUT : ($exception === null ? ScheduledTaskRun::REASON_STOPPED : class_basename($exception)),
        );
    }
}
