<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CalendarBackend;
use App\Services\Dav\ItemTrash;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Index\ItemIndexer;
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
        $this->assignUid($calendar, $uid);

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
        $this->assignUid($next, $uid);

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

    /**
     * Saves a parent and the subtasks edited with it, or nothing. One lock
     * (both calendars when the parent moves) and one transaction. A child
     * that did not change is not among the updates, so it is not rewritten.
     * WebDAV locks are checked only for a move, as move() does.
     */
    public function saveTree(User $user, int $calendarId, TreeWrite $write): void
    {
        $targetId = $write->targetId;

        if ($write->parentCreate !== null && $targetId !== null && $targetId !== $calendarId) {
            throw new InvalidArgumentException('A new item is created in its calendar.');
        }

        if ($targetId !== null && $targetId !== $calendarId) {
            $this->pipeline->writeBetween($user, $calendarId, $targetId, function (CollectionRef $from, CollectionRef $to) use ($user, $write): void {
                $this->writeTree($user, $from, $to, $write);
            });

            return;
        }

        $this->pipeline->write($user, $this->type(), $calendarId, function (CollectionRef $ref) use ($user, $write): void {
            $this->writeTree($user, $ref, null, $write);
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

    /**
     * Gives every component except a time zone this UID. The caller does
     * not touch the object afterwards when the sequence must stay 0.
     */
    private function assignUid(VCalendar $calendar, string $uid): void
    {
        foreach ($calendar->getComponents() as $component) {
            if ($component->name !== 'VTIMEZONE') {
                $component->remove('UID');
                $component->add('UID', $uid);
            }
        }
    }

    /**
     * The tree write, inside the pipeline's transaction and lock. Checks
     * and validation finish before the first delete.
     */
    private function writeTree(User $user, CollectionRef $source, ?CollectionRef $target, TreeWrite $write): void
    {
        $dest = $target ?? $source;
        $parent = $this->prepareParent($write, $source, $dest);
        $uid = $parent['uid'];
        $direct = [];

        if (! $parent['creating']) {
            foreach (ItemIndex::query()->where('calendar_id', $source->id)->ofKind(ItemIndex::TASK)->where('parent_uid', $uid)->where('uid', '!=', $uid)->pluck('uri') as $childUri) {
                $direct[(string) $childUri] = true;
            }
        }

        $this->refuseStaleChildren($source->id, $direct, $write->loaded);

        $allowed = [];

        foreach ($write->loaded as $row) {
            $loadedUri = (string) $row['uri'];

            if ($loadedUri !== '' && isset($direct[$loadedUri]) && ! isset($allowed[$loadedUri])) {
                $allowed[$loadedUri] = (string) $row['etag'];
            }
        }

        $live = [];

        foreach ($allowed as $loadedUri => $etag) {
            $current = $this->current($source, $loadedUri) ?? throw new NotFound;

            if ($etag === '' || $current['etag'] !== $etag) {
                throw new ChangedElsewhere;
            }

            $live[$loadedUri] = $current;
        }

        $updates = [];

        foreach ($write->childUpdates as $child) {
            $childUri = (string) $child['uri'];

            if (! isset($allowed[$childUri])) {
                continue;
            }

            $valid = $this->validate($child['data'], $dest);
            $currentUid = $live[$childUri]['uid'];

            if ($currentUid !== null && $currentUid !== $valid->uid) {
                throw new InvalidItem('The UID of an item cannot be changed.');
            }

            $updates[$childUri] = $valid->data;
        }

        $toDelete = [];
        $deleteUris = [];
        $tasks = app(PortalTasks::class);

        foreach ($write->childDeletes as $child) {
            $childUri = (string) $child['uri'];

            if (! isset($allowed[$childUri]) || isset($deleteUris[$childUri])) {
                continue;
            }

            $childUid = $live[$childUri]['uid'];

            if (is_string($childUid) && $childUid !== '') {
                foreach ($tasks->descendants($source->id, $childUid) as $descUri) {
                    if (isset($deleteUris[$descUri])) {
                        continue;
                    }

                    $desc = $this->current($source, $descUri) ?? throw new NotFound;
                    $toDelete[] = ['uri' => $descUri, 'etag' => $desc['etag']];
                    $deleteUris[$descUri] = true;
                }
            }

            if (! isset($deleteUris[$childUri])) {
                $toDelete[] = ['uri' => $childUri, 'etag' => $allowed[$childUri]];
                $deleteUris[$childUri] = true;
            }
        }

        $creates = [];

        foreach ($write->childCreates as $calendar) {
            $childUid = $this->newUid();
            $this->assignUid($calendar, $childUid);
            $editor = ItemEditor::forCalendar($calendar);
            $editor->set('RELATED-TO', $uid, ['RELTYPE' => 'PARENT']);
            $valid = $this->validate($editor->serialize(), $dest);
            $creates[] = ['uid' => $valid->uid, 'data' => $valid->data];
        }

        $moving = $target !== null;
        $payload = [];

        if ($moving) {
            $payload[] = ['uri' => $parent['uri'], 'etag' => (string) $parent['etag'], 'data' => $parent['data']];

            foreach ($tasks->descendants($source->id, $uid) as $descUri) {
                if (isset($deleteUris[$descUri])) {
                    continue;
                }

                if (isset($updates[$descUri])) {
                    $payload[] = ['uri' => $descUri, 'etag' => $allowed[$descUri], 'data' => $updates[$descUri]];

                    continue;
                }

                $current = $this->current($source, $descUri) ?? throw new NotFound;
                $payload[] = ['uri' => $descUri, 'etag' => $current['etag'], 'data' => $this->stored($source, $descUri)];
            }
        }

        foreach ($toDelete as $item) {
            $current = $this->current($source, $item['uri']) ?? throw new NotFound;

            if ($current['etag'] !== $item['etag']) {
                throw new ChangedElsewhere;
            }

            app(ItemTrash::class)->keeping($user, fn () => $this->backendDelete($source, $item['uri']));
        }

        if ($moving) {
            $this->transfer($source, $target, $payload);
            $this->writeCreates($target, $creates);

            return;
        }

        foreach ($updates as $childUri => $data) {
            if (isset($deleteUris[$childUri])) {
                continue;
            }

            $this->writeExisting($source, $childUri, $data);
        }

        if ($parent['creating']) {
            $taken = array_fill_keys($this->storedUris($source), true);
            $parentUri = isset($taken[$parent['uri']]) ? $this->uriFor($uid, $taken) : $parent['uri'];
            $this->writeNew($source, $parentUri, $parent['data']);
        } else {
            $this->writeExisting($source, $parent['uri'], $parent['data']);
        }

        $this->writeCreates($source, $creates);
    }

    /**
     * A loaded child the index does not call a direct child is ignored when
     * the index is current. A missing or old index row would skip that
     * child's edit, so the save is refused until the index is rebuilt.
     *
     * @param  array<string, true>  $direct
     * @param  list<array{uri: string, etag: string}>  $loaded
     */
    private function refuseStaleChildren(int $calendarId, array $direct, array $loaded): void
    {
        $missing = [];

        foreach ($loaded as $row) {
            $uri = (string) $row['uri'];

            if ($uri !== '' && ! isset($direct[$uri])) {
                $missing[$uri] = true;
            }
        }

        if ($missing === []) {
            return;
        }

        $versions = [];

        foreach (ItemIndex::query()->where('calendar_id', $calendarId)->whereIn('uri', array_keys($missing))->get(['uri', 'indexer_version']) as $index) {
            $versions[(string) $index->uri] = (int) $index->indexer_version;
        }

        foreach (array_keys($missing) as $uri) {
            if (($versions[$uri] ?? null) !== ItemIndexer::VERSION) {
                throw new InvalidItem('These tasks are still being indexed. Try again once that has finished.');
            }
        }
    }

    /**
     * @return array{uid: string, uri: string, etag: ?string, data: string, creating: bool}
     */
    private function prepareParent(TreeWrite $write, CollectionRef $source, CollectionRef $dest): array
    {
        if ($write->parentUpdate !== null) {
            $update = $write->parentUpdate;
            $current = $this->current($source, $update['uri']) ?? throw new NotFound;

            if ($current['etag'] !== $update['etag']) {
                throw new ChangedElsewhere;
            }

            $uid = $current['uid'];

            if ($uid === null || $uid === '') {
                throw new InvalidItem('The item has no UID.');
            }

            $valid = $this->validate($update['data'], $dest);

            if ($valid->uid !== $uid) {
                throw new InvalidItem('The UID of an item cannot be changed.');
            }

            return ['uid' => $uid, 'uri' => $update['uri'], 'etag' => $update['etag'], 'data' => $valid->data, 'creating' => false];
        }

        $calendar = $write->parentCreate ?? throw new InvalidArgumentException('A tree write updates or creates its parent.');
        $uid = $this->newUid();
        $this->assignUid($calendar, $uid);
        $valid = $this->validate($calendar->serialize(), $dest);

        return ['uid' => $valid->uid, 'uri' => $uid.'.ics', 'etag' => null, 'data' => $valid->data, 'creating' => true];
    }

    /**
     * Creates the new subtasks after the parent is in the calendar, so a
     * taken name is seen. The URI comes from the child's own UID.
     *
     * @param  list<array{uid: string, data: string}>  $creates
     */
    private function writeCreates(CollectionRef $ref, array $creates): void
    {
        if ($creates === []) {
            return;
        }

        $taken = array_fill_keys($this->storedUris($ref), true);

        foreach ($creates as $create) {
            $uri = $this->uriFor($create['uid'], $taken);
            $this->writeNew($ref, $uri, $create['data']);
            $taken[$uri] = true;
        }
    }

    /**
     * move()'s body: each item is created in the target and deleted from
     * the source, without a copy in Trash. Locks are checked here only.
     *
     * @param  non-empty-list<array{uri: string, etag: string, data: string}>  $items
     */
    private function transfer(CollectionRef $from, CollectionRef $to, array $items): void
    {
        $taken = array_fill_keys($this->storedUris($to), true);

        foreach ($items as $item) {
            $current = $this->current($from, $item['uri']) ?? throw new NotFound;

            if ($current['etag'] !== $item['etag']) {
                throw new ChangedElsewhere;
            }

            $valid = $this->validate($item['data'], $to);

            if ($current['uid'] !== null && $current['uid'] !== $valid->uid) {
                throw new InvalidItem('The UID of an item cannot be changed.');
            }

            if ($this->uidTakenBy($to, $valid->uid, '') !== null) {
                throw AlreadyExists::uid();
            }

            $uri = isset($taken[$item['uri']]) ? $this->uriFor($valid->uid, $taken) : $item['uri'];
            $this->assertUnlocked($from, $item['uri']);
            $this->assertUnlocked($to, $uri);
            $this->writeNew($to, $uri, $valid->data);
            $taken[$uri] = true;
            $this->backendDelete($from, $item['uri']);
        }
    }
}
