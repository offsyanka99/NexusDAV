<?php

namespace App\Jobs;

use App\Models\PortalImport;
use App\Services\Portal\Import\ImportJobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Imports one stored calendar or address-book file on the worker (PR 83).
 * One try. The timeout stays under the database queue's retry_after, so a
 * long import is not handed out twice. The worker pauses during a factory
 * reset and reloads the saved settings before the job
 * (PauseWorkerWhileResetting, ReloadSettingsForJob).
 */
class RunPortalImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public int $importId)
    {
        $this->timeout = ImportJobs::timeout();
    }

    public function handle(ImportJobs $jobs): void
    {
        $run = PortalImport::query()->find($this->importId);

        if ($run === null || $run->isFinished()) {
            return;
        }

        $jobs->execute($run);
    }

    public function failed(?Throwable $exception): void
    {
        app(ImportJobs::class)->stopped(
            $this->importId,
            $exception instanceof TimeoutExceededException ? PortalImport::REASON_TIMEOUT : PortalImport::REASON_STOPPED,
        );
    }
}
