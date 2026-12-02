<?php

namespace Tests\Support\Scheduling;

use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * A test task that is Off unless an admin gives it a schedule.
 */
class OffTask extends ScheduledTask
{
    public function key(): string
    {
        return 'test-off';
    }

    public function label(): string
    {
        return 'Test off';
    }

    public function description(): string
    {
        return 'Off by default.';
    }

    public function defaultSchedule(): string
    {
        return '';
    }

    public function run(): TaskOutcome
    {
        return TaskOutcome::warning('Nothing to do.');
    }
}
