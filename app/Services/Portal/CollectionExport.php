<?php

namespace App\Services\Portal;

use App\Models\User;
use Generator;
use Throwable;

/**
 * A calendar as one .ics and an address book as one .vcf (PR 62), read
 * through the readers, so only collections the user sees can be exported
 * (another user's id is NotFound). Both are generated object by object, in
 * chunks, so a large collection is never in memory at once.
 *
 * The calendar file holds every event, task and note, and each VTIMEZONE
 * once, before the first object that uses it. An address book file holds
 * every card as stored, so each keeps its vCard version, photo and fields.
 */
final class CollectionExport
{
    /**
     * Objects the last export left out because they could not be read.
     */
    public int $skipped = 0;

    public function __construct(
        private CalendarItemReader $calendars,
        private ContactReader $contacts,
        private PortalCollections $collections,
    ) {}

    /**
     * The collection the user may export, read again now.
     */
    public function collection(User $user, string $type, int $id): CollectionRef
    {
        return $this->collections->find($user, $type, $id);
    }

    /**
     * @return Generator<int, string>
     */
    public function calendar(User $user, int $calendarId): Generator
    {
        $items = $this->calendars->all($user, $calendarId);
        $this->skipped = 0;

        yield "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//NexusDAV//Export//EN\r\nCALSCALE:GREGORIAN\r\n";

        $zones = [];

        foreach ($items as $item) {
            try {
                $object = $item->calendar();
            } catch (Throwable) {
                $this->skipped++;

                continue;
            }

            foreach ($object->getComponents() as $component) {
                if ($component->name === 'VTIMEZONE') {
                    $tzid = (string) ($component->TZID ?? '');

                    if (isset($zones[$tzid])) {
                        continue;
                    }

                    $zones[$tzid] = true;
                }

                yield $component->serialize();
            }

            $object->destroy();
        }

        yield "END:VCALENDAR\r\n";
    }

    /**
     * @return Generator<int, string>
     */
    public function addressBook(User $user, int $addressBookId): Generator
    {
        $this->skipped = 0;

        foreach ($this->contacts->all($user, $addressBookId) as $item) {
            $text = trim($item->data);

            if ($text === '') {
                $this->skipped++;

                continue;
            }

            yield preg_replace('/\r\n|\r|\n/', "\r\n", $text)."\r\n";
        }
    }
}
