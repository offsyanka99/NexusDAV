<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
    protected $fillable = ['calendar_id', 'addressbook_ids', 'last_refreshed_at'];

    protected function casts(): array
    {
        return [
            'calendar_id' => 'integer',
            'addressbook_ids' => 'array',
            'last_refreshed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class, 'calendar_id');
    }

    public function ownerInstance(): ?CalendarInstance
    {
        return CalendarInstance::query()
            ->where('calendarid', $this->calendar_id)
            ->where('access', CalendarInstance::OWNER)
            ->first();
    }
}
