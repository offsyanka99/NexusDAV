<?php

namespace App\Services\External;

use App\Services\Push\PushEndpoint;
use App\Services\Push\PushEndpointGuard;
use App\Services\Push\PushEndpointRefused;
use App\Services\Push\PushEndpointUnresolved;

/**
 * Fetches the feed of an external calendar (docs/apps/calendar.md,
 * External calendars). The address and every redirect are checked by the
 * SSRF guard (https, public addresses only) and the connection is pinned
 * to the checked address. At most MAX_REDIRECTS redirects and MAX_BYTES
 * of body. A webcal address is fetched over https.
 */
final class FeedFetcher
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    public const MAX_REDIRECTS = 5;

    public const MAX_URL_LENGTH = 2048;

    public function __construct(
        private PushEndpointGuard $guard,
        private FeedTransport $transport,
    ) {}

    /**
     * The address as stored: trimmed, webcal:// and webcals:// as https://.
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);

        return preg_match('#^webcals?://#i', $url) === 1 ? 'https://'.(string) preg_replace('#^webcals?://#i', '', $url) : $url;
    }

    /**
     * Refuses an address the guard does not allow, without fetching it.
     */
    public function check(string $url): void
    {
        $this->endpoint(self::normalize($url));
    }

    /**
     * The feed, or null when the server says it has not changed since
     * $etag / $lastModified.
     */
    public function fetch(string $url, ?string $etag = null, ?string $lastModified = null): ?FeedResponse
    {
        $current = self::normalize($url);
        $headers = ['Accept' => 'text/calendar, */*;q=0.5'];

        if ($etag !== null) {
            $headers['If-None-Match'] = $etag;
        }

        if ($lastModified !== null) {
            $headers['If-Modified-Since'] = $lastModified;
        }

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->transport->get($this->endpoint($current), $current, $headers);

            if ($response->truncated) {
                throw new FeedFailed(FeedFailed::TOO_LARGE);
            }

            if (in_array($response->status, [301, 302, 303, 307, 308], true)) {
                if ($response->location === null) {
                    throw FeedFailed::status($response->status);
                }

                $current = self::resolve($current, $response->location);

                continue;
            }

            if ($response->status === 304) {
                return null;
            }

            if ($response->status !== 200) {
                throw FeedFailed::status($response->status);
            }

            return $response;
        }

        throw new FeedFailed(FeedFailed::TOO_MANY_REDIRECTS);
    }

    private function endpoint(string $url): PushEndpoint
    {
        if (strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new FeedFailed(FeedFailed::NOT_HTTPS);
        }

        try {
            return $this->guard->checkFeed($url);
        } catch (PushEndpointUnresolved) {
            throw new FeedFailed(FeedFailed::UNRESOLVED);
        } catch (PushEndpointRefused $exception) {
            throw new FeedFailed(match ($exception->getMessage()) {
                'The address is on a private or reserved network.' => FeedFailed::PRIVATE_NETWORK,
                'The URL has an invalid host name.' => FeedFailed::INVALID_HOST,
                default => FeedFailed::NOT_HTTPS,
            });
        }
    }

    /**
     * A Location header against the address that sent it.
     */
    private static function resolve(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = 'https://'.(is_array($parts) ? ($parts['host'] ?? '') : '');

        if (is_array($parts) && isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        if (str_starts_with($location, '//')) {
            return 'https:'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = is_array($parts) ? ($parts['path'] ?? '/') : '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin.($directory === '' ? '/' : $directory).$location;
    }
}
