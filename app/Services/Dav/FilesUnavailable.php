<?php

namespace App\Services\Dav;

use Sabre\DAV\Exception\ServiceUnavailable;
use Sabre\DAV\Server;

/**
 * 503 with Retry-After for /dav/files while the file storage folder does not
 * hold this server's files: its volume is not mounted (FilesVolume, M34).
 */
final class FilesUnavailable extends ServiceUnavailable
{
    public const MESSAGE = 'The file storage is not available.';

    public const RETRY_SECONDS = 60;

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    /**
     * @return array<string, string>
     */
    public function getHTTPHeaders(Server $server)
    {
        return ['Retry-After' => (string) self::RETRY_SECONDS];
    }
}
