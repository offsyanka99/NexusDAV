<?php

namespace App\Services\External;

use App\Services\Push\PushEndpoint;

/**
 * The curl transport of FeedFetcher. Like PushHttpClient, it connects only
 * to the checked address (CURLOPT_RESOLVE), uses no proxy, never follows a
 * redirect itself, and stops reading at FeedFetcher::MAX_BYTES (after
 * decompression).
 */
final class CurlFeedTransport implements FeedTransport
{
    public const CONNECT_TIMEOUT_SECONDS = 10;

    public const TIMEOUT_SECONDS = 30;

    public function get(PushEndpoint $endpoint, string $url, array $headers): FeedResponse
    {
        $lines = ['Expect:'];

        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        $status = 0;
        $kept = [];
        $body = '';
        $truncated = false;
        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RESOLVE => [$endpoint->resolveEntry()],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOPROXY => '*',
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'NexusDAV external calendar',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$status, &$kept): int {
                $trimmed = trim($line);

                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $match) === 1) {
                    // A new status line (after 100 Continue) starts new headers.
                    $status = (int) $match[1];
                    $kept = [];
                } elseif (preg_match('/^(etag|last-modified|location):\s*(.*)$/i', $trimmed, $match) === 1) {
                    $kept[strtolower($match[1])] = $match[2];
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$truncated): int {
                $room = FeedFetcher::MAX_BYTES - strlen($body);

                if (strlen($chunk) > $room) {
                    $truncated = true;

                    // Returning less than the chunk stops the transfer.
                    return 0;
                }

                $body .= $chunk;

                return strlen($chunk);
            },
        ]);

        curl_exec($curl);
        $error = curl_errno($curl);

        if ($error !== 0 && ! ($error === CURLE_WRITE_ERROR && $truncated)) {
            throw new FeedFailed(FeedFailed::UNREACHABLE);
        }

        return new FeedResponse(
            $status,
            $truncated ? '' : $body,
            self::header($kept['etag'] ?? null, 255),
            self::header($kept['last-modified'] ?? null, 100),
            self::header($kept['location'] ?? null, 2048),
            $truncated,
        );
    }

    /**
     * Printable ASCII only, and not longer than the column it goes to.
     */
    private static function header(?string $value, int $max): ?string
    {
        if ($value === null || $value === '' || strlen($value) > $max || preg_match('/^[\x20-\x7E]+$/', $value) !== 1) {
            return null;
        }

        return $value;
    }
}
