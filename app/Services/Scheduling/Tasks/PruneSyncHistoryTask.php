<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Dav\SyncHistoryPruner;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Deletes calendar and address book change rows older than the retention
 * setting, in batches (PR 74). It used to run inside DAV writes. A client
 * whose sync token is older than what is kept is told to sync again, as
 * before.
 */
class PruneSyncHistoryTask extends ScheduledTask
{
    public function key(): string
    {
        return 'prune-sync-history';
    }

    public function label(): string
    {
        return __('Remove old sync history');
    }

    public function description(): string
    {
        return __('Deletes calendar and address book changes older than Keep sync history for. Devices with an older sync state sync again in full.');
    }

    public function defaultSchedule(): string
    {
        return '30 2 * * *';
    }

    public function run(): TaskOutcome
    {
        return TaskOutcome::ok(':count sync history entry removed.|:count sync history entries removed.', ['count' => app(SyncHistoryPruner::class)->pruneAll()]);
    }
}
