<?php

namespace App\Services\Portal;

use Carbon\CarbonImmutable;

/**
 * One direct subtask of a task or a note, as the editor lists it: the
 * stored object, its sort, and how many subtasks of its own it has. The
 * ETag is quoted, as a form keeps it.
 */
final readonly class ChildRef
{
    public function __construct(
        public string $uri,
        public string $uid,
        public string $etag,
        public ?int $sortOrder,
        public ?int $sortKey,
        public int $descendants,
        public bool $recurring,
        public bool $done,
        public ?CarbonImmutable $due,
        public string $title,
    ) {}
}
