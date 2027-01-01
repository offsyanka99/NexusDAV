<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Calendar extends Model
{
    public $timestamps = false;

    protected $table = 'calendars';

    /**
     * The holiday settings, when the server makes this calendar's events.
     *
     * @return HasOne<HolidayCalendar, $this>
     */
    public function holiday(): HasOne
    {
        return $this->hasOne(HolidayCalendar::class, 'calendar_id');
    }

    /**
     * The birthday settings, when the server makes this calendar's events
     * from contacts.
     *
     * @return HasOne<BirthdayCalendar, $this>
     */
    public function birthday(): HasOne
    {
        return $this->hasOne(BirthdayCalendar::class, 'calendar_id');
    }

    /**
     * The feed, when this calendar is a copy of an external calendar.
     *
     * @return HasOne<ExternalCalendar, $this>
     */
    public function external(): HasOne
    {
        return $this->hasOne(ExternalCalendar::class, 'calendar_id');
    }
}
