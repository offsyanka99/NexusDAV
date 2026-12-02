<?php

namespace App\Services\Portal;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Throwable;

/**
 * The fields of the portal's event form (PR 53) on a VEVENT: title, start
 * and end or all-day, location and description. Reading takes the master
 * event (or an override of one occurrence for the details panel); writing
 * changes only these properties through ItemEditor and keeps everything
 * else (alarms, attendees, categories, custom properties).
 *
 * Form times are UTC ("Y-m-d H:i:s"): Filament's DateTimePicker shows them
 * in the user's time zone (FilamentTimezone) and keeps them in UTC. All-day
 * dates are "Y-m-d", and the end date of an all-day event is its last day
 * (iCalendar's DTEND is the day after). Floating times are read and written
 * as wall-clock times in the user's zone.
 */
final class EventFields
{
    /**
     * The event of the object to show: the override of the occurrence when
     * one is stored, else the master event.
     */
    public static function event(VCalendar $calendar, ?string $recurrenceId = null): ?Component
    {
        $master = null;

        foreach ($calendar->select('VEVENT') as $event) {
            if (! isset($event->{'RECURRENCE-ID'})) {
                $master ??= $event;

                continue;
            }

            if ($recurrenceId !== null && self::sameInstant($event, $recurrenceId)) {
                return $event;
            }
        }

        return $master ?? ($calendar->select('VEVENT')[0] ?? null);
    }

