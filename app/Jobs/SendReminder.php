<?php

namespace App\Jobs;

use App\Services\Mail\Reminders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One email alarm of an event, delayed to its fire time (PR 99). It carries
 * the calendar_reminders row and the time it was queued for; a row that is
 * gone or has a new time makes the job a no-op.
 */
class SendReminder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $reminderId, public string $fireAt) {}

    public function handle(Reminders $reminders): void
    {
        $reminders->fire($this->reminderId, $this->fireAt);
    }
}
