<?php

namespace App\Services\Dav;

use Illuminate\Database\Query\Builder;

/**
 * Rows stored for a path and everything below it. LIKE narrows the rows and
 * the paths are then compared exactly: SQLite's LIKE ignores ASCII case, so
 * calendars/ada/foo would also match calendars/ada/Foo/x.ics, a different
 * collection.
 */
final class PathTree
{
    public const CHUNK = 500;

    /**
     * @return list<int>
     */
    public static function ids(Builder $query, string $column, string $path): array
    {
        $child = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path).'/%';

        $rows = $query
            ->where(function (Builder $query) use ($column, $path, $child): void {
                $query->where($column, $path)->orWhereRaw($column.' LIKE ? ESCAPE ?', [$child, '\\']);
            })
            ->get(['id', $column]);

        $ids = [];

        foreach ($rows as $row) {
            $candidate = (string) $row->{$column};

            if ($candidate === $path || str_starts_with($candidate, $path.'/')) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }
}
