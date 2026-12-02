<?php

namespace Tests\Support\Scheduling;

use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use RuntimeException;

/**
 * A test task that fails with a message that must not be stored or logged.
 */
class FailingTask extends ScheduledTask
{
    public function key(): string
    {
        return 'test-failing';
    }

    public function label(): string
    {
        return 'Test failing';
    }

    public function description(): string
    {
        return 'Always fails.';
    }

    public function defaultSchedule(): string
    {
        return '30 2 * * *';
    }

    public function run(): TaskOutcome
    {
        throw new RuntimeException('secret-value /private/path');
    }
}
