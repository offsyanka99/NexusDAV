<?php

namespace App\Http\Controllers;

use App\Services\AuthThrottle;
use App\Services\Dav\BusyDatabase;
use App\Services\Dav\CollectionAccess;
use App\Services\Portal\CalendarLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * GET /ical/<token>.ics: the events of a calendar its owner published with a
 * read-only link (CalendarLinks), for a subscription with no sign-in. An
 * unknown or switched-off link answers 404 and counts against the client
 * address, like a failed sign-in. RequestLog never logs the token.
 */
final class CalendarFeedController
{
    private const THROTTLE = 'ical';

    public function __invoke(Request $request, string $token, CalendarLinks $links, AuthThrottle $throttle): Response
    {
        if ($throttle->tooMany(self::THROTTLE, '')) {
            return new Response('', 429, ['Retry-After' => (string) $throttle->decaySeconds()]);
        }

        $found = $links->resolve($token);

        if ($found === null) {
            $throttle->hit(self::THROTTLE, '');

            return new Response('', 404);
        }

        [$link, $owner, $ref] = $found;
        // Bookkeeping after the answer: a busy database must not fail the read.
        app()->terminating(static function () use ($links, $link): void {
            try {
                $links->used($link);
            } catch (Throwable $exception) {
                if (! BusyDatabase::caused($exception)) {
                    throw $exception;
                }
            }
        });
        CollectionAccess::calendar($ref->id);

        $etag = $links->etag($link, $ref);
        $headers = [
            'ETag' => $etag,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ];

        $sent = array_map(static fn (string $tag): string => (string) preg_replace('#^W/#', '', $tag), $request->getETags());

        if (in_array($etag, $sent, true) || in_array('*', $sent, true)) {
            return new Response('', 304, $headers);
        }

        $parts = $links->feed($owner, $ref);

        return new StreamedResponse(static function () use ($parts): void {
            foreach ($parts as $part) {
                echo $part;
            }
        }, 200, $headers + [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="calendar.ics"',
        ]);
    }
}
