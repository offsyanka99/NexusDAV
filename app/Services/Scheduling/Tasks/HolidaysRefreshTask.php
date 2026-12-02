<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Holidays\HolidayCalendarService;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Keeps holiday calendars three years ahead and remakes those made with
 * older holiday data (PR 73). Also run at each start of the app container
 * (`nexusdav:holidays-refresh --start-up`), which is recorded, so a catch-up
 * does not repeat it.
 */
class HolidaysRefreshTask extends ScheduledTask
{
    public function key(): string
    {
        return 'holidays-refresh';
    }

    public function label(): string
    {
        return __('Refresh holiday calendars');
    }

    public function description(): string
    {
        return __('Extends holiday calendars to three years ahead and remakes those made with older holiday data.');
    }

    public function defaultSchedule(): string
    {
        return '0 3 1 * *';
    }

    public function run(): TaskOutcome
    {
        $counts = app(HolidayCalendarService::class)->refreshAll();
        $parameters = ['count' => $counts['refreshed'], 'current' => $counts['current'], 'failed' => $counts['failed']];

        return $counts['failed'] > 0
            ? TaskOutcome::warning(':count calendar refreshed, :current up to date, :failed failed.|:count calendars refreshed, :current up to date, :failed failed.', $parameters)
            : TaskOutcome::ok(':count calendar refreshed, :current up to date.|:count calendars refreshed, :current up to date.', $parameters);
    }
}
