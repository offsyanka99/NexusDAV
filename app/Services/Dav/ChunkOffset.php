<?php

namespace App\Services\Dav;

use RuntimeException;

/**
 * A chunk of a chunked upload sent for an offset past what the upload
 * holds; the client goes on from $received.
 */
final class ChunkOffset extends RuntimeException
{
    public function __construct(public readonly int $received)
    {
        parent::__construct('The upload holds '.$received.' bytes.');
    }
}
