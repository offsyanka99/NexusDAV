<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuthThrottle;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Gives every request an ID and writes one log line when it is answered:
 * method, path, status, user, client address and duration. The ID is added
 * to every other log line of the request, sent back as X-Request-Id, and kept
 * on Diagnostics rows. The query string, headers, body and the names in the
 * path (safePath()) are never logged.
 */
final class RequestLog
{
    public const CONTEXT_KEY = 'request_id';

    public const HEADER = 'X-Request-Id';

    /**
     * DavController sets this to the signed-in DAV username.
     */
    public const USER_ATTRIBUTE = 'nexusdav.user';

    /**
     * DavController sets this to why sabre refused a request (a 4xx answer).
     */
    public const REASON_ATTRIBUTE = 'nexusdav.reason';

    /**
     * Healthchecks run every 30 seconds and Prometheus scrapes as often.
     * They get a line only when they fail.
     */
    private const QUIET_PATHS = ['/health', '/up', '/metrics'];

    public function __construct(private AuthThrottle $throttle) {}

    public static function id(): ?string
    {
        $id = Context::get(self::CONTEXT_KEY);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The path as logs and Diagnostics keep it (PR 125): a calendar link's
     * token, and the names under a file home or inside a calendar or address
     * book, which are file names or client-chosen titles, become (…).
     */
    public static function safePath(string $path): string
    {
        if (str_starts_with($path, '/ical/')) {
            return '/ical/(…)';
        }

        $patterns = [
            '#^(/dav/files/[^/]+/).+$#s',
            '#^(/dav/(?:calendars|addressbooks)/[^/]+/[^/]+/).+$#s',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $path, $match) === 1) {
                return $match[1].'(…)';
            }
        }

        return $path;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $id = bin2hex(random_bytes(8));
        Context::add(self::CONTEXT_KEY, $id);

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        try {
            $this->write($request, $response->getStatusCode(), $started);
        } catch (Throwable) {
            // Logging must never change the answer, and there is nowhere left to report this.
        }

        return $response;
    }

    private function write(Request $request, int $status, int $started): void
    {
        $path = substr(self::safePath($request->getPathInfo()), 0, 512);

        if ($status < 400 && in_array($path, self::QUIET_PATHS, true)) {
            return;
        }

        $context = [
            'method' => substr((string) preg_replace('/[^A-Z0-9_-]/', '', $request->getRealMethod()), 0, 16),
            'path' => $path,
            'status' => $status,
            'user' => $this->user($request),
            'ip' => $this->throttle->clientIp(),
            'duration_ms' => round((hrtime(true) - $started) / 1_000_000, 1),
        ];

        $reason = $request->attributes->get(self::REASON_ATTRIBUTE);

        if ($status >= 400 && is_string($reason) && $reason !== '') {
            $context['reason'] = $reason;
        }

        // 401 is the normal challenge before a client sends its password;
        // a rejected password has its own warning line. A scrape sends its
        // token every time, so its 401 is a wrong token.
        match (true) {
            $status >= 500 => Log::error('Request', $context),
            $status >= 400 && ($status !== 401 || $path === '/metrics') => Log::warning('Request', $context),
            default => Log::info('Request', $context),
        };
    }

    private function user(Request $request): ?string
    {
        $dav = $request->attributes->get(self::USER_ATTRIBUTE);

        if (is_string($dav) && $dav !== '') {
            return $dav;
        }

        // hasUser() never reads the session or the database; user() could.
        $guard = Auth::guard();

        if ($guard->hasUser()) {
            $user = $guard->user();

            return $user instanceof User ? $user->username : null;
        }

        return null;
    }
}
