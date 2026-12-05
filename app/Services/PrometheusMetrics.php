<?php

namespace App\Services;

use App\Services\Backup\Backups;
use Throwable;

/**
 * The body of GET /metrics in the Prometheus text format (0.0.4): the
 * Dashboard's counts and the health checks. Each source is read on its own,
 * and one that fails leaves out its series only. No SMTP connection, and no
 * label that names a person, a path or an address.
 */
final class PrometheusMetrics
{
    public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    private const COUNTS = [
        'users' => ['nexusdav_users', 'User accounts.'],
        'disabled_users' => ['nexusdav_disabled_users', 'Disabled user accounts.'],
        'calendars' => ['nexusdav_calendars', 'Calendars.'],
        'address_books' => ['nexusdav_address_books', 'Address books.'],
        'app_passwords' => ['nexusdav_app_passwords', 'App passwords that are neither revoked nor expired.'],
        'events' => ['nexusdav_events', 'Events.'],
        'tasks' => ['nexusdav_tasks', 'Tasks.'],
        'notes' => ['nexusdav_notes', 'Notes.'],
        'contacts' => ['nexusdav_contacts', 'Contacts.'],
    ];

    /**
     * @var list<string>
     */
    private array $lines = [];

    public function __construct(private ServerHealth $health, private ServerCounts $counts, private Backups $backups) {}

    public function render(): string
    {
        $this->lines = [];

        $databaseUp = $this->health->databaseIsUp();
        $this->gauge('nexusdav_database_up', 'Whether the database answers (1) or not (0).', $databaseUp ? 1 : 0);

        $this->disk($databaseUp);
        $this->queue();

        if ($databaseUp) {
            $this->counts();
        }

        $this->backup();

        $this->lines[] = '# HELP nexusdav_info The NexusDAV version, always 1.';
        $this->lines[] = '# TYPE nexusdav_info gauge';
        $this->lines[] = 'nexusdav_info{version="'.self::label((string) config('nexusdav.version')).'"} 1';

        return implode("\n", $this->lines)."\n";
    }

    private function disk(bool $databaseUp): void
    {
        try {
            $disk = $this->health->disk();
        } catch (Throwable) {
            $disk = ['state' => ServerHealth::UNAVAILABLE, 'free' => null, 'total' => null];
        }

        $readable = $disk['free'] !== null && $disk['total'] !== null;
        $this->gauge('nexusdav_disk_up', 'Whether the data volume can be read (1) or not (0).', $readable ? 1 : 0);

        if (! $readable) {
            return;
        }

        // Keep this much free space is a saved setting, unknown without the database.
        if ($databaseUp) {
            $this->gauge('nexusdav_disk_low', 'Whether free space is below twice Keep this much free space (1) or not (0).', $disk['state'] === ServerHealth::LOW ? 1 : 0);
        }

        $this->gauge('nexusdav_disk_free_bytes', 'Free bytes on the data volume.', $disk['free']);
        $this->gauge('nexusdav_disk_total_bytes', 'Size of the data volume in bytes.', $disk['total']);
    }

    private function queue(): void
    {
        $queue = $this->health->queue();

        $this->gauge('nexusdav_queue_up', 'Whether the queue worker is running (1) or not (0).', $queue['state'] === WorkerStatus::RUNNING ? 1 : 0);

        if ($queue['waiting'] !== null) {
            $this->gauge('nexusdav_queue_waiting', 'Jobs that are due and waiting for the worker.', $queue['waiting']);
        }

        if ($queue['failed'] !== null) {
            $this->gauge('nexusdav_queue_failed', 'Failed jobs.', $queue['failed']);
        }
    }

    private function counts(): void
    {
        try {
            $counts = $this->counts->all();
        } catch (Throwable) {
            return;
        }

        foreach (self::COUNTS as $key => [$name, $help]) {
            $this->gauge($name, $help, $counts[$key]);
        }
    }

    private function backup(): void
    {
        try {
            $newest = $this->backups->all()[0] ?? null;
        } catch (Throwable) {
            return;
        }

        if ($newest !== null) {
            $this->gauge('nexusdav_backup_last_success_timestamp_seconds', 'Unix time of the newest backup archive.', $newest['created']);
        }
    }

    private function gauge(string $name, string $help, int $value): void
    {
        $this->lines[] = '# HELP '.$name.' '.$help;
        $this->lines[] = '# TYPE '.$name.' gauge';
        $this->lines[] = $name.' '.$value;
    }

    private static function label(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }
}
