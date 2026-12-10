<?php

namespace App\Models\Concerns;

use App\Models\Calendar;
use App\Models\CalendarInstance;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The settings row of a calendar the server fills (birthdays, holidays):
 * its calendar and the owner's instance of it.
 *
 * @property int $calendar_id
 */
trait BelongsToGeneratedCalendar
{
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
