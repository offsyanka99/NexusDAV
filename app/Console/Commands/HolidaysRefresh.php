<?php

namespace App\Console\Commands;

use App\Models\ScheduledTaskRun;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\HolidaysRefreshTask;
use Illuminate\Console\Command;

/**
 * Keeps holiday calendars current (PR 55, planned as PR 43): one whose range
 * ends before three years ahead, or that was made with older holiday data
 * or an older generator, is made again. A refresh writes only the events
 * that differ. Run by the web container at each start (--start-up) and
 * monthly as a scheduled task (PR 73); each run is in the task's history.
 */
class HolidaysRefresh extends Command
{
    protected $signature = 'nexusdav:holidays-refresh {--start-up : Recorded as the start-up run}';

    protected $description = 'Extend holiday calendars to three years ahead and remake those made with older holiday data';

    public function handle(ScheduledTaskRunner $runner): int
    {
        $run = $runner->runNow(new HolidaysRefreshTask, $this->option('start-up') ? ScheduledTaskRun::TRIGGER_START_UP : ScheduledTaskRun::TRIGGER_MANUAL);
        $parameters = $run->summary_parameters ?? [];

        if ($run->status === ScheduledTaskRun::SKIPPED) {
            $this->line('Holiday calendars: another refresh is still running.');

            return self::SUCCESS;
        }

        if ($run->status === ScheduledTaskRun::FAILED) {
            $this->error('Holiday calendars could not be refreshed ('.$run->summary.').');

            return self::FAILURE;
        }

        $this->line(sprintf('Holiday calendars: %d refreshed, %d up to date, %d failed.', (int) ($parameters['count'] ?? 0), (int) ($parameters['current'] ?? 0), (int) ($parameters['failed'] ?? 0)));

        return (int) ($parameters['failed'] ?? 0) === 0 ? self::SUCCESS : self::FAILURE;
    }
}
