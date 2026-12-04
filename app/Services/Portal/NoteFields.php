<?php

namespace App\Services\Portal;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;

/**
 * The fields of the portal's note form (PR 57) on a VJOURNAL: title, text
 * and an optional date. Writing goes through ItemEditor and keeps every
 * other property.
 *
 * jtx Board shows a VJOURNAL with a DTSTART as a journal entry and one
 * without as a note, so an empty date writes none. The date is "Y-m-d" in
 * the user's zone; a stored DTSTART with a time keeps its time of day, TZID
 * or floating form when only the date changes.
 */
final class NoteFields
{
    /**
     * The note of the object: the master VJOURNAL (not an override).
     */
    public static function note(VCalendar $calendar): ?Component
    {
        $fallback = null;

        foreach ($calendar->select('VJOURNAL') as $journal) {
            if (! isset($journal->{'RECURRENCE-ID'})) {
                return $journal;
            }

            $fallback ??= $journal;
        }

        return $fallback;
    }

    public static function isRecurring(VCalendar $calendar): bool
    {
        foreach ($calendar->select('VJOURNAL') as $journal) {
            if (isset($journal->RRULE) || isset($journal->RDATE) || isset($journal->{'RECURRENCE-ID'})) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form's values. The zone places a timed date.
     *
     * @return array{title: string, text: string, date: ?string}
     */
    public static function read(Component $note, string $timezone): array
    {
        $date = self::date($note->DTSTART ?? null, $timezone);

        return [
            'title' => isset($note->SUMMARY) ? (string) $note->SUMMARY : '',
            'text' => isset($note->DESCRIPTION) ? (string) $note->DESCRIPTION : '',
            'date' => $date?->format('Y-m-d'),
        ];
    }

    /**
     * A new object holding one note from the form. The store gives it its
     * UID.
     *
     * @param  array<string, mixed>  $data
     */
    public static function create(array $data, string $timezone): VCalendar
    {
        $calendar = new VCalendar(['PRODID' => '-//NexusDAV//User portal//EN']);
        $calendar->add($calendar->createComponent('VJOURNAL', ['UID' => 'pending']));
        $editor = ItemEditor::forCalendar($calendar);
        self::apply($editor, $data, $timezone);
        $editor->set('STATUS', 'FINAL');
        $editor->touch();
        $editor->set('SEQUENCE', 0);
        $editor->set('CREATED', $editor->value('DTSTAMP'));

        return $calendar;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function apply(ItemEditor $editor, array $data, string $timezone): void
    {
        $note = $editor->component();
        $editor->set('SUMMARY', trim((string) ($data['title'] ?? '')));
        $text = rtrim((string) ($data['text'] ?? ''));

        // An unchanged text keeps the stored DESCRIPTION as a client wrote it (PR 106).
        if ($text !== rtrim((string) $editor->value('DESCRIPTION'))) {
            $editor->set('DESCRIPTION', $text);
        }

        $value = $data['date'] ?? null;

        if (! is_string($value) || trim($value) === '') {
            $editor->remove('DTSTART');

            return;
        }

        $day = CarbonImmutable::parse($value, $timezone)->startOfDay();
        $stored = $note->DTSTART ?? null;
        $current = self::date($stored, $timezone);

        if ($current !== null && $current->isSameDay($day)) {
            return;
        }

        if (! $stored instanceof DateTimeProperty || ! $stored->hasTime() || $current === null) {
            $editor->set('DTSTART', $day->format('Ymd'), ['VALUE' => 'DATE']);

            return;
        }

        $moment = $day->setTime((int) $current->format('H'), (int) $current->format('i'), (int) $current->format('s'));
        $editor->set('DTSTART', ...EventFields::timeValue($moment, EventFields::timeStyle($stored)));
    }

    /**
     * The stored date in the user's zone; a floating time and a date are
     * read as that zone's wall clock.
     */
    private static function date(mixed $property, string $timezone): ?CarbonImmutable
    {
        if (! $property instanceof DateTimeProperty) {
            return null;
        }

        return CarbonImmutable::instance($property->getDateTime(new DateTimeZone($timezone)))->setTimezone($timezone);
    }
}
