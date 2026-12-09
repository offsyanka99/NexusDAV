<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CalendarBackend;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Support\Principals;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Sabre\DAV\Locks\Backend\PDO as LockBackend;
use Sabre\VObject\Component\VCalendar;

/**
 * Events, tasks and notes (VEVENT, VTODO, VJOURNAL) of the user's calendars,
 * written through CalendarBackend like a CalDAV PUT or DELETE. A calendar
 * the user may only read, a holiday calendar, a component the calendar
 * does not take now (Tasks or Notes off) and another user's calendar are
 * refused.
 */
final class CalendarItemStore extends ItemStore
{
    /**
     * A new item from a form: a random UUID as its UID and <uid>.ics as its
     * URI (Decision 13).
     */
    public function createFromForm(User $user, int $calendarId, VCalendar $calendar): ItemResult
    {
        $uid = $this->newUid();

        foreach ($calendar->getComponents() as $component) {
            if ($component->name !== 'VTIMEZONE') {
                $component->remove('UID');
                $component->add('UID', $uid);
            }
        }

        return $this->create($user, $calendarId, $uid.'.ics', $calendar->serialize());
    }

    /**
     * Saves a series ended before an occurrence and the new series that goes
     * on from it (PR 78), in one transaction: both or neither. The new one
     * gets a random UID and <uid>.ics, as a new item from a form.
     */
    public function split(User $user, int $calendarId, string $uri, string $etag, string $data, VCalendar $next): ItemResult
    {
        $uid = $this->newUid();

        foreach ($next->getComponents() as $component) {
            if ($component->name !== 'VTIMEZONE') {
                $component->remove('UID');
                $component->add('UID', $uid);
            }
        }

        return $this->pipeline->write($user, CollectionRef::CALENDAR, $calendarId, function (CollectionRef $ref) use ($uri, $etag, $data, $next, $uid): ItemResult {
            $current = $this->current($ref, $uri) ?? throw new NotFound;

            if ($current['etag'] !== $etag) {
                throw new ChangedElsewhere;
            }

            $item = $this->validate($data, $ref);

            if ($current['uid'] !== null && $current['uid'] !== $item->uid) {
                throw new InvalidItem('The UID of an item cannot be changed.');
            }

            $following = $this->validate($next->serialize(), $ref);
            $this->writeExisting($ref, $uri, $item->data);

            return new ItemResult($uid.'.ics', $this->writeNew($ref, $uid.'.ics', $following->data), $uid);
        });
    }

    /**
     * Moves an item to another of the user's calendars (PR 77), with the
     * items that go with it (a task's subtasks): each is created in the
     * target with its UID and deleted from the source, in one transaction
     * holding both calendars' locks, so a client sees a delete and a create.
     * An item may carry new data (an edit saved with the move); else its
     * stored data moves. It keeps its URI unless the target has that name.
     * Any refusal (a stale ETag, a UID the target has, a component it does
     * not take, a WebDAV lock) moves nothing. Returns the first item's result.
     *
     * @param  non-empty-list<array{uri: string, etag: string, data?: string}>  $items
     */
    public function move(User $user, int $fromId, int $toId, array $items): ItemResult
    {
        if ($fromId === $toId) {
            throw new InvalidArgumentException('An item moves to another calendar.');
        }

        return $this->pipeline->writeBetween($user, $fromId, $toId, function (CollectionRef $from, CollectionRef $to) use ($items): ItemResult {
            $taken = array_fill_keys($this->storedUris($to), true);
            $results = [];

            foreach ($items as $item) {
                $current = $this->current($from, $item['uri']) ?? throw new NotFound;

                if ($current['etag'] !== $item['etag']) {
                    throw new ChangedElsewhere;
                }

                $valid = $this->validate($item['data'] ?? $this->stored($from, $item['uri']), $to);

                if ($current['uid'] !== null && $current['uid'] !== $valid->uid) {
                    throw new InvalidItem('The UID of an item cannot be changed.');
                }

                if ($this->uidTakenBy($to, $valid->uid, '') !== null) {
                    throw AlreadyExists::uid();
                }

                $uri = isset($taken[$item['uri']]) ? $this->uriFor($valid->uid, $taken) : $item['uri'];
                $this->assertUnlocked($from, $item['uri']);
                $this->assertUnlocked($to, $uri);
                $etag = $this->writeNew($to, $uri, $valid->data);
                $taken[$uri] = true;
                $this->backendDelete($from, $item['uri']);
                $results[] = new ItemResult($uri, $etag, $valid->uid);
            }

            return $results[0];
        });
    }

