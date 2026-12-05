<?php

namespace App\Services;

use App\Models\CalendarInstance;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The bytes calendars and contacts take (PR 89), summed from the size column
 * sabre stores, so no blob is read. A calendar counts for its owner only,
 * so a share is not counted twice. Cached for a minute, like ServerCounts.
 */
final class DavUsage
{
    public const CACHE_KEY = 'nexusdav.dav-usage';

    /**
     * @return array{calendars: int, contacts: int}
     */
    public function total(): array
    {
        /** @var array{calendars: int, contacts: int} */
        return Cache::remember(self::CACHE_KEY, ServerCounts::CACHE_SECONDS, fn (): array => [
            'calendars' => $this->calendarBytes(null),
            'contacts' => $this->contactBytes(null),
        ]);
    }

    /**
     * @return array{calendars: int, contacts: int}
     */
    public function forUser(User $user): array
    {
        /** @var array{calendars: int, contacts: int} */
        return Cache::remember(self::CACHE_KEY.'.user.'.$user->getKey(), ServerCounts::CACHE_SECONDS, fn (): array => [
            'calendars' => $this->calendarBytes($user->principal_uri),
            'contacts' => $this->contactBytes($user->principal_uri),
        ]);
    }

    private function calendarBytes(?string $principal): int
    {
        $owned = DB::table('calendarinstances')
            ->where('access', CalendarInstance::OWNER)
            ->when($principal !== null, fn ($query) => $query->where('principaluri', $principal))
            ->select('calendarid');

        return (int) DB::table('calendarobjects')->whereIn('calendarid', $owned)->sum('size');
    }

    private function contactBytes(?string $principal): int
    {
        $books = DB::table('addressbooks')
            ->when($principal !== null, fn ($query) => $query->where('principaluri', $principal))
            ->select('id');

        return (int) DB::table('cards')->whereIn('addressbookid', $books)->sum('size');
    }
}
