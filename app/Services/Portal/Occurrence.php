<?php

namespace App\Services\Portal;

use Carbon\CarbonImmutable;

/**
 * One occurrence of an event in a time range, in the user's time zone: a
 * single event, or one instance of a series (recurrenceId is set). An
 * all-day occurrence starts at midnight and ends at the midnight after its
 * last day. The ETag is the stored object's when the grid read it, so a
 * change made from the grid is refused once a client changed the object.
 */
final class Occurrence
{
    public function __construct(
        public readonly CollectionRef $calendar,
        public readonly string $uri,
        public readonly string $uid,
        public readonly ?string $title,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly bool $allDay,
        public readonly bool $recurring,
        public readonly ?string $recurrenceId,
        public readonly bool $readOnly,
        public readonly ?string $etag = null,
        public readonly ?string $color = null,
    ) {}
}
