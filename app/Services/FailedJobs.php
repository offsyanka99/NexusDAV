<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Every failed queue job for Diagnostics: the job class, the queue, the time
 * and the first line of the error. The payload is never shown, and values
 * in the error (quoted text, addresses, paths, URLs) are masked.
 */
class FailedJobs
{
    public const LIMIT = 100;

    /**
     * @return list<array{__key: string, uuid: string, job: string, queue: string, time: CarbonImmutable, error: string}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (DB::table('failed_jobs')->orderByDesc('id')->limit(self::LIMIT)->get(['uuid', 'queue', 'payload', 'exception', 'failed_at']) as $job) {
            $payload = json_decode((string) $job->payload, true);
            $name = is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : '';

            $rows[] = [
                '__key' => (string) $job->uuid,
                'uuid' => (string) $job->uuid,
                'job' => class_basename($name),
                'queue' => (string) $job->queue,
                'time' => CarbonImmutable::parse((string) $job->failed_at),
                'error' => self::error((string) $job->exception),
            ];
        }

        return $rows;
    }

    public function any(): bool
    {
        return DB::table('failed_jobs')->exists();
    }

    public function retry(string $uuid): bool
    {
        if (! DB::table('failed_jobs')->where('uuid', $uuid)->exists()) {
            return false;
        }

        Artisan::call('queue:retry', ['id' => [$uuid]]);

        return true;
    }

    public function retryAll(): void
    {
        Artisan::call('queue:retry', ['id' => ['all']]);
    }

    public function delete(string $uuid): bool
    {
        return app('queue.failer')->forget($uuid);
    }

    public function deleteAll(): void
    {
        app('queue.failer')->flush();
    }

    /**
     * "QueryException: SQLSTATE[HY000]: General error (…)" from the stored
     * "Class: message in /file:line" and its stack trace.
     */
    public static function error(string $exception): string
    {
        $line = (string) preg_replace('/ in \S+:\d+$/', '', trim((string) strtok($exception, "\n")));

        if ($line === '') {
            return '';
        }

        [$class, $message] = array_pad(explode(': ', $line, 2), 2, '');
        $message = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message);
        $message = (string) preg_replace(
            ['/\([^)]*\)/u', '/"[^"]*"/u', "/'[^']*'/u", '~[a-z][a-z0-9+.-]*://\S+~iu', '/\S+@\S+/u', '~(?<!\S)/\S+~u'],
            ['(…)', '"…"', "'…'", '…', '…', '…'],
            $message,
        );
        $message = trim((string) preg_replace('/\s+/u', ' ', $message));

        return mb_substr(class_basename($class).($message === '' ? '' : ': '.$message), 0, 200);
    }
}
