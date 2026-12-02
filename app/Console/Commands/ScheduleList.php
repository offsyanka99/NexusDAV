<?php

namespace App\Console\Commands;

use App\Services\Scheduling\CronSchedule;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks;
use Illuminate\Console\Command;

/**
 * Lists the scheduled tasks with their schedule, next run and last result
 * (PR 71). Times are in the server time zone.
 */
class ScheduleList extends Command
{
    protected $signature = 'nexusdav:schedule-list';

    protected $description = 'List the scheduled tasks, their schedule, next run and last result';

    public function handle(ScheduledTaskRunner $runner): int
    {
        $rows = [];

        foreach (ScheduledTasks::all() as $task) {
            $expression = $runner->expression($task);
            $last = $runner->latest($task);
            $next = $runner->next($task);

            $rows[] = [
                $task->key(),
                $expression === CronSchedule::OFF ? 'off' : $expression,
                $runner->isLocked($task) ? $task->envName() : 'panel',
                $next?->setTimezone(CronSchedule::zone())->format('Y-m-d H:i') ?? '-',
                $last === null ? 'never' : $last->status.' '.$last->queued_at->setTimezone(CronSchedule::zone())->format('Y-m-d H:i'),
            ];
        }

        if ($rows === []) {
            $this->line('No scheduled tasks.');

            return self::SUCCESS;
        }

        $this->table(['Task', 'Schedule', 'Set by', 'Next run ('.CronSchedule::zone().')', 'Last run'], $rows);

        return self::SUCCESS;
    }
}
