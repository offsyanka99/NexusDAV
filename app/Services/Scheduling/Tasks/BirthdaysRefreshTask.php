<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Birthdays\BirthdayCalendarService;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Makes the birthday calendars again each day (PR 92): a missed contact
 * change is caught up and "Turns N" moves on after each birthday.
 */
class BirthdaysRefreshTask extends ScheduledTask
{
    public function key(): string
    {
        return 'birthdays-refresh';
    }

    public function label(): string
    {
        return __('Refresh birthday calendars');
    }

    public function description(): string
    {
        return __('Makes the birthday calendars again from the contacts, so each event says the coming age.');
    }

    public function defaultSchedule(): string
    {
        return '0 5 * * *';
    }

    public function run(): TaskOutcome
    {
        $counts = app(BirthdayCalendarService::class)->refreshAll();
        $parameters = ['count' => $counts['refreshed'], 'failed' => $counts['failed']];

        return $counts['failed'] > 0
            ? TaskOutcome::warning(':count calendar refreshed, :failed failed.|:count calendars refreshed, :failed failed.', $parameters)
            : TaskOutcome::ok(':count calendar refreshed.|:count calendars refreshed.', $parameters);
    }
}
