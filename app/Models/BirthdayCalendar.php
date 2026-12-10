<?php

namespace App\Models;

use App\Models\Concerns\BelongsToGeneratedCalendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The birthday settings of one calendar. Its events are made by
 * BirthdayCalendarService and are read-only for clients.
 *
 * @property int $calendar_id
 * @property list<int> $addressbook_ids
 * @property Carbon|null $last_refreshed_at
 * @property Carbon|null $created_at
 */
class BirthdayCalendar extends Model
{
    use BelongsToGeneratedCalendar;

    protected $fillable = ['calendar_id', 'addressbook_ids', 'last_refreshed_at'];

    protected function casts(): array
    {
        return [
            'calendar_id' => 'integer',
            'addressbook_ids' => 'array',
            'last_refreshed_at' => 'datetime',
        ];
    }
}