    protected function type(): string
    {
        return CollectionRef::CALENDAR;
    }

    protected function extension(): string
    {
        return '.ics';
    }

    protected function validate(string $data, CollectionRef $ref): ValidatedItem
    {
        return $this->validator->calendar($data, $ref);
    }

    protected function current(CollectionRef $ref, string $uri): ?array
    {
        $row = DB::table('calendarobjects')->where('calendarid', $ref->id)->where('uri', $uri)->first(['etag', 'uid']);

        if ($row === null) {
            return null;
        }

        return ['etag' => '"'.$row->etag.'"', 'uid' => is_string($row->uid) ? $row->uid : null];
    }

    protected function byUid(CollectionRef $ref): array
    {
        $objects = [];

        foreach (DB::table('calendarobjects')->where('calendarid', $ref->id)->select(['id', 'uri', 'uid', 'etag'])->lazyById(1000) as $row) {
            if (is_string($row->uid) && ! isset($objects[$row->uid])) {
                $objects[$row->uid] = ['uri' => (string) $row->uri, 'etag' => '"'.$row->etag.'"'];
            }
        }

        return $objects;
    }

    protected function storedUris(CollectionRef $ref): array
    {
        return DB::table('calendarobjects')->where('calendarid', $ref->id)->pluck('uri')->map(static fn (mixed $uri): string => (string) $uri)->all();
    }

    protected function uidTakenBy(CollectionRef $ref, string $uid, string $exceptUri): ?string
    {
        $uri = DB::table('calendarobjects')
            ->where('calendarid', $ref->id)
            ->where('uid', $uid)
            ->where('uri', '!=', $exceptUri)
            ->value('uri');

        return is_string($uri) ? $uri : null;
    }

    protected function backendCreate(CollectionRef $ref, string $uri, string $data): string
    {
        return (string) $this->backend()->createCalendarObject($ref->backendId(), $uri, $data);
    }

    protected function backendUpdate(CollectionRef $ref, string $uri, string $data): string
    {
        return (string) $this->backend()->updateCalendarObject($ref->backendId(), $uri, $data);
    }

    protected function backendDelete(CollectionRef $ref, string $uri): void
    {
        $this->backend()->deleteCalendarObject($ref->backendId(), $uri);
    }

    private function backend(): CalendarBackend
    {
        return app(CalendarBackend::class);
    }

    private function stored(CollectionRef $ref, string $uri): string
    {
        return BinaryValue::toString(DB::table('calendarobjects')->where('calendarid', $ref->id)->where('uri', $uri)->value('calendardata'));
    }

    /**
     * Refuses an object, or a calendar adding or losing it, that a WebDAV
     * client holds a lock on, through the owner's or any sharee's path: a
     * client's DELETE or PUT there would be refused with 423.
     */
    private function assertUnlocked(CollectionRef $ref, string $uri): void
    {
        $locks = new LockBackend(DB::connection()->getPdo());
        $instances = DB::table('calendarinstances')->where('calendarid', $ref->id)->get(['principaluri', 'uri']);

        foreach ($instances as $instance) {
            $calendar = 'calendars/'.Principals::username((string) $instance->principaluri).'/'.$instance->uri;

            if ($locks->getLocks($calendar, false) !== [] || $locks->getLocks($calendar.'/'.$uri, false) !== []) {
                throw new LockedItem(false);
            }
        }
    }
}
