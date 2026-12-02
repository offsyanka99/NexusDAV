<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;
use App\Services\TemporaryFiles;

/**
 * Removes what an interrupted import, upload or user deletion left behind,
 * after a day (PR 73). Also run by `nexusdav:prepare` at each start of the
 * app container, whose temporary directory the worker cannot see.
 */
class CleanTemporaryFilesTask extends ScheduledTask
{
    public function key(): string
    {
        return 'clean-temporary-files';
    }

    public function label(): string
    {
        return __('Remove temporary files');
    }

    public function description(): string
    {
        return __("Removes unfinished uploads, import work folders and the remains of deleted users' files after a day.");
    }

    public function defaultSchedule(): string
    {
        return '0 4 * * *';
    }

    public function run(): TaskOutcome
    {
        $removed = app(TemporaryFiles::class)->clean();
        $parameters = ['count' => $removed['files'], 'folders' => $removed['folders'], 'failed' => $removed['failed']];

        return $removed['failed'] > 0
            ? TaskOutcome::warning(':count file and :folders folders removed; :failed could not be removed.|:count files and :folders folders removed; :failed could not be removed.', $parameters)
            : TaskOutcome::ok(':count file and :folders folders removed.|:count files and :folders folders removed.', $parameters);
    }
}
