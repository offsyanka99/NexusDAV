<?php

namespace App\Services\Scheduling\Tasks;

use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use App\Services\Dav\ItemTrash;
use App\Services\FilesVolume;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Removes the files and folders (PR 86) and the events, tasks, notes and
 * contacts (PR 87) deleted longer ago than the Keep deleted items for
 * setting, from the trash of every user.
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
        return __('Removes the deleted items that have been in a Trash for longer than Keep deleted items for.');
    }

    public function defaultSchedule(): string
    {
        return '30 4 * * *';
    }

    public function run(): TaskOutcome
    {
        $days = (int) config('nexusdav.trash.days');

        if (! app(FilesVolume::class)->available()) {
            return TaskOutcome::warning(':count item removed from the trash; the files were skipped: the file storage is not available.|:count items removed from the trash; the files were skipped: the file storage is not available.', ['count' => ItemTrash::purge($days)]);
        }

        $removed = (new FileTrash(app(FileStorage::class)))->purge($days);
        $parameters = ['count' => $removed['removed'] + ItemTrash::purge($days), 'failed' => $removed['failed']];

        return $removed['failed'] > 0
            ? TaskOutcome::warning(':count item removed from the trash; :failed could not be removed.|:count items removed from the trash; :failed could not be removed.', $parameters)
            : TaskOutcome::ok(':count item removed from the trash.|:count items removed from the trash.', $parameters);
    }
}
