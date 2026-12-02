<?php

namespace App\Support;

use App\Models\ScheduledTaskRun;
use App\Services\Scheduling\CronSchedule;
use Carbon\CarbonImmutable;

/**
 * How the admin panel shows scheduled task runs (PR 72): the result badge
 * and times in the server's time zone and time format.
 */
final class ScheduledTaskLabels
{
    public const NEVER = 'never';

    public static function status(?string $status): string
    {
        return match ($status) {
            ScheduledTaskRun::QUEUED => __('Waiting for the worker'),
            ScheduledTaskRun::RUNNING => __('Running'),
            ScheduledTaskRun::OK => __('OK'),
            ScheduledTaskRun::WARNING => __('Warning'),
            ScheduledTaskRun::FAILED => __('Failed'),
            ScheduledTaskRun::SKIPPED => __('Skipped'),
            default => __('Never run'),
        };
    }

    public static function color(?string $status): string
    {
        return match ($status) {
            ScheduledTaskRun::OK => 'success',
            ScheduledTaskRun::WARNING => 'warning',
            ScheduledTaskRun::FAILED => 'danger',
            ScheduledTaskRun::QUEUED, ScheduledTaskRun::RUNNING => 'info',
            default => 'gray',
        };
    }

    public static function trigger(string $trigger): string
    {
        return match ($trigger) {
            ScheduledTaskRun::TRIGGER_CATCH_UP => __('Catch-up'),
            ScheduledTaskRun::TRIGGER_MANUAL => __('Run now'),
            ScheduledTaskRun::TRIGGER_START_UP => __('Start-up'),
            default => __('Scheduled'),
        };
    }

    /**
     * A moment in the server's zone: "Dec 3, 2026 03:00".
     */
    public static function when(CarbonImmutable $moment): string
    {
        $local = $moment->setTimezone(CronSchedule::zone());

        return $local->isoFormat('ll').' '.$local->format((string) config('nexusdav.time_format', '24') === '12' ? 'g:i A' : 'H:i');
    }

    public static function duration(?int $milliseconds): ?string
    {
        if ($milliseconds === null) {
            return null;
        }

        return $milliseconds < 1000
            ? __(':count ms', ['count' => $milliseconds])
            : __(':count s', ['count' => number_format($milliseconds / 1000, $milliseconds < 10000 ? 1 : 0)]);
    }

    /**
     * When the run happened, how long it took, and its summary.
     */
    public static function details(ScheduledTaskRun $run): string
    {
        $parts = [self::when($run->started_at ?? $run->queued_at)];

        if (($duration = self::duration($run->duration_ms)) !== null) {
            $parts[] = $duration;
        }

        $line = implode(', ', $parts);
        $summary = $run->summaryText();

        return $summary === null ? $line : $line.'. '.$summary;
    }
}
