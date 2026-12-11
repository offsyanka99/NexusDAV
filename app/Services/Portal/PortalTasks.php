<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The user's tasks for the Tasks app (PR 56), from item_index: the tasks of
 * the calendars the user sees that hold tasks, with subtasks placed under
 * their parent (RELATED-TO with RELTYPE=PARENT, in the same calendar). A
 * subtask whose parent is not listed (hidden as completed, or in no list
 * the user sees) is shown on its own.
 */
final class PortalTasks
{
    use ListsCalendarItems;

    /**
     * Subtasks deeper than this are drawn at this depth.
     */
    public const MAX_DEPTH = 5;

    /**
     * What a row shows and sorts by; never search_text, which can be large.
     */
    private const COLUMNS = ['id', 'calendar_id', 'uri', 'uid', 'title', 'due_at', 'all_day', 'floating', 'completed_at', 'status', 'percent_complete', 'parent_uid', 'sort_order', 'sort_key', 'recurring'];

    public function __construct(private PortalCollections $collections) {}

    /**
     * The calendars the user sees that take tasks now.
     *
     * @return list<CollectionRef>
     */
    public function lists(User $user): array
    {
        return $this->calendarsTaking($user, 'VTODO');
    }

    /**
     * The tasks in tree order: open before completed, then by due date (none
     * last), then by title; each task's subtasks follow it, one level deeper.
     * At most MAX_ITEMS: open before completed, then the earliest due.
     *
     * @return list<array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, due: ?CarbonImmutable, dueHasTime: bool, overdue: bool, status: string, done: bool, percent: ?int, recurring: bool, depth: int, parentUid: ?string, sortOrder: ?int, sortKey: ?int}>
     */
    public function rows(User $user, ?int $listId = null, bool $showCompleted = false, ?string $search = null): array
    {
        $lists = self::chosen($this->lists($user), $listId);

        if ($lists === []) {
            return [];
        }

        $query = $this->query($lists, $showCompleted, $search)
            ->orderByRaw("CASE WHEN completed_at IS NOT NULL OR UPPER(status) = 'COMPLETED' THEN 1 ELSE 0 END")
            ->orderByRaw('due_at IS NULL')
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit(self::MAX_ITEMS);
        $timezone = PortalTime::timezone($user);
        $now = CarbonImmutable::now($timezone);
        $rows = [];

        foreach ($query->get(self::COLUMNS) as $index) {
            $rows[] = $this->row($index, $lists[(int) $index->calendar_id], $timezone, $now);
        }

        return $this->tree($rows);
    }

    /**
     * Whether rows() leaves tasks out.
     */
    public function capped(User $user, ?int $listId = null, bool $showCompleted = false, ?string $search = null): bool
    {
        $lists = self::chosen($this->lists($user), $listId);

        return $lists !== [] && $this->query($lists, $showCompleted, $search)->skip(self::MAX_ITEMS)->take(1)->exists();
    }

    /**
     * Open tasks whose due moment has passed, in the user's zone; a due date
     * without a time is overdue from the next day.
     *
     * @return list<array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, due: ?CarbonImmutable, dueHasTime: bool, overdue: bool, status: string, done: bool, percent: ?int, recurring: bool, depth: int, parentUid: ?string, sortOrder: ?int, sortKey: ?int}>
     */
    public function overdue(User $user, int $limit): array
    {
        $rows = array_values(array_filter($this->rows($user), static fn (array $row): bool => $row['overdue']));
        usort($rows, static fn (array $a, array $b): int => $a['due'] <=> $b['due']);

        return array_slice(array_map(static fn (array $row): array => [...$row, 'depth' => 0], $rows), 0, $limit);
    }

    /**
     * The URIs of the task's subtasks at every depth, deepest first, from the
     * same calendar.
     *
     * @return list<string>
     */
    public function descendants(int $calendarId, string $uid): array
    {
        $children = [];

        foreach (ItemIndex::query()->where('calendar_id', $calendarId)->ofKind(ItemIndex::TASK)->whereNotNull('parent_uid')->get(['uri', 'uid', 'parent_uid']) as $row) {
            $children[(string) $row->parent_uid][] = ['uri' => (string) $row->uri, 'uid' => (string) $row->uid];
        }

        $found = [];
        $seen = [$uid => true];
        $walk = function (string $parent) use (&$walk, &$found, &$seen, $children): void {
            foreach ($children[$parent] ?? [] as $child) {
                if (isset($seen[$child['uid']])) {
                    continue;
                }

                $seen[$child['uid']] = true;
                $walk($child['uid']);
                $found[] = $child['uri'];
            }
        };
        $walk($uid);

        return $found;
    }

