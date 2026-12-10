<?php

namespace App\Jobs;

use App\Services\FilesVolume;
use App\Services\FileUsage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Counts every user's files for the Dashboard in the background (PR 75):
 * Refresh on the Files storage card.
 */
class CountFileStorage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(FileUsage $usage): void
    {
        $usage->startedScan();

        try {
            if (app(FilesVolume::class)->available()) {
                $usage->scan();
            }
        } finally {
            $usage->forgetQueuedScan();
        }
    }
}
