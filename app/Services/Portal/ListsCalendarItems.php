<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lists of the Notes and Tasks apps: the calendars the user sees that
 * take one component, and the query for the items of the chosen ones.
 */
trait ListsCalendarItems
{
    /**
     * The most items one view reads (L-17); the rest is not listed.
     */
    public const MAX_ITEMS = 5000;

    /**
     * The user's own calendars first, then by name.
     *
     * @return list<CollectionRef>
     */
    private function calendarsTaking(User $user, string $component): array
    {
        $lists = array_values(array_filter($this->collections->calendars($user), static fn (CollectionRef $ref): bool => $ref->takes($component)));
        usort($lists, static fn (CollectionRef $a, CollectionRef $b): int => [! $a->isOwner(), mb_strtolower($a->name)] <=> [! $b->isOwner(), mb_strtolower($b->name)]);

        return $lists;
    }

    /**
     * @param  list<CollectionRef>  $lists
     * @return array<int, CollectionRef> by calendar id
     */
    private static function chosen(array $lists, ?int $listId): array
    {
        $chosen = [];

        foreach ($lists as $ref) {
            if ($listId === null || $ref->id === $listId) {
                $chosen[$ref->id] = $ref;
            }
        }

        return $chosen;
    }

    /**
     * @param  array<int, CollectionRef>  $lists
     * @return Builder<ItemIndex>
     */
    private static function items(array $lists, string $kind, ?string $search): Builder
    {
        $query = ItemIndex::query()->inCollections(array_values($lists))->ofKind($kind);

        if ($search !== null && trim($search) !== '') {
            $query->search($search);
        }

        return $query;
    }
}
