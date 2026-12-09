<?php

namespace App\Services\Dav;

use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Server;

/**
 * A calendar-query with more candidates than CalendarBackend::MAX_CANDIDATES
 * (PR 124): 507 with the DAV:number-of-matches-within-limits element, as a
 * server answers a search it limited.
 */
final class TooManyCandidates extends InsufficientStorage
{
    public const MESSAGE = 'This query matches too many calendar items. Ask for a shorter time range.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function serialize(Server $server, \DOMElement $errorNode)
    {
        $document = $errorNode->ownerDocument;

        if ($document !== null) {
            $errorNode->appendChild($document->createElementNS('DAV:', 'd:number-of-matches-within-limits'));
        }
    }
}
