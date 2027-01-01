<?php

namespace App\Services\Portal;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;

/**
 * A VTIMEZONE for an IANA zone, so a series the portal writes with a TZID
 * carries its definition (RFC 5545, 3.6.5). The rules are this year's
 * transitions as yearly rules on the nth (or last) weekday of the month,
 * the form zones with daylight saving use; a zone without transitions this
 * year gets one STANDARD part.
 */
final class TimezoneDefinition
{
    public static function ensure(VCalendar $calendar, string $tzid): void
    {
        foreach ($calendar->select('VTIMEZONE') as $existing) {
            foreach ($existing instanceof Component ? $existing->select('TZID') : [] as $id) {
                if ($id instanceof Property && $id->getValue() === $tzid) {
                    return;
                }
            }
        }

        $zone = new DateTimeZone($tzid);
        $year = CarbonImmutable::now('UTC')->year;
        $transitions = $zone->getTransitions(gmmktime(0, 0, 0, 1, 1, $year), gmmktime(0, 0, 0, 12, 31, $year)) ?: [];
        $timezone = $calendar->createComponent('VTIMEZONE', ['TZID' => $tzid]);
        $calendar->add($timezone);

        if (count($transitions) < 2) {
            $offset = self::offset((int) ($transitions[0]['offset'] ?? 0));
            $timezone->add($calendar->createComponent('STANDARD', [
                'DTSTART' => '19700101T000000',
                'TZOFFSETFROM' => $offset,
                'TZOFFSETTO' => $offset,
                'TZNAME' => (string) ($transitions[0]['abbr'] ?? $tzid),
            ]));

            return;
        }

        $previous = (int) $transitions[0]['offset'];

        foreach (array_slice($transitions, 1) as $transition) {
            // DTSTART is the wall-clock time just before the change.
            $local = CarbonImmutable::createFromTimestampUTC((int) $transition['ts'] + $previous);
            $weekday = strtoupper(substr($local->englishDayOfWeek, 0, 2));
            $last = $local->day + 7 > $local->daysInMonth;
            $nth = $last ? -1 : intdiv($local->day - 1, 7) + 1;
            $first = CarbonImmutable::create(1970, $local->month, 1, 0, 0, 0, 'UTC');
            $first = ($last ? null : $first->nthOfMonth($nth, $local->dayOfWeek)) ?: $first->lastOfMonth($local->dayOfWeek);

            $timezone->add($calendar->createComponent($transition['isdst'] ? 'DAYLIGHT' : 'STANDARD', [
                'DTSTART' => $first->format('Ymd').'T'.$local->format('His'),
                'RRULE' => 'FREQ=YEARLY;BYMONTH='.$local->month.';BYDAY='.$nth.$weekday,
                'TZOFFSETFROM' => self::offset($previous),
                'TZOFFSETTO' => self::offset((int) $transition['offset']),
                'TZNAME' => (string) $transition['abbr'],
            ]));
            $previous = (int) $transition['offset'];
        }
    }

    /**
     * Removes the VTIMEZONE of $tzid when no property of the object names it
     * any more. Other VTIMEZONEs are left as stored.
     */
    public static function dropUnused(VCalendar $calendar, string $tzid): void
    {
        foreach ($calendar->getComponents() as $component) {
            if ($component->name !== 'VTIMEZONE' && self::uses($component, $tzid)) {
                return;
            }
        }

        foreach ($calendar->select('VTIMEZONE') as $timezone) {
            if ($timezone instanceof Component && isset($timezone->TZID) && (string) $timezone->TZID === $tzid) {
                $calendar->remove($timezone);
            }
        }
    }

    private static function uses(Component $component, string $tzid): bool
    {
        foreach ($component->children() as $child) {
            if ($child instanceof Component) {
                if (self::uses($child, $tzid)) {
                    return true;
                }

                continue;
            }

            if ($child instanceof Property && $child->offsetGet('TZID') instanceof Parameter && (string) $child->offsetGet('TZID') === $tzid) {
                return true;
            }
        }

        return false;
    }

    private static function offset(int $seconds): string
    {
        $sign = $seconds < 0 ? '-' : '+';
        $seconds = abs($seconds);

        return $sign.sprintf('%02d%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
}
