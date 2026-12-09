<?php

namespace App\Services\Dav;

use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Server;

/**
 * 507 with Retry-After: the user has a quota and their files have not been
 * counted yet, and the count did not finish in time; it goes on in the
 * worker (PR 122).
 */
final class StorageCounting extends InsufficientStorage
{
    public const MESSAGE = 'Your storage is being counted. Try again in a minute.';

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
