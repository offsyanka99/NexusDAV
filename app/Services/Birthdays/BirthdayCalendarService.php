<?php

namespace App\Services\Birthdays;

use App\Jobs\RefreshBirthdayCalendar;
use App\Models\BirthdayCalendar;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CalendarBackend;
use App\Services\Dav\CollectionService;
use App\Services\Dav\DavWriteLock;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\ContactFields;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\PortalCollections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Creates birthday calendars and keeps their events in step with the
 * contacts of the chosen address books (PR 92).
 *
 * A birthday calendar is a normal calendar of its owner, with events only,
 * that clients can read but not change (CalendarNode), like a holiday
 * calendar. Its events are written here, through the calendar backend, in
 * one transaction under the calendar's write lock, so a refresh moves the
 * sync token once per changed event and sends one push. Only the address
 * books the owner can read now are read: a book that was unshared, or all
 * of them while CardDAV is off, is not.
 */
final class BirthdayCalendarService
{
    public function __construct(
        private BirthdayEvents $events,
        private CollectionService $collections,
        private PortalCollections $portal,
    ) {}

    /**
     * @param  list<int>|null  $bookIds  null: the user's own address books
     */
    public function create(User $user, string $uri, string $displayName, string $color, ?array $bookIds = null): BirthdayCalendar
    {
        $bookIds = $bookIds === null ? $this->ownBooks($user) : $this->assertBooks($user, $bookIds);

        return DB::transaction(function () use ($user, $uri, $displayName, $color, $bookIds): BirthdayCalendar {
            $this->collections->createCalendar($user, $uri, $displayName, null, $color, false, false);

            $instance = CalendarInstance::query()
                ->where('principaluri', $user->principal_uri)
                ->where('uri', trim($uri))
                ->where('access', CalendarInstance::OWNER)
                ->firstOrFail();

            DavWriteLock::lockCalendar((int) $instance->calendarid);
            $birthday = BirthdayCalendar::query()->create([
                'calendar_id' => (int) $instance->calendarid,
                'addressbook_ids' => $bookIds,
            ]);

            $this->write($birthday, $instance);

            return $birthday;
        });
    }

    /**
     * New address books; the events follow.
     *
     * @param  list<int>  $bookIds
     */
    public function setBooks(BirthdayCalendar $birthday, User $owner, array $bookIds): BirthdayChanges
    {
        $bookIds = $this->assertBooks($owner, $bookIds);

        return $this->locked($birthday, function (BirthdayCalendar $row, CalendarInstance $instance) use ($bookIds): BirthdayChanges {
            $row->addressbook_ids = $bookIds;

            return $this->write($row, $instance);
        });
    }

    public function refresh(BirthdayCalendar $birthday): BirthdayChanges
    {
        return $this->locked($birthday, fn (BirthdayCalendar $row, CalendarInstance $instance): BirthdayChanges => $this->write($row, $instance));
    }

    /**
     * Refreshes every birthday calendar, so "Turns N" follows the date. A
     * calendar that fails is logged by id and the others go on.
     *
     * @return array{refreshed: int, failed: int}
     */
    public function refreshAll(): array
    {
        $counts = ['refreshed' => 0, 'failed' => 0];

        foreach (BirthdayCalendar::query()->orderBy('id')->lazyById(100) as $birthday) {
            try {
                $this->refresh($birthday);
                $counts['refreshed']++;
            } catch (Throwable $exception) {
                $counts['failed']++;
                Log::error('A birthday calendar could not be refreshed', ['calendar_id' => $birthday->calendar_id, 'error' => $exception::class]);
            }
        }

        return $counts;
    }

    /**
     * Queues one refresh of each birthday calendar that reads the address
     * book, after the write commits. A batch of card writes queues it once
     * while the job waits (RefreshBirthdayCalendar is unique per calendar).
     */
    public static function queueFor(int $addressBookId): void
    {
        $calendars = DB::table('birthday_calendars')
            ->where('addressbook_ids', 'like', '%'.$addressBookId.'%')
            ->get(['calendar_id', 'addressbook_ids']);

        foreach ($calendars as $calendar) {
            $ids = json_decode((string) $calendar->addressbook_ids, true);

            if (is_array($ids) && in_array($addressBookId, $ids, true)) {
                RefreshBirthdayCalendar::dispatch((int) $calendar->calendar_id)->afterCommit();
            }
        }
    }

    /**
     * The address books the owner can read now, by id.
     *
     * @return array<int, CollectionRef>
     */
    public function readableBooks(User $owner): array
    {
        $books = [];

        foreach ($this->portal->addressBooks($owner) as $ref) {
            $books[$ref->id] = $ref;
        }

        return $books;
    }

    /**
     * @return list<int>
     */
    public function ownBooks(User $owner): array
    {
        return array_values(array_map(static fn (CollectionRef $ref): int => $ref->id, array_filter($this->readableBooks($owner), static fn (CollectionRef $ref): bool => $ref->isOwner())));
    }

