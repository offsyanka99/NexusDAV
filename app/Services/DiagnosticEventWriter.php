<?php

namespace App\Services;

use App\Http\Middleware\RequestLog;
use App\Models\DiagnosticEvent;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores a rejected login (and writes one log line) or a DAV error answer.
 * The password, token secret, and request body are never accepted here.
 */
final class DiagnosticEventWriter
{
    public function __construct(private AuthThrottle $throttle) {}

    /**
     * A refused sign-in on the admin panel or the user portal, with the
     * panel's source and sign-in path.
     */
    public function recordPanel(Failed $event): void
    {
        $credentials = $event->credentials;
        $typed = $credentials['email'] ?? $credentials['username'] ?? '';
        $typed = is_string($typed) ? $typed : '';

        $user = $event->user instanceof User ? $event->user : null;
        $branch = request()->attributes->get('nexusdav.panel_auth_failure');
        $panel = Filament::getCurrentOrDefaultPanel();
        $portal = $panel->getId() === 'portal';

        if ($branch === 'passkey') {
            $username = $user instanceof User ? $user->username : '';
            $reason = 'bad passkey';
        } elseif (! $user instanceof User) {
            $username = $typed;
            $reason = 'unknown user';
        } elseif ($branch === 'panel') {
            $username = $user->username;
            $reason = $portal && ! $user->is_active ? 'user disabled' : 'panel refused';
        } elseif ($branch === 'code') {
            $username = $user->username;
            $reason = 'bad code';
        } elseif ($portal && ! $user->hasPassword()) {
            $username = $user->username;
            $reason = 'no password';
        } else {
            $username = $user->username;
            $reason = 'bad password';
        }

        $path = '/'.trim(trim((string) $panel->getPath(), '/').$panel->getLoginRouteSlug(), '/');

        $this->recordAuthFailure(
            $portal ? DiagnosticEvent::SOURCE_PORTAL : DiagnosticEvent::SOURCE_ADMIN,
            $this->throttle->clientIp(),
            $username,
            null,
            request()->getMethod(),
            $path,
            422,
            $reason,
        );
    }

    /**
     * "Forgot password?" ($page AuthThrottle::SOURCE_PASSWORD_LINK) or the
     * set-password page (SOURCE_PASSWORD_SET) refused a request over the
     * limit, with the panel's source and the account's username, or the
     * typed email when it has no account.
     */
    public function recordPasswordPageLimit(string $page, string $typed): void
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $link = $page === AuthThrottle::SOURCE_PASSWORD_LINK;
        $slug = $link ? $panel->getRequestPasswordResetRouteSlug() : $panel->getResetPasswordRouteSlug();
        $typed = mb_strtolower(trim($typed));
        $username = $typed === '' ? null : User::query()->where('email', $typed)->value('username');

