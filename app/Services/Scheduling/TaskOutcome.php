<?php

namespace App\Services\Scheduling;

use App\Models\ScheduledTaskRun;

/**
 * What a task run reports: ok or warning, and a summary that is an English
 * translation key with its parameters (counts only), shown in the reader's
 * language. A summary with a "count" parameter is a plural (trans_choice).
 * Pass the key as a literal: LocalizationTest reads it from ok() and
 * warning() calls like it reads __().
 */
final readonly class TaskOutcome
{
    /**
     * @param  array<string, int|float|string>  $parameters
     */
    private function __construct(
        public string $status,
        public string $summary,
        public array $parameters,
    ) {}

    /**
     * @param  array<string, int|float|string>  $parameters
     */
    public static function ok(string $summary, array $parameters = []): self
    {
        return new self(ScheduledTaskRun::OK, $summary, $parameters);
    }

    /**
     * @param  array<string, int|float|string>  $parameters
     */
    public static function warning(string $summary, array $parameters = []): self
    {
        return new self(ScheduledTaskRun::WARNING, $summary, $parameters);
    }
}