    /**
     * The parent's direct subtasks in this calendar, in the order the editor
     * and the table share: by sort key when any sibling has a usable
     * X-APPLE-SORT-ORDER, otherwise open, then due date, then title.
     * Completed ones are included. A task is not its own child. A child
     * with no stored object is left out.
     *
     * @return list<ChildRef>
     */
    public function children(int $calendarId, string $parentUid): array
    {
        $indexes = ItemIndex::query()
            ->where('calendar_id', $calendarId)
            ->ofKind(ItemIndex::TASK)
            ->where('parent_uid', $parentUid)
            ->where('uid', '!=', $parentUid)
            ->whereNotNull('uri')
            ->get(self::COLUMNS);

        if ($indexes->isEmpty()) {
            return [];
        }

        $uris = [];
        $roots = [];

        foreach ($indexes as $index) {
            $uris[] = (string) $index->uri;

            if (is_string($index->uid) && $index->uid !== '') {
                $roots[] = $index->uid;
            }
        }

        $etags = DB::table('calendarobjects')->where('calendarid', $calendarId)->whereIn('uri', $uris)->pluck('etag', 'uri');

        $counts = $this->descendantCounts($calendarId, $roots);
        $timezone = PortalTime::timezone();
        $refs = [];

        foreach ($indexes as $index) {
            $etag = $etags[$index->uri] ?? null;

            if (! is_string($etag) || ! is_string($index->uid) || $index->uid === '') {
                continue;
            }

            $status = strtoupper((string) $index->status);
            $refs[] = new ChildRef(
                uri: (string) $index->uri,
                uid: $index->uid,
                etag: '"'.$etag.'"',
                sortOrder: $index->sort_order === null ? null : (int) $index->sort_order,
                sortKey: $index->sort_key === null ? null : (int) $index->sort_key,
                descendants: $counts[$index->uid] ?? 0,
                recurring: (bool) $index->recurring,
                done: $index->completed_at !== null || $status === 'COMPLETED',
                due: $this->childDue($index, $timezone),
                title: filled($index->title) ? (string) $index->title : __('(No title)'),
            );
        }

        return $this->orderChildren($refs);
    }

    /**
     * The kind of the parent in the same calendar, when this task is its
     * subtask: a task, or a note or journal entry. Null when it has none.
     */
    public function parentKind(int $calendarId, string $uri): ?string
    {
        $parent = ItemIndex::query()->where('calendar_id', $calendarId)->where('uri', $uri)->ofKind(ItemIndex::TASK)->value('parent_uid');

        if (! is_string($parent) || $parent === '') {
            return null;
        }

        $kind = ItemIndex::query()
            ->where('calendar_id', $calendarId)
            ->where('uid', $parent)
            ->where('uri', '!=', $uri)
            ->whereIn('kind', [ItemIndex::TASK, ItemIndex::NOTE])
            ->value('kind');

        return is_string($kind) && ($kind === ItemIndex::TASK || $kind === ItemIndex::NOTE) ? $kind : null;
    }

    /**
     * Whether the task is a subtask of a task or a note in the same calendar.
     */
    public function hasParent(int $calendarId, string $uri): bool
    {
        return $this->parentKind($calendarId, $uri) !== null;
    }

    /**
     * Why this task cannot move to another calendar on its own, or null
     * when it can. A note parent and a task parent say so differently.
     */
    public function moveRefusal(int $calendarId, string $uri): ?string
    {
        return match ($this->parentKind($calendarId, $uri)) {
            ItemIndex::TASK => 'A subtask moves with its parent task.',
            ItemIndex::NOTE => 'A subtask moves with its parent.',
            default => null,
        };
    }

