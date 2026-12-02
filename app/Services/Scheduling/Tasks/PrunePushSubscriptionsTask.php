<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Push\PushSubscriptions;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Deletes expired WebDAV-Push subscriptions and those removed more than an
 * hour ago (PR 74). It used to run inside each push delivery job.
 */
class PrunePushSubscriptionsTask extends ScheduledTask
{
    public function key(): string
    {
        return 'prune-push-subscriptions';
    }

    public function label(): string
    {
        return __('Remove expired push subscriptions');
    }

    public function description(): string
    {
        return __('Deletes WebDAV-Push subscriptions that expired or were removed.');
    }

    public function defaultSchedule(): string
    {
        return '15 2 * * *';
    }

    public function run(): TaskOutcome
    {
        return TaskOutcome::ok(':count push subscription removed.|:count push subscriptions removed.', ['count' => app(PushSubscriptions::class)->prune()]);
    }
}