    /**
     * @param  callable(BirthdayCalendar, CalendarInstance): BirthdayChanges  $change
     */
    private function locked(BirthdayCalendar $birthday, callable $change): BirthdayChanges
    {
        return DB::transaction(function () use ($birthday, $change): BirthdayChanges {
            DavWriteLock::lockCalendar($birthday->calendar_id);

            $row = BirthdayCalendar::query()->lockForUpdate()->find($birthday->getKey());
            $instance = $row?->ownerInstance();

            if (! $row instanceof BirthdayCalendar || ! $instance instanceof CalendarInstance) {
                throw new InvalidArgumentException('That collection no longer exists.');
            }

            $changes = $change($row, $instance);
            $birthday->setRawAttributes($row->getAttributes(), true);

            return $changes;
        });
    }

    private function write(BirthdayCalendar $row, CalendarInstance $instance): BirthdayChanges
    {
        $owner = User::query()->where('username', Str::after((string) $instance->principaluri, 'principals/'))->first();

        if (! $owner instanceof User) {
            throw new InvalidArgumentException('That user no longer exists.');
        }

        // While CardDAV is off no address book can be read: the events stay.
        if (! filter_var(config('nexusdav.features.carddav', true), FILTER_VALIDATE_BOOLEAN)) {
            return new BirthdayChanges(0, 0, 0);
        }

        $calendarId = (int) $instance->calendarid;
        $id = [$calendarId, (int) $instance->getKey()];
        [$wanted, $skipped] = $this->wanted($row, $owner);
        $stored = [];

        foreach (DB::table('calendarobjects')->where('calendarid', $calendarId)->get(['uri', 'calendardata']) as $object) {
            $stored[(string) $object->uri] = BinaryValue::toString($object->calendardata);
        }

        $backend = new CalendarBackend(DB::connection()->getPdo());
        $added = $changed = $removed = 0;

        foreach ($wanted as $uri => $data) {
            if (! array_key_exists($uri, $stored)) {
                $backend->createCalendarObject($id, $uri, $data);
                $added++;
            } elseif ($stored[$uri] !== $data) {
                $backend->updateCalendarObject($id, $uri, $data);
                $changed++;
            }
        }

        foreach (array_keys(array_diff_key($stored, $wanted)) as $uri) {
            $backend->deleteCalendarObject($id, $uri);
            $removed++;
        }

        $row->last_refreshed_at = now();

        if (! $row->save()) {
            throw new RuntimeException('The birthday calendar could not be saved.');
        }

        return new BirthdayChanges($added, $changed, $removed, $skipped);
    }

    /**
     * The events the chosen books make now, and how many birthdays have no UID.
     *
     * @return array{0: array<string, string>, 1: int}
     */
    private function wanted(BirthdayCalendar $row, User $owner): array
    {
        $readable = $this->readableBooks($owner);
        $locale = $owner->resolvedLocale();
        $today = now($owner->resolvedTimezone())->format('Y-m-d');
        $stamp = $row->created_at ?? now();
        $events = [];
        $skipped = 0;

        foreach (array_unique(array_map('intval', $row->addressbook_ids)) as $bookId) {
            if (! isset($readable[$bookId])) {
                continue;
            }

            foreach (DB::table('cards')->where('addressbookid', $bookId)->select(['id', 'carddata'])->lazyById(200) as $object) {
                $card = $this->card(BinaryValue::toString($object->carddata));
                $birthday = $card === null ? null : BirthdayEvents::birthday($card);

                if ($card === null || $birthday === null) {
                    continue;
                }

                $contactUid = isset($card->UID) ? trim((string) $card->UID) : '';
                $name = $this->name($card);

                if ($contactUid === '' || $name === null) {
                    $skipped++;

                    continue;
                }

                $uid = BirthdayEvents::uid($bookId, $contactUid);
                $events[BirthdayEvents::uri($uid)] = $this->events->event($uid, $name, $birthday, $today, $locale, $stamp);
            }
        }

        ksort($events);

        return [$events, $skipped];
    }

    private function card(string $data): ?VCard
    {
        try {
            $card = Reader::read($data, Reader::OPTION_FORGIVING);
        } catch (Throwable) {
            return null;
        }

        return $card instanceof VCard ? $card : null;
    }

    private function name(VCard $card): ?string
    {
        $fields = ContactFields::read($card);

        try {
            return ContactFields::displayName($fields['display'], $fields['given'], $fields['family'], $fields['organization'], $fields['emails'][0]['value'] ?? '');
        } catch (InvalidItem) {
            return null;
        }
    }

    /**
     * @param  list<int>  $bookIds
     * @return list<int>
     */
    private function assertBooks(User $owner, array $bookIds): array
    {
        $readable = $this->readableBooks($owner);
        $bookIds = array_values(array_unique(array_map('intval', $bookIds)));
        sort($bookIds);

        if ($bookIds === []) {
            throw new InvalidArgumentException('Choose at least one address book.');
        }

        foreach ($bookIds as $bookId) {
            if (! isset($readable[$bookId])) {
                throw new InvalidArgumentException('That collection no longer exists.');
            }
        }

        return $bookIds;
    }
}
