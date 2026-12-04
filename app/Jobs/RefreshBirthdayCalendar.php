<?php

namespace App\Jobs;

use App\Models\BirthdayCalendar;
use App\Services\Birthdays\BirthdayCalendarService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Refreshes one birthday calendar after a contact in one of its address
 * books changed (PR 92). Unique per calendar until it starts, so a batch of
 * contact writes queues one refresh, and a write during a refresh queues
 * the next one.
 */
class RefreshBirthdayCalendar implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct(public int $calendarId) {}

    public function uniqueId(): string
    {
        return (string) $this->calendarId;
    }

    public function handle(BirthdayCalendarService $service): void
    {
        $birthday = BirthdayCalendar::query()->where('calendar_id', $this->calendarId)->first();

        if ($birthday instanceof BirthdayCalendar) {
            $service->refresh($birthday);
        }
    }
}
