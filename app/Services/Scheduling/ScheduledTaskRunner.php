<?php

namespace App\Services\Scheduling;

use App\Jobs\RunScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides when a task is due and runs it (PR 71).
 *
 * A task is due when the latest time its schedule names is after the last
 * time it was queued. On time it is "scheduled"; when the worker was down at
 * that time it is made once at the next check ("catch-up"), however many
 * times were missed. A task that is Off is never due. While a run of a task
 * is queued or running, the task is not queued again, and a lock per task
 * keeps two runs from overlapping.
 */
class ScheduledTaskRunner
{
    /**
     * A due time this close to now is on time; older is a catch-up.
     */
    private const ON_TIME_SECONDS = 120;

    /**
     * A queued run the worker never took (its job was lost) stops blocking
     * the task after this long.
     */
    private const QUEUED_STALE_SECONDS = 86400;

    public function __construct(private SettingsService $settings) {}

    public function expression(ScheduledTask $task): string
    {
        $value = $this->settings->get($task->settingKey());

        return is_string($value) ? $value : CronSchedule::OFF;
    }

    public function isLocked(ScheduledTask $task): bool
    {
        return $this->settings->isLocked($task->settingKey());
    }

    public function next(ScheduledTask $task, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        return CronSchedule::next($this->expression($task), $now ?? CarbonImmutable::now());
    }

    /**
     * The trigger to run the task with now, or null when it is not due.
     */
    public function due(ScheduledTask $task, ?CarbonImmutable $now = null): ?string
    {
        $now ??= CarbonImmutable::now();
        $previous = CronSchedule::previous($this->expression($task), $now);

        if ($previous === null) {
            return null;
        }

        $latest = $this->latest($task);

        if ($latest !== null && ! $latest->isFinished() && ! $this->abandonIfStale($task, $latest, $now)) {
            return null;
        }

        if ($latest !== null && $latest->queued_at->greaterThanOrEqualTo($previous)) {
            return null;
        }

        return $previous->diffInSeconds($now) <= self::ON_TIME_SECONDS ? ScheduledTaskRun::TRIGGER_SCHEDULED : ScheduledTaskRun::TRIGGER_CATCH_UP;
    }

    /**
     * Queues every due task, one job each. Called from the worker's loop
     * about once a minute; a lock keeps two workers from queueing a task
     * twice.
     *
     * @return list<string> the keys of the tasks queued
     */
    public function dispatchDue(?CarbonImmutable $now = null): array
    {
        $lock = Cache::lock('nexusdav:scheduled-tasks:dispatch', 55);

        if (! $lock->get()) {
            return [];
        }

        try {
            // The worker's process outlives saves in the panel.
            $this->settings->reload();
            $queued = [];

            foreach (ScheduledTasks::all() as $task) {
                $trigger = $this->due($task, $now);

                if ($trigger !== null) {
                    $this->queue($task, $trigger);
                    $queued[] = $task->key();
                }
            }

            return $queued;
        } finally {
            $lock->release();
        }
    }

    /**
     * Runs every due task now, in this process: for a host cron without the
     * worker (`nexusdav:schedule-run --due`).
     *
     * @return list<ScheduledTaskRun>
     */
    public function runDue(?CarbonImmutable $now = null): array
    {
        $runs = [];

        foreach (ScheduledTasks::all() as $task) {
            $trigger = $this->due($task, $now);

            if ($trigger !== null) {
                $runs[] = $this->runNow($task, $trigger);
            }
        }

        return $runs;
    }

    /**
     * Hands the task to the worker. Null when a run of it is already
     * queued or running.
     */
    public function queue(ScheduledTask $task, string $trigger): ?ScheduledTaskRun
    {
        if ($this->isBusy($task)) {
            return null;
        }

        $run = $this->record($task, $trigger);
        RunScheduledTask::dispatch($task->key(), $run->id);

        return $run;
    }

    /**
     * Runs the task in this process and returns the finished run.
     */
    public function runNow(ScheduledTask $task, string $trigger): ScheduledTaskRun
    {
        $run = $this->record($task, $trigger);
        $this->execute($task, $run);

        return $run->refresh();
    }

    public function isBusy(ScheduledTask $task): bool
    {
        $latest = $this->latest($task);

        return $latest !== null && ! $latest->isFinished() && ! $this->abandonIfStale($task, $latest, CarbonImmutable::now());
    }

