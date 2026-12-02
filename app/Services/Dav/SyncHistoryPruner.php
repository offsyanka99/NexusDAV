<?php

namespace App\Services\Dav;

use Illuminate\Support\Facades\DB;

/**
 * Drops calendar and address book change rows older than the retention
 * setting. Run daily by the prune-sync-history scheduled task (PR 74), no
 * longer inside a DAV write. Each batch is one transaction in which the
 * collection's synctoken_min moves forward, and only forward, to one past
 * the newest change number it deleted: every token at or above it still
 * finds all the changes since it.
 */
class SyncHistoryPruner
{
    /**
     * Prunes every expired row, batch after batch, and returns how many
     * rows it deleted.
     */
    public function pruneAll(): int
    {
        $deleted = 0;

        foreach (self::TABLES as [$changes, $collections, $foreignKey]) {
            do {
                $count = $this->pruneTable($changes, $collections, $foreignKey);
                $deleted += $count;
            } while ($count > 0);
        }

        return $deleted;
    }

    /**
     * One batch of each table; the rows deleted.
     */
    public function pruneBatch(): int
    {
        $deleted = 0;

        foreach (self::TABLES as [$changes, $collections, $foreignKey]) {
            $deleted += $this->pruneTable($changes, $collections, $foreignKey);
        }

        return $deleted;
    }

    private const TABLES = [['calendarchanges', 'calendars', 'calendarid'], ['addressbookchanges', 'addressbooks', 'addressbookid']];

    protected function pruneTable(string $changes, string $collections, string $foreignKey): int
    {
        $days = max(1, (int) config('nexusdav.sync_history.retention_days', 90));
        $batch = max(1, (int) config('nexusdav.sync_history.prune_batch', 1000));
        $cutoff = now()->subDays($days);

        return DB::transaction(function () use ($changes, $collections, $foreignKey, $batch, $cutoff): int {
            $rows = DB::table($changes)
                ->where('created_at', '<', $cutoff)
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($batch)
                ->get(['id', $foreignKey, 'synctoken']);

            if ($rows->isEmpty()) {
                return 0;
            }

            DB::table($changes)->whereIn('id', $rows->pluck('id')->all())->delete();

            foreach ($rows->groupBy($foreignKey) as $collectionId => $deleted) {
                $this->advanceFloor($collections, (int) $collectionId, (int) $deleted->max('synctoken') + 1);
            }

            return $rows->count();
        });
    }

    /**
     * A client token T reads the changes numbered T and up, so the newest
     * deleted number decides. Taking the oldest number still stored instead
     * would accept a token whose change was deleted out of order (created_at
     * is the transaction start on PostgreSQL), and that client would miss it.
     */
    private function advanceFloor(string $collections, int $collectionId, int $floor): void
    {
        DB::table($collections)
            ->where('id', $collectionId)
            ->where('synctoken_min', '<', $floor)
            ->update(['synctoken_min' => $floor]);
    }
}
