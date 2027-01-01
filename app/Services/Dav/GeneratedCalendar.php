<?php

namespace App\Services\Dav;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Writes the events of a calendar the server makes (holidays, birthdays,
 * external calendars) through the calendar backend, so every change moves
 * the sync token and reaches WebDAV-Push. Only what differs from the stored
 * events is written; $same can call two different texts the same event.
 * The caller holds the calendar's write lock in a transaction.
 */
final class GeneratedCalendar
{
    /**
     * @param  array<string, string>  $wanted  the calendar data by object URI
     * @param  (Closure(string, string): bool)|null  $same  stored and wanted data of one URI
     * @return array{int, int, int} added, changed and removed
     */
    public static function sync(int $calendarId, int $instanceId, array $wanted, ?Closure $same = null): array
    {
        $id = [$calendarId, $instanceId];
        $stored = [];

        foreach (DB::table('calendarobjects')->where('calendarid', $calendarId)->get(['uri', 'calendardata']) as $object) {
            $stored[(string) $object->uri] = BinaryValue::toString($object->calendardata);
        }

        $backend = new CalendarBackend(DB::connection()->getPdo());
        $added = $changed = $removed = 0;

        foreach ($wanted as $uri => $data) {
            if (! array_key_exists($uri, $stored)) {
                $backend->createCalendarObject($id, $uri, $data);
                $added++;
            } elseif ($stored[$uri] !== $data && ($same === null || ! $same($stored[$uri], $data))) {
                $backend->updateCalendarObject($id, $uri, $data);
                $changed++;
            }
        }

        foreach (array_keys(array_diff_key($stored, $wanted)) as $uri) {
            $backend->deleteCalendarObject($id, $uri);
            $removed++;
        }

        return [$added, $changed, $removed];
    }
}