        $this->recordAuthFailure(
            $panel->getId() === 'portal' ? DiagnosticEvent::SOURCE_PORTAL : DiagnosticEvent::SOURCE_ADMIN,
            $this->throttle->clientIp(),
            is_string($username) ? $username : $typed,
            null,
            request()->getMethod(),
            '/'.trim(trim((string) $panel->getPath(), '/').$panel->getPasswordResetRoutePrefix().$slug, '/'),
            429,
            $link ? DiagnosticEvent::REASON_PASSWORD_LINK_LIMIT : DiagnosticEvent::REASON_PASSWORD_SET_LIMIT,
        );
    }

    /**
     * The factory-reset password confirmation at $path refused a try over
     * the limit (L-5).
     */
    public function recordFactoryResetLimit(string $username, string $path): void
    {
        $this->recordAuthFailure(
            DiagnosticEvent::SOURCE_ADMIN,
            $this->throttle->clientIp(),
            $username,
            null,
            request()->getMethod(),
            $path,
            429,
            DiagnosticEvent::REASON_FACTORY_RESET_LIMIT,
        );
    }

    public function recordAuthFailure(
        string $source,
        string $ip,
        string $username,
        ?string $publicId,
        string $method,
        string $path,
        int $status,
        string $reason,
    ): void {
        $stored = $this->store(
            DiagnosticEvent::KIND_AUTH_FAILED,
            $source,
            $ip,
            $username,
            $publicId,
            $method,
            $path,
            $status,
            $reason,
            DiagnosticEvent::REASON_MANY_USERNAMES,
        );

        if ($stored === null) {
            return;
        }

        Log::warning('Authentication failed', [
            'source' => $stored['source'],
            'ip' => $stored['ip'],
            'username' => $stored['username'],
            'path' => $stored['path'],
            'status' => $status,
            'reason' => $stored['reason'],
        ]);
    }

    /**
     * A 4xx or 5xx answer on /dav, other than 401 (recordAuthFailure keeps
     * those with a reason). Method, path, status and user only: no body, no
     * query string, no credentials. Not logged; the rows are on Diagnostics.
     */
    public function recordHttpError(string $ip, string $username, string $method, string $path, int $status): void
    {
        $this->store(
            DiagnosticEvent::KIND_HTTP_ERROR,
            DiagnosticEvent::SOURCE_DAV,
            $ip,
            $username,
            null,
            $method,
            $path,
            $status,
            Response::$statusTexts[$status] ?? 'HTTP error',
            DiagnosticEvent::REASON_MANY_REQUESTS,
        );
    }

    /**
     * Mail that was not sent because email is off: one row per user, reason
     * and hour, with the number of messages. No address and no item title.
     */
    public function recordMailNotSent(string $username, string $reason, int $count): void
    {
        $key = [
            'source' => DiagnosticEvent::SOURCE_MAIL,
            'kind' => DiagnosticEvent::KIND_MAIL_NOT_SENT,
            'ip' => '',
            'username' => $this->clip($username, 255),
            'path' => '',
            'reason' => $this->clip($reason, 64),
            'bucket' => intdiv(now()->getTimestamp(), 3600),
        ];

        $inserted = DiagnosticEvent::query()->insertOrIgnore([
            ...$key,
            'method' => '',
            'status' => 0,
            'repeat_count' => $count,
            'occurred_at' => now(),
        ]);

        if ($inserted === 0) {
            DiagnosticEvent::query()->where($key)->increment('repeat_count', $count);
        }
    }

    /**
     * An admin changed another user's account from the panel: one row per
     * change, never collapsed, and one log line.
     */
    public function recordAccountChange(string $admin, string $username, string $reason): void
    {
        $requestId = RequestLog::id();

        DiagnosticEvent::query()->insertOrIgnore([
            'source' => DiagnosticEvent::SOURCE_ADMIN,
            'kind' => DiagnosticEvent::KIND_ACCOUNT_CHANGE,
            'ip' => $this->clip($this->throttle->clientIp(), 45),
            'username' => $this->clip($username, 255),
            'actor' => $this->clip($admin, 255),
            'path' => '',
            'reason' => $this->clip($reason, 64),
            'bucket' => now()->getTimestamp(),
            'request_id' => $requestId === null ? null : $this->clip($requestId, 64),
            'method' => '',
            'status' => 0,
            'repeat_count' => 1,
            'occurred_at' => now(),
        ]);

        Log::warning('Account changed by an admin', [
            'admin' => $admin,
            'username' => $username,
            'reason' => $reason,
        ]);
    }

    /**
     * Inserts or counts one row. One address gets a bounded number of rows of
     * each kind per window; past that, its events are counted on one summary
     * row. Returns the stored key, or null when the event only added to an
     * existing summary row.
     *
     * @return array{source: string, kind: string, ip: string, username: string, path: string, reason: string, bucket: int}|null
     */
    private function store(
        string $kind,
        string $source,
        string $ip,
        string $username,
        ?string $publicId,
        string $method,
        string $path,
        int $status,
        string $reason,
        string $summaryReason,
    ): ?array {
        $source = $this->clip($source, 16);
        $ip = $this->clip($ip, 45);
        $username = $this->clip($username, 255);
        $method = $this->clip(strtoupper($method), 16);
        $path = $this->clip(RequestLog::safePath($path), 512);
        $reason = $this->clip($reason, 64);
        $publicId = is_string($publicId) && $publicId !== '' ? $this->clip($publicId, 32) : null;
        $requestId = RequestLog::id();

        $collapse = max(1, (int) config('nexusdav.diagnostics.collapse_seconds', 60));

        // Epoch buckets, not a sliding minute. Two events less than collapse_seconds
        // apart can be two rows when they cross a boundary.
        $bucket = intdiv(now()->getTimestamp(), $collapse);

        $key = [
            'source' => $source,
            'kind' => $kind,
            'ip' => $ip,
            'username' => $username,
            'path' => $path,
            'reason' => $reason,
            'bucket' => $bucket,
        ];

        if (! DiagnosticEvent::query()->where($key)->exists() && $this->addressIsFull($ip, $bucket, $kind, $summaryReason)) {
            $key['username'] = '*';
            $key['path'] = '*';
            $key['reason'] = $summaryReason;
            $publicId = null;
        }

        $inserted = DiagnosticEvent::query()->insertOrIgnore([
            ...$key,
            'public_id' => $publicId,
            'request_id' => $requestId === null ? null : $this->clip($requestId, 64),
            'method' => $method,
            'status' => $status,
            'repeat_count' => 1,
            'occurred_at' => now(),
        ]);

        if ($inserted === 0) {
            DiagnosticEvent::query()->where($key)->increment('repeat_count');
        }

        if ($inserted === 0 && $key['reason'] === $summaryReason) {
            return null;
        }

        return $key;
    }

    private function addressIsFull(string $ip, int $bucket, string $kind, string $summaryReason): bool
    {
        $limit = max(1, (int) config('nexusdav.diagnostics.max_rows_per_address', 10));

        return DiagnosticEvent::query()
            ->where('ip', $ip)
            ->where('kind', $kind)
            ->where('bucket', $bucket)
            ->where('reason', '!=', $summaryReason)
            ->count() >= $limit;
    }

    /**
     * Deletes the rows older than the retention setting and returns how
     * many. Run daily by the prune-diagnostics scheduled task (PR 74).
     */
    public function pruneExpired(): int
    {
        $days = max(1, (int) config('nexusdav.diagnostics.retention_days', 30));

        return DiagnosticEvent::query()
            ->where('occurred_at', '<', now()->subDays($days))
            ->delete();
    }

    private function clip(string $value, int $limit): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit);
    }
}
