<?php

namespace Tests\Support\Scheduling;

use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * A test task: daily at 03:00, counts its runs.
 */
class CountingTask extends ScheduledTask
{
    public static int $runs = 0;

    public function key(): string
    {
        return 'test-counter';
    }

    public function label(): string
    {
        return 'Test counter';
    }

    public function description(): string
    {
        return 'Counts its runs.';
    }

    public function defaultSchedule(): string
    {
        return '0 3 * * *';
    }

    public function timeout(): int
    {
        return 45;
    }

    public function run(): TaskOutcome
    {
        self::$runs++;

        return TaskOutcome::ok(':count item checked.|:count items checked.', ['count' => self::$runs]);
    }
}
