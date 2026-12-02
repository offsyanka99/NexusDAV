<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;

/**
 * The user's notes for the Notes app (PR 57), from item_index: the notes
 * (VJOURNAL) of the calendars the user sees that hold notes.
 */
final class PortalNotes
{
    public function __construct(private PortalCollections $collections) {}

    /**
     * The calendars the user sees that take notes now.
     *
     * @return list<CollectionRef>
     */
    public function lists(User $user): array
    {
        $lists = array_values(array_filter($this->collections->calendars($user), static fn (CollectionRef $ref): bool => $ref->takes('VJOURNAL')));
        usort($lists, static fn (CollectionRef $a, CollectionRef $b): int => [! $a->isOwner(), mb_strtolower($a->name)] <=> [! $b->isOwner(), mb_strtolower($b->name)]);

        return $lists;
    }

    /**
     * The notes, newest date first; notes without a date after them, by
     * title.
     *
     * @return list<array{id: int, calendar: CollectionRef, uri: string, title: string, date: ?CarbonImmutable, recurring: bool}>
     */
    public function rows(User $user, ?int $listId = null, ?string $search = null): array
    {
        $lists = [];

        foreach ($this->lists($user) as $ref) {
            if ($listId === null || $ref->id === $listId) {
                $lists[$ref->id] = $ref;
            }
        }

        if ($lists === []) {
            return [];
        }

        $query = ItemIndex::query()->inCollections(array_values($lists))->ofKind(ItemIndex::NOTE);

        if ($search !== null && trim($search) !== '') {
            $query->search($search);
        }

        $timezone = PortalTime::timezone($user);
        $rows = [];

        foreach ($query->get() as $index) {
            $date = null;

            if ($index->starts_at !== null) {
                // All-day dates and floating times are wall-clock values stored as if UTC.
                $date = $index->all_day || $index->floating
                    ? CarbonImmutable::parse($index->starts_at->format('Y-m-d H:i:s'), $timezone)
                    : CarbonImmutable::instance($index->starts_at)->setTimezone($timezone);
            }

            $rows[] = [
                'id' => (int) $index->id,
                'calendar' => $lists[(int) $index->calendar_id],
                'uri' => (string) $index->uri,
                'title' => filled($index->title) ? (string) $index->title : __('(No title)'),
                'date' => $date,
                'recurring' => (bool) $index->recurring,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['date'] === null, -($a['date']?->getTimestamp() ?? 0), mb_strtolower($a['title'])]
            <=> [$b['date'] === null, -($b['date']?->getTimestamp() ?? 0), mb_strtolower($b['title'])]);

        return $rows;
    }
}
