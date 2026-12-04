<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Removes the files and folders deleted longer ago than the Keep deleted
 * files for setting, from the trash of every user (PR 86).
 */
class EmptyTrashTask extends ScheduledTask
{
    public function key(): string
    {
        return 'empty-trash';
    }

    public function label(): string
    {
        return __('Empty the trash');
    }

    public function description(): string
    {
        return __('Removes the deleted files and folders that have been in a Trash for longer than Keep deleted items for.');
    }

    public function defaultSchedule(): string
    {
        return '30 4 * * *';
    }

    public function run(): TaskOutcome
    {
        $removed = (new FileTrash(app(FileStorage::class)))->purge((int) config('nexusdav.trash.days'));
        $parameters = ['count' => $removed['removed'], 'failed' => $removed['failed']];

        return $removed['failed'] > 0
            ? TaskOutcome::warning(':count item removed from the trash; :failed could not be removed.|:count items removed from the trash; :failed could not be removed.', $parameters)
            : TaskOutcome::ok(':count item removed from the trash.|:count items removed from the trash.', $parameters);
    }
}
