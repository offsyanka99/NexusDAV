<?php

namespace App\Services\External;

/**
 * One answer of a feed server: the status, the headers a refresh uses and
 * the body, cut at FeedFetcher::MAX_BYTES (truncated).
 */
final readonly class FeedResponse
{
    public function __construct(
        public int $status,
        public string $body = '',
        public ?string $etag = null,
        public ?string $lastModified = null,
        public ?string $location = null,
        public bool $truncated = false,
    ) {}
}
