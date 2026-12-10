<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use Illuminate\Support\Facades\DB;

/**
 * Deletes failed jobs older than MAX_AGE_DAYS, so failed_jobs does not grow
 * without end. Newer ones stay on Diagnostics to retry or delete.
 */
class PruneFailedJobsTask extends ScheduledTask
{
    public const MAX_AGE_DAYS = 30;

    public function key(): string
    {
        return 'prune-failed-jobs';
    }

    public function label(): string
    {
        return __('Remove old failed jobs');
    }

    public function description(): string
    {
        return __('Deletes failed background jobs older than 30 days.');
    }

    public function defaultSchedule(): string
    {
        return '50 2 * * *';
    }

    public function run(): TaskOutcome
    {
        $removed = DB::table('failed_jobs')->where('failed_at', '<', now()->subDays(self::MAX_AGE_DAYS))->delete();

        return TaskOutcome::ok(':count failed job removed.|:count failed jobs removed.', ['count' => $removed]);
    }
}
