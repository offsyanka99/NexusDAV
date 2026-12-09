<?php

namespace App\Services\Scheduling\Tasks;

use App\Models\User;
use App\Services\FilesVolume;
use App\Services\FileUsage;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\TaskOutcome;

/**
 * Counts the space every user's files take, for the Dashboard and for each
 * user's Storage card, so they are not "not counted yet" (PR 75). Users are
 * counted one after the other until the time budget is spent; those left
 * keep their last count.
 */
class CountFileStorageTask extends ScheduledTask
{
    public const BUDGET_SECONDS = 300.0;

    public function key(): string
    {
        return 'count-file-storage';
    }

    public function label(): string
    {
        return __('Count file storage');
    }

    public function description(): string
    {
        return __("Counts the space each user's files take, for the Dashboard and the users' Storage cards.");
    }

    public function defaultSchedule(): string
    {
        return '30 3 * * 0';
    }

    public function run(): TaskOutcome
    {
        if (! app(FilesVolume::class)->available()) {
            return TaskOutcome::warning('Skipped: the file storage is not available.');
        }

        $usage = app(FileUsage::class);
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $total = $usage->scan();
        $counted = 0;
        $left = 0;

        foreach (User::query()->orderBy('id')->lazyById(100) as $user) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                $left++;

                continue;
            }

            $result = $usage->scanUser($user, min(FileUsage::USER_BUDGET_SECONDS, $remaining));
            $result !== null && $result['complete'] ? $counted++ : $left++;
        }

        $parameters = ['count' => $counted, 'left' => $left];

        return $left > 0 || ($total !== null && ! $total['complete'])
            ? TaskOutcome::warning(':count user counted; :left not finished in time.|:count users counted; :left not finished in time.', $parameters)
            : TaskOutcome::ok(':count user counted.|:count users counted.', $parameters);
    }
}
