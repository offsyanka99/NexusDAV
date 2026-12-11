<?php

namespace App\Services\Portal;

use InvalidArgumentException;
use Sabre\VObject\Component\VCalendar;

/**
 * One save of a task or a note and the subtasks edited with it.
 * CalendarItemStore::saveTree writes the whole tree or nothing.
 *
 * The parent is an update or a create, not both. A create has no UID yet:
 * the store assigns it. A child create has no UID and no RELATED-TO yet;
 * the store adds both. Child updates and deletes name objects the dialog
 * loaded. $loaded is that set, with the ETags the dialog opened on.
 */
final readonly class TreeWrite
{
    /**
     * @param  array{uri: string, etag: string, data: string}|null  $parentUpdate
     * @param  list<array{uri: string, etag: string, data: string}>  $childUpdates
     * @param  list<VCalendar>  $childCreates
     * @param  list<array{uri: string, etag: string}>  $childDeletes
     * @param  list<array{uri: string, etag: string}>  $loaded
     */
    public function __construct(
        public ?array $parentUpdate,
        public ?VCalendar $parentCreate,
        public array $childUpdates,
        public array $childCreates,
        public array $childDeletes,
        public array $loaded,
        public ?int $targetId = null,
    ) {
        if (($parentUpdate === null) === ($parentCreate === null)) {
            throw new InvalidArgumentException('A tree write updates or creates its parent.');
        }
    }
}
