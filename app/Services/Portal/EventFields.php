<?php

namespace App\Services\Portal;

use App\Services\Dav\CollectionService;
use App\Services\Portal\Exceptions\InvalidItem;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Throwable;

/**
 * The fields of the portal's event form (PR 53) on a VEVENT: title, start
 * and end or all-day, location, description and color (PR 90). Reading
 * takes the master event (or an override of one occurrence for the details
 * panel); writing changes only these properties through ItemEditor and
 * keeps everything else (alarms, attendees, categories, custom properties).
 * COLOR is written only when the form's choice differs from the one it
 * showed, so a value a client stored stays as stored.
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
     * A series, or an object that holds overrides of one.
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
     * floating times and all-day dates. `timezone` is the zone the event's
     * times are kept in: an IANA name, "UTC", or null for floating times and
     * all-day events.
     *
     * @return array{title: string, all_day: bool, start: ?string, end: ?string, start_date: ?string, end_date: ?string, location: string, description: string, color: string, color_initial: string, use_calendar_color: bool, use_calendar_color_initial: bool, color_custom: bool, timezone: ?string}
     */
    public static function read(Component $event, string $timezone): array
    {
        $zone = new DateTimeZone($timezone);
        [$start, $end, $allDay] = self::range($event, $zone);
        $raw = self::rawColor($event);
        $shown = self::shownHex($raw);
        $useCalendar = $raw === null;

        return [
            'title' => isset($event->SUMMARY) ? (string) $event->SUMMARY : '',
            'all_day' => $allDay,
            'start' => $allDay || $start === null ? null : $start->utc()->format('Y-m-d H:i:s'),
            'end' => $allDay || $end === null ? null : $end->utc()->format('Y-m-d H:i:s'),
            'start_date' => $allDay && $start !== null ? $start->format('Y-m-d') : null,
            'end_date' => $allDay && $end !== null ? $end->subDay()->max($start)->format('Y-m-d') : null,
            'location' => isset($event->LOCATION) ? (string) $event->LOCATION : '',
            'description' => isset($event->DESCRIPTION) ? (string) $event->DESCRIPTION : '',
            'color' => $shown ?? '',
            'color_initial' => $shown ?? '',
            'use_calendar_color' => $useCalendar,
            'use_calendar_color_initial' => $useCalendar,
            // A COLOR that is not #RRGGBB or #RRGGBBAA. The form shows the
            // calendar color in the picker; saving that same choice leaves
            // the stored value.
            'color_custom' => $raw !== null && $shown === null,
            'timezone' => self::zoneName($event->DTSTART ?? null),
        ];
    }

    /**
     * The zone a stored time is kept in: its TZID when that is an IANA zone
     * PHP knows, "UTC" for a UTC time, null for a floating time, a date or
     * no time at all.
     */
    public static function zoneName(mixed $property): ?string
    {
        $style = self::timeStyle($property);

        if ($style['floating'] || ! $property instanceof DateTimeProperty || ! $property->hasTime()) {
            return null;
        }

        if ($style['tzid'] === null) {
            return 'UTC';
        }

        $name = $style['zone']?->getName();

        foreach ([$style['tzid'], $name] as $candidate) {
            if (is_string($candidate) && in_array($candidate, timezone_identifiers_list(), true)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The event's COLOR value, or null when the event uses the calendar color.
     */
    public static function rawColor(Component $event): ?string
    {
        if (! isset($event->COLOR)) {
            return null;
        }

        $value = trim((string) $event->COLOR);

        return $value === '' ? null : $value;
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
        $calendar->add($calendar->createComponent('VEVENT', ['UID' => 'pending']));
        $editor = ItemEditor::forCalendar($calendar);
        self::apply($editor, $data, $timezone);
        $editor->touch();
        // A new event starts at SEQUENCE 0; touch() counts the edits after it.
        $editor->set('SEQUENCE', 0);
        $editor->set('CREATED', $editor->value('DTSTAMP'));

        return $calendar;
    }

    /**
     * The form's end after its start moved from $old to $new: the end moves
     * as far, so the event keeps its length. Without a valid earlier length,
     * the end is $fallbackSeconds after the new start. Values are the
     * pickers' UTC state, in the field's $format.
     */
    public static function followStart(mixed $old, mixed $new, mixed $end, int $fallbackSeconds, string $format): mixed
    {
        if (! is_string($new) || $new === '') {
            return $end;
        }

        try {
            $start = CarbonImmutable::parse($new, 'UTC');
            $length = is_string($old) && $old !== '' && is_string($end) && $end !== ''
                ? CarbonImmutable::parse($end, 'UTC')->getTimestamp() - CarbonImmutable::parse($old, 'UTC')->getTimestamp()
                : -1;
        } catch (Throwable) {
            return $end;
        }

        return $start->addSeconds($length < 0 ? $fallbackSeconds : $length)->format($format);
    }

    /**
     * Writes the form's fields on the event. A time zone the event already
     * uses (TZID) is kept, so its VTIMEZONE still applies; a floating time
     * stays floating; anything else is written in UTC. A `timezone` in the
     * form (an IANA name) that differs from the stored one writes the times
     * in that zone, with its VTIMEZONE; "UTC" writes them in UTC.
     *
     * @param  array<string, mixed>  $data
     */
    public static function apply(ItemEditor $editor, array $data, string $timezone): void
    {
        $event = $editor->component();
        $zone = new DateTimeZone($timezone);
        self::applyColor($editor, $data);

        $editor->set('SUMMARY', trim((string) ($data['title'] ?? '')));
        $editor->set('LOCATION', trim((string) ($data['location'] ?? '')));
        $editor->set('DESCRIPTION', trim((string) ($data['description'] ?? '')));

        if ((bool) ($data['all_day'] ?? false)) {
            $old = self::timeStyle($event->DTSTART ?? null)['tzid'];
            $start = CarbonImmutable::parse((string) $data['start_date'], $zone)->startOfDay();
            $last = CarbonImmutable::parse((string) ($data['end_date'] ?? $data['start_date']), $zone)->startOfDay()->max($start);
            $editor->remove('DURATION');
            $editor->set('DTSTART', $start->format('Ymd'), ['VALUE' => 'DATE']);
            $editor->set('DTEND', $last->addDay()->format('Ymd'), ['VALUE' => 'DATE']);
            self::dropZone($editor, $old);

            return;
        }

        $stored = self::timeStyle($event->DTSTART ?? null);
        $style = self::chosenStyle($editor, $stored, $data['timezone'] ?? null);
        $start = CarbonImmutable::parse((string) $data['start'], 'UTC')->setTimezone($zone);
        $end = CarbonImmutable::parse((string) ($data['end'] ?? $data['start']), 'UTC')->setTimezone($zone)->max($start);
        $editor->remove('DURATION');
        $editor->set('DTSTART', ...self::timeValue($start, $style));
        $editor->set('DTEND', ...self::timeValue($end, $style));

        if ($stored['tzid'] !== $style['tzid']) {
            self::dropZone($editor, $stored['tzid']);
        }
    }

    /**
     * Removes the VTIMEZONE of a zone the object no longer uses after an edit
     * moved its times to another zone.
     */
    public static function dropZone(ItemEditor $editor, ?string $tzid): void
    {
        $document = $editor->document();

        if ($tzid !== null && $document instanceof VCalendar) {
            TimezoneDefinition::dropUnused($document, $tzid);
        }
    }

    /**
     * The stored style, or the zone the form chose when it is another one.
     * A chosen zone gets its VTIMEZONE in the object.
     *
     * @param  array{tzid: ?string, zone: ?DateTimeZone, floating: bool}  $style
     * @return array{tzid: ?string, zone: ?DateTimeZone, floating: bool}
     */
    public static function chosenStyle(ItemEditor $editor, array $style, mixed $chosen): array
    {
        if (! is_string($chosen) || ! in_array($chosen, timezone_identifiers_list(), true)) {
            return $style;
        }

        if (in_array($chosen, ['UTC', 'Etc/UTC', 'Universal', 'Etc/Universal', 'Zulu', 'Etc/Zulu'], true)) {
            return ['tzid' => null, 'zone' => null, 'floating' => false];
        }

        if ($style['tzid'] === $chosen) {
            return $style;
        }

        $document = $editor->document();

        if ($document instanceof VCalendar) {
            TimezoneDefinition::ensure($document, $chosen);
        }

        return ['tzid' => $chosen, 'zone' => new DateTimeZone($chosen), 'floating' => false];
    }

    /**
     * Writes COLOR when the form's choice differs from the one it showed.
     * Use the calendar color removes it. A #RRGGBB writes it. The same
     * choice leaves the property, including a value the picker cannot show.
     *
     * @param  array<string, mixed>  $data
     */
    private static function applyColor(ItemEditor $editor, array $data): void
    {
        if (! array_key_exists('use_calendar_color', $data) && ! array_key_exists('color', $data)) {
            return;
        }

        $use = self::flag($data['use_calendar_color'] ?? false);
        $hasInitial = array_key_exists('use_calendar_color_initial', $data);
        $initialUse = $hasInitial && self::flag($data['use_calendar_color_initial']);
        $color = self::normalizeHex($data['color'] ?? null);
        $initialColor = array_key_exists('color_initial', $data) ? self::normalizeHex($data['color_initial']) : null;

        if ($hasInitial && $use === $initialUse && ($use || $color === $initialColor)) {
            return;
        }

        if ($use) {
            if (self::rawColor($editor->component()) !== null) {
                $editor->remove('COLOR');
            }

            return;
        }

        if ($color === null) {
            throw new InvalidItem('Color must be #RRGGBB.');
        }

        $stored = self::rawColor($editor->component());

        if ($stored !== null && self::sameShown($stored, $color)) {
            return;
        }

        $editor->set('COLOR', $color);
    }

    /**
     * #RRGGBB from a stored COLOR, ignoring an alpha suffix. Anything else
     * (a CSS name, an empty value) is null.
     */
    private static function shownHex(?string $raw): ?string
    {
        if ($raw !== null && preg_match('/^#([0-9A-Fa-f]{6})([0-9A-Fa-f]{2})?$/', trim($raw), $matches) === 1) {
            return '#'.strtoupper($matches[1]);
        }

        return null;
    }

    private static function normalizeHex(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtoupper(trim($value));

        return preg_match(CollectionService::COLOR_PATTERN, $value) === 1 ? $value : null;
    }

    /**
     * The stored value is the color the form is saving: the same #RRGGBB
     * in any case, or an eight-digit color whose first six digits match.
     */
    private static function sameShown(string $stored, string $chosen): bool
    {
        $trimmed = trim($stored);

        if (strcasecmp($trimmed, $chosen) === 0) {
            return true;
        }

        return preg_match('/^#[0-9A-Fa-f]{6}[0-9A-Fa-f]{2}$/', $trimmed) === 1
            && strcasecmp(substr($trimmed, 0, 7), $chosen) === 0;
    }

    private static function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) === true;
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
