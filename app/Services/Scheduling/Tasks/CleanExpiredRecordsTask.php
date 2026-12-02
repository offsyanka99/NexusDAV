<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use Illuminate\Support\Facades\DB;

/**
 * Deletes rows nothing else removes (PR 74): DAV locks whose timeout passed
 * (sabre ignores them but keeps the rows) and push_outbox rows older than a
 * day, whose job was lost. Expired and revoked app passwords stay: they are
 * shown as such until the user or an admin deletes them.
 */
class CleanExpiredRecordsTask extends ScheduledTask
{
    public const OUTBOX_MAX_AGE_SECONDS = 86400;

    public function key(): string
    {
        return 'clean-expired-records';
    }

    public function label(): string
    {
        return __('Remove expired records');
    }

    public function description(): string
    {
        return __('Deletes expired DAV locks and push messages that were never sent.');
    }

    public function defaultSchedule(): string
    {
        return '45 2 * * *';
    }

    public function run(): TaskOutcome
    {
        $now = time();
        $locks = DB::table('locks')->whereRaw('created + timeout < ?', [$now])->delete();
        $outbox = DB::table('push_outbox')->where('created_at', '<', now()->subSeconds(self::OUTBOX_MAX_AGE_SECONDS))->delete();

        return TaskOutcome::ok(':count expired lock and :outbox unsent push messages removed.|:count expired locks and :outbox unsent push messages removed.', ['count' => $locks, 'outbox' => $outbox]);
    }
}
