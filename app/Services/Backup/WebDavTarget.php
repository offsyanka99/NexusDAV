<?php

namespace App\Services\Backup;

use App\Services\Push\PushEndpoint;
use DOMDocument;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A WebDAV folder (Nextcloud, a NAS). The connection goes to the address
 * the guard checked, follows no redirect, uses no proxy and verifies TLS.
 */
final class WebDavTarget implements BackupTarget
{
    private const TIMEOUT_SECONDS = 780;

    public function __construct(
        private string $url,
        private PushEndpoint $endpoint,
        private string $username,
        private string $password,
    ) {
        $this->url = rtrim($url, '/').'/';
    }

    public function kind(): string
    {
        return 'webdav';
    }

    public function put(string $local, string $name): void
    {
        $handle = @fopen($local, 'rb');

        if ($handle === false) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }

        $part = $this->url.rawurlencode($name.'.part');

        try {
            $this->expect($this->send(fn (): Response => $this->request()
                ->withBody(Utils::streamFor($handle), 'application/gzip')
                ->put($part)));
        } finally {
            is_resource($handle) && fclose($handle);
        }

        $this->expect($this->send(fn (): Response => $this->request()
            ->withHeaders(['Destination' => $this->url.rawurlencode($name), 'Overwrite' => 'T'])
            ->send('MOVE', $part)));
    }

    public function names(): array
    {
        $response = $this->send(fn (): Response => $this->request()
            ->withHeaders(['Depth' => '1'])
            ->withBody('<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>', 'application/xml')
            ->send('PROPFIND', $this->url));
        $this->expect($response);

        $document = new DOMDocument;

        if (! @$document->loadXML($response->body(), LIBXML_NONET)) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }

        $names = [];

        foreach ($document->getElementsByTagNameNS('DAV:', 'href') as $href) {
            $path = (string) parse_url(trim($href->textContent), PHP_URL_PATH);

            if ($path !== '' && ! str_ends_with($path, '/')) {
                $names[] = rawurldecode(basename($path));
            }
        }

        return $names;
    }

    public function delete(string $name): void
    {
        $response = $this->send(fn (): Response => $this->request()->delete($this->url.rawurlencode($name)));

        if ($response->status() !== 404) {
            $this->expect($response);
        }
    }

    private function request(): PendingRequest
    {
        $request = Http::connectTimeout(10)
            ->timeout(self::TIMEOUT_SECONDS)
            ->withOptions([
                'allow_redirects' => false,
                'verify' => true,
                'curl' => [
                    CURLOPT_RESOLVE => [$this->endpoint->resolveEntry()],
                    CURLOPT_PROTOCOLS => $this->endpoint->scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
                    CURLOPT_NOPROXY => '*',
                    CURLOPT_LOW_SPEED_LIMIT => 1024,
                    CURLOPT_LOW_SPEED_TIME => 60,
                ],
            ]);

        return $this->username === '' ? $request : $request->withBasicAuth($this->username, $this->password);
    }

    /**
     * @param  callable(): Response  $request
     */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            throw new BackupTargetFailed(str_contains($exception->getMessage(), 'cURL error 28')
                ? BackupTargetFailed::TIMED_OUT
                : BackupTargetFailed::NOT_REACHABLE);
        }
    }

    private function expect(Response $response): void
    {
        if ($response->successful() || $response->status() === 207) {
            return;
        }

        throw new BackupTargetFailed(match ($response->status()) {
            401, 403 => BackupTargetFailed::SIGN_IN,
            404, 409 => BackupTargetFailed::FOLDER_MISSING,
            413, 507 => BackupTargetFailed::NO_SPACE,
            default => BackupTargetFailed::REFUSED,
        });
    }
}