    /**
     * A series, or an object that holds overrides of one: edited in a
     * calendar app only (Decision 14).
     */
    public static function isRecurring(VCalendar $calendar): bool
    {
        foreach ($calendar->select('VEVENT') as $event) {
            if (isset($event->RRULE) || isset($event->RDATE) || isset($event->{'RECURRENCE-ID'})) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form's values for an event. The zone is the user's: it places
     * floating times and all-day dates.
     *
     * @return array{title: string, all_day: bool, start: ?string, end: ?string, start_date: ?string, end_date: ?string, location: string, description: string}
     */
    public static function read(Component $event, string $timezone): array
    {
        $zone = new DateTimeZone($timezone);
        [$start, $end, $allDay] = self::range($event, $zone);

        return [
            'title' => isset($event->SUMMARY) ? (string) $event->SUMMARY : '',
            'all_day' => $allDay,
            'start' => $allDay || $start === null ? null : $start->utc()->format('Y-m-d H:i:s'),
            'end' => $allDay || $end === null ? null : $end->utc()->format('Y-m-d H:i:s'),
            'start_date' => $allDay && $start !== null ? $start->format('Y-m-d') : null,
            'end_date' => $allDay && $end !== null ? $end->subDay()->max($start)->format('Y-m-d') : null,
            'location' => isset($event->LOCATION) ? (string) $event->LOCATION : '',
            'description' => isset($event->DESCRIPTION) ? (string) $event->DESCRIPTION : '',
        ];
    }

    /**
     * The event's start and end in the zone, and whether it is all-day. An
     * end from DURATION is worked out; no end is the start (a timed event)
     * or the next day (an all-day one).
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable, 2: bool}
     */
    public static function range(Component $event, DateTimeZone $zone): array
    {
        $dtstart = $event->DTSTART ?? null;

        if (! $dtstart instanceof DateTimeProperty) {
            return [null, null, false];
        }

        $allDay = ! $dtstart->hasTime();
        $start = CarbonImmutable::instance($dtstart->getDateTime($zone))->setTimezone($zone);

        if (isset($event->DTEND) && $event->DTEND instanceof DateTimeProperty) {
            $end = CarbonImmutable::instance($event->DTEND->getDateTime($zone))->setTimezone($zone);
        } elseif (isset($event->DURATION)) {
            $end = $start->add($event->DURATION->getDateInterval());
        } else {
            $end = $allDay ? $start->addDay() : $start;
        }

        return [$start, $end, $allDay];
    }

    /**
     * A new object holding one event from the form. Timed events are stored
     * in UTC, which every client reads; the store gives it its UID.
     *
     * @param  array<string, mixed>  $data
     */
    public static function create(array $data, string $timezone): VCalendar
    {
        $calendar = new VCalendar(['PRODID' => '-//NexusDAV//User portal//EN']);
        $calendar->add('VEVENT', ['UID' => 'pending']);
        $editor = ItemEditor::forCalendar($calendar);
        self::apply($editor, $data, $timezone);
        $editor->touch();
        // A new event starts at SEQUENCE 0; touch() counts the edits after it.
        $editor->set('SEQUENCE', 0);
        $editor->set('CREATED', $editor->value('DTSTAMP'));

        return $calendar;
    }

    /**
     * Writes the form's fields on the event. A time zone the event already
     * uses (TZID) is kept, so its VTIMEZONE still applies; a floating time
     * stays floating; anything else is written in UTC.
     *
     * @param  array<string, mixed>  $data
     */
    public static function apply(ItemEditor $editor, array $data, string $timezone): void
    {
        $event = $editor->component();
        $zone = new DateTimeZone($timezone);

        $editor->set('SUMMARY', trim((string) ($data['title'] ?? '')));
        $editor->set('LOCATION', trim((string) ($data['location'] ?? '')));
        $editor->set('DESCRIPTION', trim((string) ($data['description'] ?? '')));

        if ((bool) ($data['all_day'] ?? false)) {
            $start = CarbonImmutable::parse((string) $data['start_date'], $zone)->startOfDay();
            $last = CarbonImmutable::parse((string) ($data['end_date'] ?? $data['start_date']), $zone)->startOfDay()->max($start);
            $editor->remove('DURATION');
            $editor->set('DTSTART', $start->format('Ymd'), ['VALUE' => 'DATE']);
            $editor->set('DTEND', $last->addDay()->format('Ymd'), ['VALUE' => 'DATE']);

            return;
        }

        $style = self::timeStyle($event->DTSTART ?? null);
        $start = CarbonImmutable::parse((string) $data['start'], 'UTC')->setTimezone($zone);
        $end = CarbonImmutable::parse((string) ($data['end'] ?? $data['start']), 'UTC')->setTimezone($zone)->max($start);
        $editor->remove('DURATION');
        $editor->set('DTSTART', ...self::timeValue($start, $style));
        $editor->set('DTEND', ...self::timeValue($end, $style));
    }

    /**
     * How a stored time is written: with its TZID, floating, or in UTC. A
     * date or no property at all is written in UTC.
     *
     * @return array{tzid: ?string, zone: ?DateTimeZone, floating: bool}
     */
    public static function timeStyle(mixed $dtstart): array
    {
        if (! $dtstart instanceof DateTimeProperty || ! $dtstart->hasTime()) {
            return ['tzid' => null, 'zone' => null, 'floating' => false];
        }

        $tzid = $dtstart['TZID'];

        if ($tzid instanceof Parameter && is_string($tzid->getValue()) && $tzid->getValue() !== '') {
            try {
                return ['tzid' => $tzid->getValue(), 'zone' => $dtstart->getDateTime()->getTimezone(), 'floating' => false];
            } catch (Throwable) {
                return ['tzid' => null, 'zone' => null, 'floating' => false];
            }
        }

        return ['tzid' => null, 'zone' => null, 'floating' => $dtstart->isFloating()];
    }

    /**
     * @param  array{tzid: ?string, zone: ?DateTimeZone, floating: bool}  $style
     * @return array{0: string, 1: array<string, string>}
     */
    public static function timeValue(CarbonImmutable $moment, array $style): array
    {
        if ($style['tzid'] !== null && $style['zone'] !== null) {
            return [$moment->setTimezone($style['zone'])->format('Ymd\THis'), ['TZID' => $style['tzid']]];
        }

        if ($style['floating']) {
            return [$moment->format('Ymd\THis'), []];
        }

        return [$moment->utc()->format('Ymd\THis\Z'), []];
    }

    /**
     * Whether the override is the occurrence the grid named: the same text,
     * or the same moment written another way (UTC against a TZID).
     */
    private static function sameInstant(Component $event, string $wanted): bool
    {
        $id = $event->select('RECURRENCE-ID')[0] ?? null;

        if (! $id instanceof DateTimeProperty) {
            return false;
        }

        if ((string) $id->getValue() === $wanted) {
            return true;
        }

        try {
            return $id->getDateTime()->getTimestamp() === CarbonImmutable::parse($wanted)->getTimestamp();
        } catch (Throwable) {
            return false;
        }
    }
}
