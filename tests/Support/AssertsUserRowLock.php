<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

trait AssertsUserRowLock
{
    /**
     * Runs the action and checks that the user row is read, FOR UPDATE on
     * PostgreSQL, between the last check on the table and the insert.
     */
    private function assertUserRowLockedBeforeCheck(string $table, callable $action): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $action();
        } finally {
            DB::disableQueryLog();
        }

        $queries = array_map(static fn (array $entry): string => strtolower($entry['query']), DB::getQueryLog());
        $insert = $this->lastIndex($queries, count($queries), '/^insert into "'.$table.'"/');
        $this->assertNotNull($insert, 'No insert into '.$table.'.');
        $check = $this->lastIndex($queries, $insert, '/^select .* from "'.$table.'"/');
        $this->assertNotNull($check, 'No check on '.$table.' before the insert.');
        $lock = $this->lastIndex($queries, $check, '/^select \* from "users" where "users"\."id" = \?/');
        $this->assertNotNull($lock, 'The user row is not read before the check on '.$table.'.');

        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertStringEndsWith('for update', $queries[$lock]);
        }
    }

    /**
     * @param  list<string>  $queries
     */
    private function lastIndex(array $queries, int $before, string $pattern): ?int
    {
        for ($i = $before - 1; $i >= 0; $i--) {
            if (preg_match($pattern, $queries[$i]) === 1) {
                return $i;
            }
        }

        return null;
    }
}
