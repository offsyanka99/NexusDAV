<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\FileUsage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Counts one user's files in the background (PR 75). The user is named by
 * id and by the cache key FileUsage made from the id and the account's
 * creation time: when the id now belongs to someone else (SQLite can reuse
 * a deleted user's id), nothing is counted.
 */
class CountUserStorage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $userId, public string $userKey) {}

    public function handle(FileUsage $usage): void
    {
        $usage->startedUser($this->userKey);

        try {
            $user = User::query()->find($this->userId);

            if ($user instanceof User && FileUsage::userKey($user) === $this->userKey) {
                $usage->scanUser($user, FileUsage::JOB_BUDGET_SECONDS);
            }
        } finally {
            $usage->forgetQueuedUser($this->userKey);
        }
    }
}
