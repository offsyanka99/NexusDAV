<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only row of the Not synced list on Diagnostics: an owned calendar or
 * an address book, with the last time a client opened it. Not a table.
 *
 * @property string $id
 * @property string $kind
 * @property string $principaluri
 * @property string|null $displayname
 * @property Carbon|null $last_accessed_at
 */
class UnsyncedCollection extends Model
{
    public const KIND_CALENDAR = 'calendar';

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'unsynced_collections';

    protected $keyType = 'string';

    /**
     * @return Builder<self>
     */
    public static function rows(): Builder
    {
        $calendars = DB::table('calendars')
            ->join('calendarinstances', 'calendarinstances.calendarid', '=', 'calendars.id')
            ->where('calendarinstances.access', 1)
            ->selectRaw("'calendar-' || calendars.id as id, 'calendar' as kind, calendarinstances.principaluri, calendarinstances.displayname, calendars.last_accessed_at");

        $addressBooks = DB::table('addressbooks')
            ->selectRaw("'addressbook-' || addressbooks.id as id, 'addressbook' as kind, addressbooks.principaluri, addressbooks.displayname, addressbooks.last_accessed_at");

        return self::query()->fromSub($calendars->unionAll($addressBooks), (new self)->getTable());
    }

    protected function casts(): array
    {
        return [
            'last_accessed_at' => 'datetime',
        ];
    }
}
