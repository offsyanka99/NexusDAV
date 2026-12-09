<?php

namespace App\Services\Mail;

use App\Jobs\SendMail;
use App\Models\DiagnosticEvent;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The mail jobs on the queue for Diagnostics (PR 101): SendMail jobs that
 * wait, wait for another try, or failed, and the mail not sent while email
 * was off. A row has the type, the recipient's domain and a time, never the
 * address, the subject or the text.
 */
class MailQueue
{
    public const WAITING = 'waiting';

    public const RETRYING = 'retrying';

    public const FAILED = 'failed';

    public const NOT_SENT = 'not-sent';

    public const LIMIT = 100;

    /**
     * Narrows by SQL; message() checks the class exactly.
     */
    private const PAYLOAD = '%"displayName":"App%Jobs%SendMail"%';

    /**
     * @return array{waiting: int, retrying: int, failed: int}
     */
    public function counts(): array
    {
        return [
            self::WAITING => $this->jobs()->where(fn (Builder $query) => $query->where('attempts', 0)->orWhereNotNull('reserved_at'))->count(),
            self::RETRYING => $this->jobs()->where('attempts', '>', 0)->whereNull('reserved_at')->count(),
            self::FAILED => $this->failedCount(),
        ];
    }

    public function failedCount(): int
    {
        return $this->failed()->count();
    }

    /**
     * The newest rows, at most LIMIT, newest first. A waiting job's time is
     * when it was queued, a retrying one's its next try, a failed one's
     * when it failed.
     *
     * @return list<array{__key: string, state: string, type: string, domain: string, time: CarbonImmutable, count: int, uuid: string|null}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->jobs()->orderByDesc('id')->limit(self::LIMIT)->get(['id', 'attempts', 'reserved_at', 'available_at', 'created_at', 'payload']) as $job) {
            $message = self::message((string) $job->payload);

            if ($message !== null) {
                $retrying = (int) $job->attempts > 0 && $job->reserved_at === null;
                $rows[] = self::row('job-'.$job->id, $retrying ? self::RETRYING : self::WAITING, $message,
                    CarbonImmutable::createFromTimestamp((int) ($retrying ? $job->available_at : $job->created_at)));
            }
        }

        foreach ($this->failed()->orderByDesc('id')->limit(self::LIMIT)->get(['uuid', 'failed_at', 'payload']) as $job) {
            $message = self::message((string) $job->payload);

            if ($message !== null) {
                $rows[] = [...self::row('failed-'.$job->uuid, self::FAILED, $message, CarbonImmutable::parse((string) $job->failed_at)), 'uuid' => (string) $job->uuid];
            }
        }

        foreach (DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_MAIL_NOT_SENT)->orderByDesc('occurred_at')->limit(self::LIMIT)->get() as $event) {
            $rows[] = [
                '__key' => 'event-'.$event->getKey(),
                'state' => self::NOT_SENT,
                'type' => match ($event->reason) {
                    DiagnosticEvent::REASON_INVITATIONS_MAIL_OFF => Invitations::TYPE,
                    DiagnosticEvent::REASON_REMINDERS_MAIL_OFF => Reminders::TYPE,
                    default => '',
                },
                'domain' => '',
                'time' => CarbonImmutable::instance($event->occurred_at),
                'count' => $event->repeat_count,
                'uuid' => null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return array_slice($rows, 0, self::LIMIT);
    }

    /**
     * Puts a failed mail job back on the queue, with its tries reset.
     */
    public function retry(string $uuid): bool
    {
        if (! $this->isFailedMail($uuid)) {
            return false;
        }

        Artisan::call('queue:retry', ['id' => [$uuid]]);

        return true;
    }

    public function delete(string $uuid): bool
    {
        return $this->isFailedMail($uuid) && app('queue.failer')->forget($uuid);
    }

    private function isFailedMail(string $uuid): bool
    {
        $payload = $this->failed()->where('uuid', $uuid)->value('payload');

        return $payload !== null && self::message((string) $payload) !== null;
    }

    private function jobs(): Builder
    {
        return DB::table('jobs')->where('payload', 'like', self::PAYLOAD);
    }

    private function failed(): Builder
    {
        return DB::table('failed_jobs')->where('payload', 'like', self::PAYLOAD);
    }

    /**
     * @return array{__key: string, state: string, type: string, domain: string, time: CarbonImmutable, count: int, uuid: null}
     */
    private static function row(string $key, string $state, MailMessage $message, CarbonImmutable $time): array
    {
        return ['__key' => $key, 'state' => $state, 'type' => $message->type, 'domain' => $message->domain(), 'time' => $time, 'count' => 1, 'uuid' => null];
    }

    /**
     * The mail a SendMail job payload carries; null for any other job. The
     * command is encrypted since PR 116 and plain in jobs queued before. A
     * command that no longer decrypts (APP_KEY changed) gives an empty
     * message, so the row can still be deleted.
     */
    private static function message(string $payload): ?MailMessage
    {
        $data = json_decode($payload, true);

        if (! is_array($data) || ($data['displayName'] ?? null) !== SendMail::class || ! is_string($data['data']['command'] ?? null)) {
            return null;
        }

        $command = $data['data']['command'];

        try {
            if (! str_starts_with($command, 'O:')) {
                $command = Crypt::decrypt($command);
            }
        } catch (DecryptException) {
            return new MailMessage('', '', '', '');
        }

        if (! is_string($command)) {
            return null;
        }

        try {
            $job = unserialize($command, ['allowed_classes' => [SendMail::class, MailMessage::class]]);
        } catch (Throwable) {
            return null;
        }

        return $job instanceof SendMail ? $job->message : null;
    }
}
