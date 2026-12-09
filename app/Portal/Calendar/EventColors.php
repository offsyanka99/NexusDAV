<?php

namespace App\Portal\Calendar;

use App\Services\Portal\Occurrence;

/**
 * The colors the Calendar app and the Dashboard paint calendars and events with.
 */
final class EventColors
{
    /**
     * A calendar's color for an inline style: only #RRGGBB (or the color
     * part of #RRGGBBAA) from the stored value, else the portal's default.
     */
    public static function color(?string $color): string
    {
        return is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $color) === 1 ? substr($color, 0, 7) : '#3B82F6';
    }

    /**
     * The color an event is painted with: its own COLOR when that is a hex
     * color, and the calendar's color otherwise.
     */
    public static function paint(Occurrence $occurrence): string
    {
        return self::eventColor($occurrence->color, $occurrence->calendar->color);
    }

    public static function eventColor(?string $color, ?string $calendarColor): string
    {
        $color = is_string($color) ? trim($color) : '';

        if (preg_match('/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $color) === 1) {
            return self::color($color);
        }

        return self::color($calendarColor);
    }
}