    public function execute(ScheduledTask $task, ScheduledTaskRun $run): void
    {
        $lock = Cache::lock('nexusdav:scheduled-task:'.$task->key(), $task->timeout() + 60);

        if (! $lock->get()) {
            $this->finish($run, ScheduledTaskRun::SKIPPED, ScheduledTaskRun::REASON_OVERLAP);

            return;
        }

        $run->forceFill(['status' => ScheduledTaskRun::RUNNING, 'started_at' => CarbonImmutable::now()])->save();
        $started = hrtime(true);

        try {
            $outcome = $task->run();
            $this->finish($run, $outcome->status, $outcome->summary, $outcome->parameters, $started);
            Log::info('Scheduled task ran', ['task' => $task->key(), 'trigger' => $run->trigger, 'status' => $outcome->status, 'duration_ms' => $run->duration_ms]);
        } catch (Throwable $exception) {
            $this->finish($run, ScheduledTaskRun::FAILED, class_basename($exception), [], $started);
            Log::warning('Scheduled task failed', ['task' => $task->key(), 'trigger' => $run->trigger, 'exception' => $exception::class]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Marks a run that ended outside execute() (the worker stopped it) as
     * failed, unless it already has a result.
     */
    public function abandon(int $runId, string $summary): void
    {
        $run = ScheduledTaskRun::query()->find($runId);

        if ($run !== null && ! $run->isFinished()) {
            $this->finish($run, ScheduledTaskRun::FAILED, $summary);
            Log::warning('Scheduled task failed', ['task' => $run->task, 'trigger' => $run->trigger, 'exception' => $summary]);
        }
    }

    public function latest(ScheduledTask $task): ?ScheduledTaskRun
    {
        return ScheduledTaskRun::query()->where('task', $task->key())->orderByDesc('id')->first();
    }

    public function lastFinished(ScheduledTask $task): ?ScheduledTaskRun
    {
        return ScheduledTaskRun::query()
            ->where('task', $task->key())
            ->whereNotIn('status', [ScheduledTaskRun::QUEUED, ScheduledTaskRun::RUNNING])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * How many tasks' last finished run failed.
     */
    public function failedLastRuns(): int
    {
        $failed = 0;

        foreach (ScheduledTasks::all() as $task) {
            $failed += $this->lastFinished($task)?->status === ScheduledTaskRun::FAILED ? 1 : 0;
        }

        return $failed;
    }

    /**
     * @return list<ScheduledTaskRun>
     */
    public function history(ScheduledTask $task): array
    {
        return array_values(ScheduledTaskRun::query()->where('task', $task->key())->orderByDesc('id')->limit(ScheduledTaskRun::KEEP)->get()->all());
    }

    private function record(ScheduledTask $task, string $trigger): ScheduledTaskRun
    {
        return ScheduledTaskRun::query()->create([
            'task' => $task->key(),
            'trigger' => $trigger,
            'status' => ScheduledTaskRun::QUEUED,
            'queued_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * @param  array<string, int|float|string>  $parameters
     */
    private function finish(ScheduledTaskRun $run, string $status, string $summary, array $parameters = [], ?int $started = null): void
    {
        $run->forceFill([
            'status' => $status,
            'summary' => mb_substr($summary, 0, 255),
            'summary_parameters' => $parameters === [] ? null : $parameters,
            'finished_at' => CarbonImmutable::now(),
            'duration_ms' => $started === null ? null : (int) min(4294967295, intdiv(hrtime(true) - $started, 1_000_000)),
        ])->save();

        $this->prune($run->task);
    }

    /**
     * A queued run whose job was lost, or a running one the worker was
     * stopped in, is marked failed so the task can run again.
     */
    private function abandonIfStale(ScheduledTask $task, ScheduledTaskRun $run, CarbonImmutable $now): bool
    {
        $stale = $run->status === ScheduledTaskRun::QUEUED
            ? $run->queued_at->lessThan($now->subSeconds(self::QUEUED_STALE_SECONDS))
            : ($run->started_at ?? $run->queued_at)->lessThan($now->subSeconds($task->timeout() + 300));

        if ($stale) {
            $this->finish($run, ScheduledTaskRun::FAILED, $run->status === ScheduledTaskRun::QUEUED ? ScheduledTaskRun::REASON_NEVER_STARTED : ScheduledTaskRun::REASON_STOPPED);
        }

        return $stale;
    }

    private function prune(string $task): void
    {
        $keep = ScheduledTaskRun::query()->where('task', $task)->orderByDesc('id')->limit(ScheduledTaskRun::KEEP)->pluck('id')->all();

        if (count($keep) === ScheduledTaskRun::KEEP) {
            ScheduledTaskRun::query()->where('task', $task)->where('id', '<', min($keep))->delete();
        }
    }
}
