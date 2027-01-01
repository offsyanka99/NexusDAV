<?php

namespace App\Services\External;

/**
 * What a refresh wrote to an external calendar. notModified: the server
 * said the feed had not changed.
 */
final readonly class ExternalChanges
{
    public function __construct(
        public int $added,
        public int $changed,
        public int $removed,
        public bool $notModified = false,
    ) {}

    public function none(): bool
    {
        return $this->added === 0 && $this->changed === 0 && $this->removed === 0;
    }
}
