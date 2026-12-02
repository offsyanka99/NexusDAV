<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\DiagnosticEventWriter;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Deletes failed logins and DAV errors older than the retention setting
 * (PR 74). It used to run inside the request that wrote a diagnostic row.
 */
class PruneDiagnosticsTask extends ScheduledTask
{
    public function key(): string
    {
        return 'prune-diagnostics';
    }

    public function label(): string
    {
        return __('Remove old diagnostics');
    }

    public function description(): string
    {
        return __('Deletes failed logins and DAV errors older than Keep failed logins and DAV errors for.');
    }

    public function defaultSchedule(): string
    {
        return '0 2 * * *';
    }

    public function run(): TaskOutcome
    {
        return TaskOutcome::ok(':count diagnostic entry removed.|:count diagnostic entries removed.', ['count' => app(DiagnosticEventWriter::class)->pruneExpired()]);
    }
}