    /**
     * @param  array<int, CollectionRef>  $lists
     * @return Builder<ItemIndex>
     */
    private function query(array $lists, bool $showCompleted, ?string $search): Builder
    {
        $query = self::items($lists, ItemIndex::TASK, $search);

        if (! $showCompleted) {
            $query->whereNull('completed_at')->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['COMPLETED', 'CANCELLED']));
        }

        return $query;
    }

    /**
     * @return array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, due: ?CarbonImmutable, dueHasTime: bool, overdue: bool, status: string, done: bool, percent: ?int, recurring: bool, depth: int, parentUid: ?string, sortOrder: ?int, sortKey: ?int}
     */
    private function row(ItemIndex $index, CollectionRef $list, string $timezone, CarbonImmutable $now): array
    {
        $status = strtoupper((string) $index->status);
        $done = $index->completed_at !== null || $status === 'COMPLETED';
        $closed = $done || $status === 'CANCELLED';
        $due = null;
        $overdue = false;

        if ($index->due_at !== null) {
            // All-day dates and floating times are wall-clock values stored as if UTC.
            $due = $index->all_day || $index->floating
                ? CarbonImmutable::parse($index->due_at->format('Y-m-d H:i:s'), $timezone)
                : CarbonImmutable::instance($index->due_at)->setTimezone($timezone);
            $overdue = ! $closed && ($index->all_day ? $due->startOfDay() < $now->startOfDay() : $due < $now);
        }

        return [
            'id' => (int) $index->id,
            'calendar' => $list,
            'uri' => $index->uri,
            'uid' => $index->uid,
            'title' => filled($index->title) ? (string) $index->title : __('(No title)'),
            'due' => $due,
            'dueHasTime' => $due !== null && ! $index->all_day,
            'overdue' => $overdue,
            'status' => $done ? 'COMPLETED' : ($status === '' ? 'NEEDS-ACTION' : $status),
            'done' => $done,
            // A completed task is 100 % whatever its PERCENT-COMPLETE says; an open one shows what its app wrote.
            'percent' => $done ? 100 : $index->percent_complete,
            'recurring' => $index->recurring,
            'depth' => 0,
            'parentUid' => $index->parent_uid,
            'sortOrder' => $index->sort_order === null ? null : (int) $index->sort_order,
            'sortKey' => $index->sort_key === null ? null : (int) $index->sort_key,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function tree(array $rows): array
    {
        $byUid = [];

        foreach ($rows as $row) {
            if ($row['uid'] !== null) {
                $byUid[$row['calendar']->id.'/'.$row['uid']] = true;
            }
        }

        $roots = [];
        $children = [];

        foreach ($rows as $row) {
            $parent = $row['parentUid'] !== null ? $row['calendar']->id.'/'.$row['parentUid'] : null;

            if ($parent !== null && isset($byUid[$parent]) && $row['parentUid'] !== $row['uid']) {
                $children[$parent][] = $row;
            } else {
                $roots[] = $row;
            }
        }

        $plain = function (array $a, array $b): int {
            $aDue = $a['due'] ?? null;
            $bDue = $b['due'] ?? null;

            return $this->plainOrder(
                (bool) ($a['done'] ?? false),
                $aDue instanceof CarbonImmutable ? $aDue : null,
                (string) ($a['title'] ?? ''),
                (bool) ($b['done'] ?? false),
                $bDue instanceof CarbonImmutable ? $bDue : null,
                (string) ($b['title'] ?? ''),
            );
        };
        $sortedParents = $this->parentsUsingSort($rows);
        $ordered = [];
        $placed = [];
        $add = function (array $row, int $depth) use (&$add, &$ordered, &$placed, $children, $plain, $sortedParents): void {
            $key = $row['calendar']->id.'/'.$row['uri'];

            if (isset($placed[$key])) {
                return;
            }

            $placed[$key] = true;
            $ordered[] = [...$row, 'depth' => min($depth, self::MAX_DEPTH)];
            $parent = $row['calendar']->id.'/'.(string) $row['uid'];
            $mine = $this->orderRows($children[$parent] ?? [], $plain, isset($sortedParents[$parent]));

            foreach ($mine as $child) {
                $add($child, $depth + 1);
            }
        };

        usort($roots, $plain);

        foreach ($roots as $root) {
            $add($root, 0);
        }

        // A cycle of parents has no root: list what is left on its own.
        foreach ($rows as $row) {
            $add($row, 0);
        }

        return $ordered;
    }

    /**
     * Siblings follow the sort key when any direct child of that parent has
     * a usable sort number, including one the table is not showing. Roots
     * do not call this. Null keys sort last; the plain order breaks ties.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>, array<string, mixed>): int  $plain
     * @return list<array<string, mixed>>
     */
    private function orderRows(array $rows, callable $plain, bool $usesSort): array
    {
        return $this->orderBySort($rows, $usesSort, static function (array $row): ?int {
            $key = $row['sortKey'] ?? null;

            return is_int($key) ? $key : null;
        }, $plain);
    }

    /**
     * @param  list<ChildRef>  $children
     * @return list<ChildRef>
     */
    private function orderChildren(array $children): array
    {
        $usesSort = false;

        foreach ($children as $child) {
            if ($child->sortOrder !== null) {
                $usesSort = true;

                break;
            }
        }

        $plain = fn (ChildRef $a, ChildRef $b): int => $this->plainOrder($a->done, $a->due, $a->title, $b->done, $b->due, $b->title);

        return $this->orderBySort($children, $usesSort, static fn (ChildRef $child): ?int => $child->sortKey, $plain);
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T): ?int  $sortKey
     * @param  callable(T, T): int  $plain
     * @return list<T>
     */
    private function orderBySort(array $items, bool $usesSort, callable $sortKey, callable $plain): array
    {
        if (! $usesSort) {
            usort($items, $plain);

            return $items;
        }

        usort($items, static function (mixed $a, mixed $b) use ($sortKey, $plain): int {
            $aKey = $sortKey($a);
            $bKey = $sortKey($b);

            if (! is_int($aKey) || ! is_int($bKey)) {
                if (is_int($aKey) === is_int($bKey)) {
                    return $plain($a, $b);
                }

                return is_int($aKey) ? -1 : 1;
            }

            if ($aKey !== $bKey) {
                return $aKey <=> $bKey;
            }

            return $plain($a, $b);
        });

        return $items;
    }

    private function plainOrder(bool $aDone, ?CarbonImmutable $aDue, string $aTitle, bool $bDone, ?CarbonImmutable $bDue, string $bTitle): int
    {
        return [$aDone, $aDue === null, $aDue?->getTimestamp() ?? 0, mb_strtolower($aTitle)]
            <=> [$bDone, $bDue === null, $bDue?->getTimestamp() ?? 0, mb_strtolower($bTitle)];
    }

    /**
     * Parents that have a direct child with a usable sort number. The table
     * asks this of every child, not only the rows on screen, so a completed
     * or filtered-out sibling still puts the rest in sort order. A task that
     * names itself is not that child.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, true>
     */
    private function parentsUsingSort(array $rows): array
    {
        $calendarIds = [];

        foreach ($rows as $row) {
            $calendarIds[(int) $row['calendar']->id] = true;
        }

        if ($calendarIds === []) {
            return [];
        }

        $found = [];

        foreach (ItemIndex::query()
            ->whereIn('calendar_id', array_keys($calendarIds))
            ->ofKind(ItemIndex::TASK)
            ->whereNotNull('sort_order')
            ->whereNotNull('parent_uid')
            ->whereColumn('uid', '!=', 'parent_uid')
            ->get(['calendar_id', 'parent_uid']) as $index) {
            $found[(int) $index->calendar_id.'/'.$index->parent_uid] = true;
        }

        return $found;
    }

    /**
     * How many tasks hang under each of these UIDs, at every depth. Only
     * those UIDs are counted. A cycle counts each task once, and a task is
     * not a descendant of itself. A count made while walking a cycle is not
     * reused, because that walk had already cut the cycle.
     *
     * @param  list<string>  $roots
     * @return array<string, int>
     */
    private function descendantCounts(int $calendarId, array $roots): array
    {
        if ($roots === []) {
            return [];
        }

        $byParent = [];

        foreach (ItemIndex::query()->where('calendar_id', $calendarId)->ofKind(ItemIndex::TASK)->whereNotNull('uid')->whereNotNull('parent_uid')->get(['uid', 'parent_uid']) as $row) {
            $parent = (string) $row->parent_uid;
            $uid = (string) $row->uid;

            if ($parent !== '' && $uid !== '' && $uid !== $parent) {
                $byParent[$parent][] = $uid;
            }
        }

        $counts = [];
        $count = function (string $uid, array $seen) use (&$count, &$counts, $byParent): int {
            if ($seen === [] && array_key_exists($uid, $counts)) {
                return $counts[$uid];
            }

            if (isset($seen[$uid])) {
                return 0;
            }

            $seen[$uid] = true;
            $total = 0;

            foreach ($byParent[$uid] ?? [] as $child) {
                if (isset($seen[$child])) {
                    continue;
                }

                $total += 1 + $count($child, $seen);
            }

            if (count($seen) === 1) {
                $counts[$uid] = $total;
            }

            return $total;
        };

        foreach ($roots as $uid) {
            $count($uid, []);
        }

        return $counts;
    }

    private function childDue(ItemIndex $index, string $timezone): ?CarbonImmutable
    {
        if ($index->due_at === null) {
            return null;
        }

        return $index->all_day || $index->floating
            ? CarbonImmutable::parse($index->due_at->format('Y-m-d H:i:s'), $timezone)
            : CarbonImmutable::instance($index->due_at)->setTimezone($timezone);
    }
}
