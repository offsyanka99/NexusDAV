<?php

namespace App\Services\Scheduling;

use InvalidArgumentException;

/**
 * The scheduled tasks (PR 71): the classes in TASKS. Each one's schedule is
 * a panel setting derived from the task (settingDefinitions()), so the
 * environment lock, the settings file and the Scheduled tasks page need no
 * other entry. Tests add tasks with register(), or use only theirs with
 * fake().
 */
final class ScheduledTasks
{
    /**
     * @var list<class-string<ScheduledTask>>
     */
    public const TASKS = [
        Tasks\HolidaysRefreshTask::class,
        Tasks\BirthdaysRefreshTask::class,
        Tasks\ExternalCalendarsRefreshTask::class,
        Tasks\CleanTemporaryFilesTask::class,
        Tasks\PruneDiagnosticsTask::class,
        Tasks\PrunePushSubscriptionsTask::class,
        Tasks\PruneSyncHistoryTask::class,
        Tasks\CleanExpiredRecordsTask::class,
        Tasks\PruneFailedJobsTask::class,
        Tasks\CountFileStorageTask::class,
        Tasks\EmptyTrashTask::class,
        Tasks\BackupTask::class,
        Tasks\AdminReportTask::class,
        Tasks\AgendaMailTask::class,
    ];

    /**
     * @var list<class-string<ScheduledTask>>
     */
    private static array $registered = [];

    /**
     * @var list<class-string<ScheduledTask>>|null
     */
    private static ?array $only = null;

    /**
     * Tests: these tasks instead of TASKS, until forgetRegistered().
     *
     * @param  list<class-string<ScheduledTask>>  $classes
     */
    public static function fake(array $classes): void
    {
        self::$only = $classes;
    }

    /**
     * @param  class-string<ScheduledTask>  $class
     */
    public static function register(string $class): void
    {
        if (! in_array($class, self::$registered, true)) {
            self::$registered[] = $class;
        }
    }

    public static function forgetRegistered(): void
    {
        self::$registered = [];
        self::$only = null;
    }

    /**
     * Keyed by task key, in the order listed.
     *
     * @return array<string, ScheduledTask>
     */
    public static function all(): array
    {
        $tasks = [];

        foreach ([...(self::$only ?? self::TASKS), ...self::$registered] as $class) {
            $task = new $class;

            if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $task->key()) !== 1 || isset($tasks[$task->key()])) {
                throw new InvalidArgumentException('A scheduled task key must be unique and lower case.');
            }

            $tasks[$task->key()] = $task;
        }

        return $tasks;
    }

    public static function find(string $key): ?ScheduledTask
    {
        return self::all()[$key] ?? null;
    }

    public static function forSetting(string $settingKey): ?ScheduledTask
    {
        foreach (self::all() as $task) {
            if ($task->settingKey() === $settingKey) {
                return $task;
            }
        }

        return null;
    }

    /**
     * The schedule setting of each task, in SettingsService's format.
     *
     * @return array<string, array{config: string, env: string, type: string, default: string}>
     */
    public static function settingDefinitions(): array
    {
        $definitions = [];

        foreach (self::all() as $task) {
            $definitions[$task->settingKey()] = [
                'config' => 'nexusdav.schedules.'.$task->settingKey(),
                'env' => $task->envName(),
                'type' => 'cron',
                'default' => $task->defaultSchedule(),
            ];
        }

        return $definitions;
    }
}
