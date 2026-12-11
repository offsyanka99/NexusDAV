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
    use ListsCalendarItems;

    /**
     * What a row shows and sorts by; never search_text, which can be large.
     */
    private const COLUMNS = ['id', 'calendar_id', 'uri', 'uid', 'title', 'starts_at', 'all_day', 'floating', 'recurring'];

    public function __construct(private PortalCollections $collections) {}

    /**
     * The calendars the user sees that take notes now.
     *
     * @return list<CollectionRef>
     */
    public function lists(User $user): array
    {
        return $this->calendarsTaking($user, 'VJOURNAL');
    }

    /**
     * The notes, newest date first; notes without a date after them, by
     * title. At most MAX_ITEMS, the newest.
     *
     * @return list<array{id: int, calendar: CollectionRef, uri: string, uid: ?string, title: string, date: ?CarbonImmutable, recurring: bool}>
     */
    public function rows(User $user, ?int $listId = null, ?string $search = null): array
    {
        $lists = self::chosen($this->lists($user), $listId);

        if ($lists === []) {
            return [];
        }

        $timezone = PortalTime::timezone($user);
        $rows = [];
        $query = self::items($lists, ItemIndex::NOTE, $search)
            ->orderByRaw('starts_at IS NULL')
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ITEMS);

        foreach ($query->get(self::COLUMNS) as $index) {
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
                'uid' => is_string($index->uid) && $index->uid !== '' ? $index->uid : null,
                'title' => filled($index->title) ? (string) $index->title : __('(No title)'),
                'date' => $date,
                'recurring' => (bool) $index->recurring,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['date'] === null, -($a['date']?->getTimestamp() ?? 0), mb_strtolower($a['title'])]
            <=> [$b['date'] === null, -($b['date']?->getTimestamp() ?? 0), mb_strtolower($b['title'])]);

        return $rows;
    }

    /**
     * Whether rows() leaves notes out.
     */
    public function capped(User $user, ?int $listId = null, ?string $search = null): bool
    {
        $lists = self::chosen($this->lists($user), $listId);

        return $lists !== [] && self::items($lists, ItemIndex::NOTE, $search)->skip(self::MAX_ITEMS)->take(1)->exists();
    }
}
