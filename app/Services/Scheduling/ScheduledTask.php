<?php

namespace App\Services\Scheduling;

/**
 * A server task that runs on a schedule (PR 71). Each task is one class
 * listed in ScheduledTasks::TASKS; its schedule setting, environment variable
 * and settings-file label are derived from it (SettingsService::definitions()).
 *
 * run() returns a short outcome for the history: counts only, never a name,
 * a path or a value (AGENTS.md rule 5). An exception marks the run failed.
 * A task has no constructor arguments; it takes what it needs from the
 * container in run().
 */
abstract class ScheduledTask
{
    public const DEFAULT_TIMEOUT = 600;

    /**
     * Lower case letters, digits and hyphens, unique: "holidays-refresh".
     */
    abstract public function key(): string;

    abstract public function label(): string;

    abstract public function description(): string;

    /**
     * A five-field cron expression in the server time zone, or "" for Off.
     */
    abstract public function defaultSchedule(): string;

    abstract public function run(): TaskOutcome;

    /**
     * Seconds before the worker stops the run. Below the queue's retry_after.
     */
    public function timeout(): int
    {
        return self::DEFAULT_TIMEOUT;
    }

    final public function settingKey(): string
    {
        return 'schedule_'.str_replace('-', '_', $this->key());
    }

    final public function envName(): string
    {
        return 'NEXUSDAV_SCHEDULE_'.strtoupper(str_replace('-', '_', $this->key()));
    }
}
