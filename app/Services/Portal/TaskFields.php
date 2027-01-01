<?php

namespace App\Services\Portal;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;

/**
 * The fields of the portal's task form (PR 56) on a VTODO: title, due date
 * with or without a time, and description; completion; and the parent of a
 * subtask (RELATED-TO;RELTYPE=PARENT, as jtx Board writes it). Writing goes
 * through ItemEditor and keeps every other property.
 *
 * Form times are UTC (Filament's DateTimePicker shows them in the user's
 * zone); a due date without a time is "Y-m-d". A due time already written
 * with a TZID keeps it, a floating one stays floating.
 */
final class TaskFields
{
    /**
     * The task of the object: the master VTODO (not an override).
     */
    public static function task(VCalendar $calendar): ?Component
    {
        $fallback = null;

        foreach ($calendar->select('VTODO') as $todo) {
            if (! isset($todo->{'RECURRENCE-ID'})) {
                return $todo;
            }

            $fallback ??= $todo;
        }

        return $fallback;
    }

    public static function isRecurring(VCalendar $calendar): bool
    {
        foreach ($calendar->select('VTODO') as $todo) {
            if (isset($todo->RRULE) || isset($todo->RDATE) || isset($todo->{'RECURRENCE-ID'})) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form's values. The zone places a floating due time.
     *
     * @return array{title: string, has_time: bool, due: ?string, due_date: ?string, description: string}
     */
    public static function read(Component $task, string $timezone): array
    {
        $due = $task->DUE ?? null;
        $values = [
            'title' => isset($task->SUMMARY) ? (string) $task->SUMMARY : '',
            'has_time' => false,
            'due' => null,
            'due_date' => null,
            'description' => isset($task->DESCRIPTION) ? (string) $task->DESCRIPTION : '',
        ];

        if (! $due instanceof DateTimeProperty) {
            return $values;
        }

        $moment = CarbonImmutable::instance($due->getDateTime(new DateTimeZone($timezone)));

        if (! $due->hasTime()) {
            return [...$values, 'due_date' => $moment->format('Y-m-d')];
        }

        return [...$values, 'has_time' => true, 'due' => $moment->utc()->format('Y-m-d H:i:s'), 'due_date' => $moment->setTimezone($timezone)->format('Y-m-d')];
    }

    /**
     * A new object holding one task from the form, a subtask of the parent
     * UID when one is given. The store gives it its UID.
     *
     * @param  array<string, mixed>  $data
     */
    public static function create(array $data, string $timezone, ?string $parentUid = null): VCalendar
    {
        $calendar = new VCalendar(['PRODID' => '-//NexusDAV//User portal//EN']);
        $calendar->add($calendar->createComponent('VTODO', ['UID' => 'pending']));
        $editor = ItemEditor::forCalendar($calendar);
        self::apply($editor, $data, $timezone);
        $editor->set('STATUS', 'NEEDS-ACTION');

        if ($parentUid !== null) {
            $editor->set('RELATED-TO', $parentUid, ['RELTYPE' => 'PARENT']);
        }

        $editor->touch();
        $editor->set('SEQUENCE', 0);
        $editor->set('CREATED', $editor->value('DTSTAMP'));

        return $calendar;
    }

    /**
     * Writes the form onto the task. $withDue is false when the due date
     * did not change, so DUE and DURATION stay as the client stored them.
     *
     * @param  array<string, mixed>  $data
     */
    public static function apply(ItemEditor $editor, array $data, string $timezone, bool $withDue = true): void
    {
        $editor->set('SUMMARY', trim((string) ($data['title'] ?? '')));
        $editor->set('DESCRIPTION', trim((string) ($data['description'] ?? '')));

        if (! $withDue) {
            return;
        }

        $hasTime = (bool) ($data['has_time'] ?? false);
        $value = $hasTime ? ($data['due'] ?? null) : ($data['due_date'] ?? null);

        if (! is_string($value) || trim($value) === '') {
            $editor->remove('DUE');

            return;
        }

        // DUE and DURATION may not both be set (RFC 5545, 3.6.2).
        $editor->remove('DURATION');

        if (! $hasTime) {
            $editor->set('DUE', CarbonImmutable::parse($value, $timezone)->format('Ymd'), ['VALUE' => 'DATE']);

            return;
        }

        $stored = $editor->component()->DUE ?? null;
        $style = EventFields::timeStyle($stored);

        // A due time that had none before is kept in the user's zone (or the
        // zone asked for), as task apps write it; a stored one keeps its form.
        if (! $stored instanceof DateTimeProperty || ! $stored->hasTime() || is_string($data['timezone'] ?? null)) {
            $old = $style['tzid'];
            $style = EventFields::chosenStyle($editor, $style, is_string($data['timezone'] ?? null) ? $data['timezone'] : $timezone);
        }

        $editor->set('DUE', ...EventFields::timeValue(CarbonImmutable::parse($value, 'UTC')->setTimezone($timezone), $style));

        if (isset($old) && $old !== $style['tzid']) {
            EventFields::dropZone($editor, $old);
        }
    }

    /**
     * Done or open again: STATUS, COMPLETED and PERCENT-COMPLETE, as task
     * apps write them.
     */
    public static function complete(ItemEditor $editor, bool $done): void
    {
        if ($done) {
            $editor->set('STATUS', 'COMPLETED');
            $editor->set('COMPLETED', CarbonImmutable::now('UTC'));
            $editor->set('PERCENT-COMPLETE', 100);

            return;
        }

        $editor->set('STATUS', 'NEEDS-ACTION');
        $editor->remove('COMPLETED');
        $editor->remove('PERCENT-COMPLETE');
    }

    /**
     * Whether the task is completed. STATUS or COMPLETED, as the Tasks
     * page treats either.
     */
    public static function done(Component $task): bool
    {
        return strtoupper(trim((string) ($task->STATUS ?? ''))) === 'COMPLETED' || isset($task->COMPLETED);
    }

    /**
     * X-APPLE-SORT-ORDER when it is a whole number that fits in 64 bits.
     * Anything else is ignored; the property is left as stored.
     */
    public static function sortOrder(Component $task): ?int
    {
        $raw = trim((string) ($task->{'X-APPLE-SORT-ORDER'} ?? ''));

        if (preg_match('/^-?\d+$/', $raw) !== 1) {
            return null;
        }

        $negative = str_starts_with($raw, '-');
        $digits = ltrim($negative ? substr($raw, 1) : $raw, '0');

        if ($digits === '') {
            return 0;
        }

        $limit = $negative ? '9223372036854775808' : '9223372036854775807';

        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            return null;
        }

        return (int) ($negative ? '-'.$digits : $digits);
    }

    /**
     * Writes the sort number on the component the editor is editing. Does
     * not touch the item: the caller touches once, when the value changed.
     */
    public static function writeSort(ItemEditor $editor, int $order): void
    {
        $editor->set('X-APPLE-SORT-ORDER', (string) $order);
    }
}
