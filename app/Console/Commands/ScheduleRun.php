<?php

namespace App\Console\Commands;

use App\Models\ScheduledTaskRun;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use Illuminate\Console\Command;

/**
 * Runs scheduled tasks in this process (PR 71): one task now (--task), or
 * every task that is due (--due), for a server without the queue worker,
 * called from a host cron every few minutes. Each run is recorded in the
 * history like a run on the worker.
 */
class ScheduleRun extends Command
{
    protected $signature = 'nexusdav:schedule-run {--task= : Run this task now} {--due : Run every task that is due}';

    protected $description = 'Run a scheduled task now, or every scheduled task that is due';

    public function handle(ScheduledTaskRunner $runner): int
    {
        $key = $this->option('task');

        if (is_string($key) && $key !== '') {
            $task = ScheduledTasks::find($key);

            if ($task === null) {
                $this->error('Unknown task. See nexusdav:schedule-list.');

                return self::FAILURE;
            }

            if ($runner->isBusy($task)) {
                $this->error('A run of this task is already queued or running.');

                return self::FAILURE;
            }

            return $this->report([$runner->runNow($task, ScheduledTaskRun::TRIGGER_MANUAL)]);
        }

        if ($this->option('due')) {
            return $this->report($runner->runDue());
        }

        $this->error('Give --task=<key> or --due.');

        return self::FAILURE;
    }

    /**
     * @param  list<ScheduledTaskRun>  $runs
     */
    private function report(array $runs): int
    {
        if ($runs === []) {
            $this->line('Nothing is due.');

            return self::SUCCESS;
        }

        foreach ($runs as $run) {
            $this->line(sprintf('%s: %s (%s). %s', $run->task, $run->status, $run->trigger, (string) $run->summaryText()));
        }

        return collect($runs)->contains(fn (ScheduledTaskRun $run): bool => $run->status === ScheduledTaskRun::FAILED) ? self::FAILURE : self::SUCCESS;
    }
}
