<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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
    private const COLUMNS = ['id', 'calendar_id', 'uri', 'uid', 'title', 'due_at', 'all_day', 'floating', 'completed_at', 'status', 'percent_complete', 'recurring', 'parent_uid'];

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
     * @return list<array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, due: ?CarbonImmutable, dueHasTime: bool, overdue: bool, status: string, done: bool, percent: ?int, recurring: bool, depth: int, parentUid: ?string}>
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
     * @return list<array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, due: ?CarbonImmutable, dueHasTime: bool, overdue: bool, status: string, done: bool, percent: ?int, recurring: bool, depth: int, parentUid: ?string}>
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
     * Whether the task is a subtask: its parent (RELATED-TO) is a task of
     * the same calendar.
     */
    public function hasParent(int $calendarId, string $uri): bool
    {
        $parent = ItemIndex::query()->where('calendar_id', $calendarId)->where('uri', $uri)->ofKind(ItemIndex::TASK)->value('parent_uid');

        return is_string($parent) && $parent !== '' && ItemIndex::query()
            ->where('calendar_id', $calendarId)
            ->ofKind(ItemIndex::TASK)
            ->where('uid', $parent)
            ->where('uri', '!=', $uri)
            ->exists();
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
     * @return array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, due: ?CarbonImmutable, dueHasTime: bool, overdue: bool, status: string, done: bool, percent: ?int, recurring: bool, depth: int, parentUid: ?string}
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

        $order = static fn (array $a, array $b): int => [$a['done'], $a['due'] === null, $a['due']?->getTimestamp() ?? 0, mb_strtolower($a['title'])]
            <=> [$b['done'], $b['due'] === null, $b['due']?->getTimestamp() ?? 0, mb_strtolower($b['title'])];
        $ordered = [];
        $placed = [];
        $add = function (array $row, int $depth) use (&$add, &$ordered, &$placed, $children, $order): void {
            $key = $row['calendar']->id.'/'.$row['uri'];

            if (isset($placed[$key])) {
                return;
            }

            $placed[$key] = true;
            $ordered[] = [...$row, 'depth' => min($depth, self::MAX_DEPTH)];
            $mine = $children[$row['calendar']->id.'/'.$row['uid']] ?? [];
            usort($mine, $order);

            foreach ($mine as $child) {
                $add($child, $depth + 1);
            }
        };

        usort($roots, $order);

        foreach ($roots as $root) {
            $add($root, 0);
        }

        // A cycle of parents has no root: list what is left on its own.
        foreach ($rows as $row) {
            $add($row, 0);
        }

        return $ordered;
    }
}
