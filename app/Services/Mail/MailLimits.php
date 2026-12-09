<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\RateLimiter;

/**
 * The hourly limits on the mail a user's actions send: invitations, share
 * notices, reminders and account mail, each counted on its own.
 */
final class MailLimits
{
    private const WINDOW_SECONDS = 3600;

    /**
     * Counts one message; false when it is over the limit. A refused message
     * is counted too, so over() can tell how many were held back.
     */
    public static function allow(string $kind, string $key, int $perHour): bool
    {
        $limiter = self::key($kind, $key);
        $allowed = ! RateLimiter::tooManyAttempts($limiter, $perHour);
        RateLimiter::hit($limiter, self::WINDOW_SECONDS);

        return $allowed;
    }

    /**
     * How many messages in the current hour were over the limit.
     */
    public static function over(string $kind, string $key, int $perHour): int
    {
        return max(0, RateLimiter::attempts(self::key($kind, $key)) - $perHour);
    }

    private static function key(string $kind, string $key): string
    {
        return 'nexusdav-'.$kind.'-mail:'.$key;
    }
}
