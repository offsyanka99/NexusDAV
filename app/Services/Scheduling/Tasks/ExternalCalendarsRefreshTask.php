<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\External\ExternalCalendarService;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Fetches the external calendars that are due (docs/apps/calendar.md,
 * External calendars). Each calendar has its own interval; this run only
 * picks up the ones whose time has come.
 */
class ExternalCalendarsRefreshTask extends ScheduledTask
{
    public function key(): string
    {
        return 'external-calendars-refresh';
    }

    public function label(): string
    {
        return __('Refresh external calendars');
    }

    public function description(): string
    {
        return __('Fetches the external calendars that are due and copies the changed events. A feed that fails keeps its last copy and is tried again later.');
    }

    public function defaultSchedule(): string
    {
        return '10 * * * *';
    }

    public function run(): TaskOutcome
    {
        $counts = app(ExternalCalendarService::class)->refreshDue();
        $parameters = ['count' => $counts['refreshed'], 'failed' => $counts['failed']];

        return $counts['failed'] > 0
            ? TaskOutcome::warning(':count calendar refreshed, :failed failed.|:count calendars refreshed, :failed failed.', $parameters)
            : TaskOutcome::ok(':count calendar refreshed.|:count calendars refreshed.', $parameters);
    }
}
