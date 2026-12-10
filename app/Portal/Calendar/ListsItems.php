<?php

namespace App\Portal\Calendar;

use App\Models\User;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\StoredItem;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The list parts of the Tasks and Notes pages: one page of rows, the
 * calendars to choose from, and the item of a row read again for the
 * signed-in user.
 */
trait ListsItems
{
    /**
     * @return list<CollectionRef>
     */
    abstract private function lists(): array;

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function page(array $rows, int $page, int $perPage): LengthAwarePaginator
    {
        $keyed = [];

        foreach (array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage) as $row) {
            $keyed[(string) $row['id']] = $row;
        }

        return new LengthAwarePaginator($keyed, count($rows), $perPage, max(1, $page));
    }

    /**
     * @param  list<CollectionRef>  $lists
     * @return array<int, string>
     */
    private function listOptions(array $lists): array
    {
        $options = [];

        foreach ($lists as $ref) {
            $options[$ref->id] = $ref->name;
        }

        return $options;
    }

    /**
     * @return list<CollectionRef>
     */
    private function writableLists(): array
    {
        return array_values(array_filter($this->lists(), static fn (CollectionRef $ref): bool => $ref->isWritable()));
    }

    /**
     * The item of a table row, read again for the signed-in user.
     *
     * @param  array<string, mixed>  $record
     */
    private function item(array $record): StoredItem
    {
        return app(CalendarItemReader::class)->get($this->user(), (int) $record['calendar']->id, (string) $record['uri']);
    }
}
