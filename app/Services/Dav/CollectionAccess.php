<?php

namespace App\Services\Dav;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Throwable;

/**
 * Stamps calendars.last_accessed_at and addressbooks.last_accessed_at for the
 * Not synced list on Diagnostics. The stamp is bookkeeping, not a change: no
 * sync token, ctag or push, and a failed write never fails the request.
 */
final class CollectionAccess
{
    private const INTERVAL_SECONDS = 60;

    private const COLLECTION_PROPERTIES = ['{http://calendarserver.org/ns/}getctag', '{DAV:}sync-token'];

    /**
     * Collections a home PROPFIND returned a ctag or sync token for.
     *
     * @var array<string, true>
     */
    private array $listed = [];

    public function attach(Server $server): void
    {
        // After every plugin has filled in the properties.
        $server->on('propFind', function (PropFind $propFind): void {
            $path = self::collectionPath($propFind->getPath());

            if ($path === null || $path !== trim($propFind->getPath(), '/')) {
                return;
            }

            foreach (self::COLLECTION_PROPERTIES as $property) {
                if ($propFind->get($property) !== null) {
                    $this->listed[$path] = true;

                    return;
                }
            }
        }, 300);
    }

    /**
     * Called once the request is answered and its transaction committed.
     */
    public function record(Server $server): void
    {
        $status = $server->httpResponse->getStatus();

        if (($status < 200 || $status > 299) && $status !== 304) {
            return;
        }

        $paths = $this->listed;
        $own = self::collectionPath($server->getRequestUri());

        if ($own !== null) {
            $paths[$own] = true;
        }

        $calendars = [];
        $addressBooks = [];

        try {
            foreach (array_keys($paths) as $path) {
                [$root, $user, $uri] = explode('/', $path, 3);
                $principal = 'principals/'.$user;

                if ($root === 'calendars') {
                    $id = DB::table('calendarinstances')->where('principaluri', $principal)->where('uri', $uri)->value('calendarid');

                    if ($id !== null) {
                        $calendars[] = (int) $id;
                    }

                    continue;
                }

                $id = DB::table('addressbooks')->where('principaluri', $principal)->where('uri', $uri)->value('id')
                    ?? DB::table('addressbookinstances')->where('principaluri', $principal)->where('uri', $uri)->value('addressbookid');

                if ($id !== null) {
                    $addressBooks[] = (int) $id;
                }
            }
        } catch (Throwable $exception) {
            self::notRecorded($exception);

            return;
        }

        self::stamp('calendars', $calendars);
        self::stamp('addressbooks', $addressBooks);
    }

    /**
     * A read of the calendar's link (/ical/…).
     */
    public static function calendar(int $calendarId): void
    {
        self::stamp('calendars', [$calendarId]);
    }

    /**
     * @param  list<int>  $ids
     */
    private static function stamp(string $table, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $now = now();

        try {
            DB::table($table)
                ->whereIn('id', array_values(array_unique($ids)))
                ->where(fn ($query) => $query->whereNull('last_accessed_at')->orWhere('last_accessed_at', '<', $now->copy()->subSeconds(self::INTERVAL_SECONDS)))
                ->update(['last_accessed_at' => $now]);
        } catch (Throwable $exception) {
            self::notRecorded($exception);
        }
    }

    /**
     * calendars/{user}/{collection} or addressbooks/{user}/{collection} for a
     * path inside one collection, otherwise null.
     */
    private static function collectionPath(string $path): ?string
    {
        $segments = explode('/', trim($path, '/'), 4);

        if (count($segments) < 3 || ! in_array($segments[0], ['calendars', 'addressbooks'], true) || $segments[1] === '' || $segments[2] === '') {
            return null;
        }

        return $segments[0].'/'.$segments[1].'/'.$segments[2];
    }

    private static function notRecorded(Throwable $exception): void
    {
        // The exception text holds the SQL bindings: a username and a collection name.
        Log::warning('Collection access not recorded', ['error' => $exception::class, 'busy' => BusyDatabase::caused($exception)]);
    }
}
