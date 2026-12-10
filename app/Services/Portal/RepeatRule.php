<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Property\ICalendar\Recur;

/**
 * The repeat editor (PR 78) on the RRULE and EXDATE of a series: daily,
 * weekly on chosen weekdays, monthly on the day or the weekday, yearly;
 * every N; ending never, on a date or after N times; and the excluded
 * dates. A rule the editor cannot show (BYSETPOS, BYHOUR, several rules,
 * RDATE ...) is "custom": it is kept as written unless the user picks
 * another rule.
 */
final class RepeatRule
{
    public const NONE = 'none';

    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const YEARLY = 'yearly';

    public const CUSTOM = 'custom';

    public const ENDS_NEVER = 'never';

    public const ENDS_ON = 'on';

    public const ENDS_AFTER = 'after';

    public const BY_DAY = 'day';

    public const BY_WEEKDAY = 'weekday';

    public const BY_LAST_WEEKDAY = 'last';

    public const WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    private const FREQUENCIES = [self::DAILY => 'DAILY', self::WEEKLY => 'WEEKLY', self::MONTHLY => 'MONTHLY', self::YEARLY => 'YEARLY'];

    /**
     * The form's values for the series' master (none for a single item).
     *
     * @return array{repeat: string, interval: int, weekdays: list<string>, monthly: string, ends: string, until: ?string, count: ?int, exceptions: list<string>}
     */
    public static function read(?Component $master, string $timezone): array
    {
        $values = [
            'repeat' => self::NONE, 'interval' => 1, 'weekdays' => [], 'monthly' => self::BY_DAY,
            'ends' => self::ENDS_NEVER, 'until' => null, 'count' => null, 'exceptions' => [],
        ];
        $start = $master === null ? null : RecurringSeries::time($master, 'DTSTART');

        if ($master === null || $start === null) {
            return $values;
        }

        $zone = new DateTimeZone($timezone);
        $day = self::day($start, $zone);
        $values['weekdays'] = [self::weekday($day)];
        $values['exceptions'] = self::exceptions($master, $zone);
        $rules = $master->select('RRULE');
        $extra = $master->select('RDATE') !== [] || $master->select('EXRULE') !== [];

        if ($rules === []) {
            return $extra ? [...$values, 'repeat' => self::CUSTOM] : $values;
        }

        $parts = self::parts($master);

        if ($parts === null || count($rules) > 1 || $extra) {
            return [...$values, 'repeat' => self::CUSTOM];
        }

        $simple = self::simple($parts, $day);

        if ($simple === null) {
            return [...$values, 'repeat' => self::CUSTOM];
        }

        $values = [...$values, ...$simple, 'interval' => max(1, (int) ($parts['INTERVAL'][0] ?? 1))];

        if (isset($parts['COUNT'])) {
            return [...$values, 'ends' => self::ENDS_AFTER, 'count' => (int) $parts['COUNT'][0]];
        }

        if (isset($parts['UNTIL'])) {
            return [...$values, 'ends' => self::ENDS_ON, 'until' => self::untilDay($parts['UNTIL'][0], $start, $zone)];
        }

        return $values;
    }

    /**
     * Writes the form's rule and excluded dates on the master. Returns
     * whether the rule changed. A task without a start takes its due time
     * as the start the rule counts from; an item without either cannot
     * repeat. A series the portal starts in UTC is written in the user's
     * zone, so it keeps its local time across summer time. With $shown, the
     * repeat values the form showed, untouched fields change nothing.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $shown
     */
    public static function apply(Component $master, array $data, string $timezone, ?array $shown = null): bool
    {
        if ($shown !== null && self::normalized($data) === self::normalized($shown)) {
            return false;
        }

        $repeat = is_string($data['repeat'] ?? null) ? $data['repeat'] : self::NONE;
        $current = self::read($master, $timezone);
        $hadRule = $master->select('RRULE') !== [] || $master->select('RDATE') !== [];

        if ($repeat === self::CUSTOM) {
            self::writeExceptions($master, $data, $timezone);

            return false;
        }

        if ($repeat === self::NONE || ! isset(self::FREQUENCIES[$repeat])) {
            foreach (['RRULE', 'RDATE', 'EXRULE', 'EXDATE'] as $name) {
                $master->remove($name);
            }

            return $hadRule;
        }

        $due = RecurringSeries::time($master, 'DUE');
        $series = self::series($master, $timezone);

        if (RecurringSeries::time($master, 'DTSTART') === null && $due !== null) {
            $master->add('DTSTART', ...$series->time->valueFor($series->time->naive($due), $series->time->style($due)));
        }

        $start = RecurringSeries::time($master, 'DTSTART');

        if ($start === null) {
            throw new InvalidItem('Give the item a date to repeat it.');
        }

        if (! $hadRule) {
            self::useLocalZone($master, $timezone);
            $start = RecurringSeries::time($master, 'DTSTART') ?? $start;
        }

        $zone = new DateTimeZone($timezone);
        $wanted = [
            'repeat' => $repeat,
            'interval' => max(1, min(999, (int) ($data['interval'] ?? 1))),
            'weekdays' => self::weekdays($data['weekdays'] ?? []),
            'monthly' => in_array($data['monthly'] ?? null, [self::BY_WEEKDAY, self::BY_LAST_WEEKDAY], true) ? (string) $data['monthly'] : self::BY_DAY,
            'ends' => in_array($data['ends'] ?? null, [self::ENDS_ON, self::ENDS_AFTER], true) ? (string) $data['ends'] : self::ENDS_NEVER,
        ];
        $wanted['until'] = $wanted['ends'] === self::ENDS_ON && is_string($data['until'] ?? null) ? substr($data['until'], 0, 10) : null;
        $wanted['count'] = $wanted['ends'] === self::ENDS_AFTER ? max(1, min(999, (int) ($data['count'] ?? 1))) : null;

        if ($wanted['ends'] === self::ENDS_ON && $wanted['until'] === null) {
            $wanted['ends'] = self::ENDS_NEVER;
        }

        $same = $current['repeat'] === $repeat;

        foreach (['interval', 'monthly', 'ends', 'until', 'count'] as $field) {
            $same = $same && ($repeat !== self::MONTHLY && $field === 'monthly' || $current[$field] === $wanted[$field]);
        }

        $same = $same && ($repeat !== self::WEEKLY || self::sorted($current['weekdays']) === self::sorted($wanted['weekdays'] ?: [self::weekday(self::day($start, $zone))]));

        if (! $same) {
            $weekStart = self::parts($master)['WKST'][0] ?? null;
            $master->remove('RRULE');
            $master->remove('RDATE');
            $master->remove('EXRULE');
            $master->add('RRULE', self::rule($wanted, $start, $zone, $weekStart));
        }

        self::writeExceptions($master, $data, $timezone);

        return ! $same;
    }

    /**
     * @param  array{repeat: string, interval: int, weekdays: list<string>, monthly: string, ends: string, until: ?string, count: ?int}  $wanted
     * @return array<string, string>
     */
    private static function rule(array $wanted, DateTimeProperty $start, DateTimeZone $zone, ?string $weekStart): array
    {
        $day = self::day($start, $zone);
        $parts = ['FREQ' => self::FREQUENCIES[$wanted['repeat']]];

        if ($wanted['interval'] > 1) {
            $parts['INTERVAL'] = (string) $wanted['interval'];
        }

        if ($wanted['repeat'] === self::WEEKLY) {
            $parts['BYDAY'] = implode(',', self::sorted($wanted['weekdays'] ?: [self::weekday($day)]));
        }

        if ($wanted['repeat'] === self::MONTHLY && $wanted['monthly'] !== self::BY_DAY) {
            $parts['BYDAY'] = ($wanted['monthly'] === self::BY_LAST_WEEKDAY ? '-1' : (string) (intdiv($day->day - 1, 7) + 1)).self::weekday($day);
        }

        if ($wanted['count'] !== null) {
            $parts['COUNT'] = (string) $wanted['count'];
        } elseif ($wanted['until'] !== null) {
            $parts['UNTIL'] = self::until($wanted['until'], $start, $zone);
        }

        if ($weekStart !== null && $weekStart !== '') {
            $parts['WKST'] = $weekStart;
        }

        return $parts;
    }

    /**
     * UNTIL for the last day: the date for an all-day series, else the end
     * of that day, in UTC when the start has a zone (RFC 5545, 3.3.10).
     */
    private static function until(string $date, DateTimeProperty $start, DateTimeZone $zone): string
    {
        if (! $start->hasTime()) {
            return str_replace('-', '', $date);
        }

        if ($start->isFloating()) {
            return str_replace('-', '', $date).'T235959';
        }

        $local = self::zoned($start) ? $start->getDateTime()->getTimezone() : $zone;

        return CarbonImmutable::parse($date.' 23:59:59', $local)->utc()->format('Ymd\THis\Z');
    }

    private static function untilDay(string $until, DateTimeProperty $start, DateTimeZone $zone): string
    {
        if (strlen($until) === 8) {
            return substr($until, 0, 4).'-'.substr($until, 4, 2).'-'.substr($until, 6, 2);
        }

        $local = self::zoned($start) ? $start->getDateTime()->getTimezone() : $zone;
        $floating = ! str_ends_with($until, 'Z');
        $moment = CarbonImmutable::createFromFormat('Ymd\THis', rtrim($until, 'Z'), $floating ? $local : 'UTC');

        return $moment instanceof CarbonImmutable ? $moment->setTimezone($local)->format('Y-m-d') : self::day($start, $zone)->format('Y-m-d');
    }

    /**
     * The editor's fields of a rule it can show, else null.
     *
     * @param  array<string, list<string>>  $parts
     * @return array{repeat: string, weekdays?: list<string>, monthly?: string}|null
     */
    private static function simple(array $parts, CarbonImmutable $day): ?array
    {
        $frequency = array_search($parts['FREQ'][0] ?? '', self::FREQUENCIES, true);
        $by = array_diff(array_keys($parts), ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'WKST']);

        if (! is_string($frequency) || (isset($parts['COUNT'], $parts['UNTIL']))) {
            return null;
        }

        foreach (['INTERVAL', 'COUNT'] as $number) {
            if (isset($parts[$number]) && (count($parts[$number]) !== 1 || ! ctype_digit($parts[$number][0]) || (int) $parts[$number][0] < 1)) {
                return null;
            }
        }

        $weekday = self::weekday($day);

        return match ($frequency) {
            self::DAILY => $by === [] ? ['repeat' => self::DAILY] : null,
            self::WEEKLY => match (true) {
                $by === [] => ['repeat' => self::WEEKLY, 'weekdays' => [$weekday]],
                array_values($by) === ['BYDAY'] && array_diff($parts['BYDAY'], self::WEEKDAYS) === [] => ['repeat' => self::WEEKLY, 'weekdays' => self::sorted($parts['BYDAY'])],
                default => null,
            },
            self::MONTHLY => match (true) {
                $by === [] => ['repeat' => self::MONTHLY, 'monthly' => self::BY_DAY],
                array_values($by) === ['BYMONTHDAY'] && $parts['BYMONTHDAY'] === [(string) $day->day] => ['repeat' => self::MONTHLY, 'monthly' => self::BY_DAY],
                array_values($by) === ['BYDAY'] && $parts['BYDAY'] === [(intdiv($day->day - 1, 7) + 1).$weekday] => ['repeat' => self::MONTHLY, 'monthly' => self::BY_WEEKDAY],
                array_values($by) === ['BYDAY'] && $parts['BYDAY'] === ['-1'.$weekday] && $day->day + 7 > $day->daysInMonth => ['repeat' => self::MONTHLY, 'monthly' => self::BY_LAST_WEEKDAY],
                default => null,
            },
            default => match (true) {
                $by === [] => ['repeat' => self::YEARLY],
                array_values(array_diff($by, ['BYMONTHDAY'])) === ['BYMONTH'] && $parts['BYMONTH'] === [(string) $day->month]
                    && (! isset($parts['BYMONTHDAY']) || $parts['BYMONTHDAY'] === [(string) $day->day]) => ['repeat' => self::YEARLY],
                default => null,
            },
        };
    }

    /**
     * The rule's parts, upper case, each as a list of values.
     *
     * @return array<string, list<string>>|null
     */
    private static function parts(Component $master): ?array
    {
        $rule = null;

        foreach ($master->select('RRULE') as $property) {
            $rule = $property;

            break;
        }

        if (! $rule instanceof Recur) {
            return null;
        }

        $parts = [];

        foreach ($rule->getParts() as $name => $value) {
            $parts[strtoupper((string) $name)] = array_values(array_map(static fn (mixed $item): string => strtoupper(trim((string) $item)), (array) $value));
        }

        return $parts;
    }

    /**
     * Rewrites a new series' UTC times in the user's zone, with its VTIMEZONE.
     */
    private static function useLocalZone(Component $master, string $timezone): void
    {
        $start = RecurringSeries::time($master, 'DTSTART');

        if ($start === null || ! $start->hasTime() || $start->isFloating() || self::zoned($start) || $timezone === 'UTC') {
            return;
        }

        $calendar = $master->parent;

        if (! $calendar instanceof VCalendar) {
            return;
        }

        foreach (['DTSTART', 'DTEND', 'DUE'] as $name) {
            $property = RecurringSeries::time($master, $name);

            if ($property !== null && $property->hasTime() && ! $property->isFloating() && ! self::zoned($property)) {
                $local = CarbonImmutable::instance($property->getDateTime())->setTimezone($timezone);
                $master->remove($name);
                $master->add($name, $local->format('Ymd\THis'), ['TZID' => $timezone]);
            }
        }

        TimezoneDefinition::ensure($calendar, $timezone);
    }

    /**
     * The excluded dates as the form's list. Unchanged, the stored EXDATE
     * stays as written; else a removed date goes and a new one is written
     * at the series' time of day.
     *
     * @param  array<string, mixed>  $data
     */
    private static function writeExceptions(Component $master, array $data, string $timezone): void
    {
        $start = RecurringSeries::time($master, 'DTSTART');

        if ($start === null || ! is_array($data['exceptions'] ?? null)) {
            return;
        }

        $zone = new DateTimeZone($timezone);
        $wanted = [];

        foreach ($data['exceptions'] as $value) {
            $value = is_array($value) ? ($value['date'] ?? null) : $value;

            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
                $wanted[substr($value, 0, 10)] = true;
            }
        }

        $stored = array_fill_keys(self::exceptions($master, $zone), true);
        ksort($wanted);

        if (array_keys($stored) === array_keys($wanted)) {
            return;
        }

        $series = self::series($master, $timezone);
        $style = $series->time->style($start);
        $time = $series->time->naive($start)->format('H:i:s');
        $master->remove('EXDATE');

        foreach (array_keys($wanted) as $date) {
            $master->add('EXDATE', ...$series->time->valueFor(new DateTimeImmutable($date.' '.$time, new DateTimeZone('UTC')), $style));
        }
    }

    /**
     * @return list<string>
     */
    private static function exceptions(Component $master, DateTimeZone $zone): array
    {
        $dates = [];

        foreach ($master->select('EXDATE') as $property) {
            if ($property instanceof DateTimeProperty) {
                foreach ($property->getDateTimes($zone) as $moment) {
                    $dates[] = CarbonImmutable::instance($moment)->setTimezone(self::zoned($property) ? $moment->getTimezone() : $zone)->format('Y-m-d');
                }
            }
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    /**
     * The start's day on its own wall clock (a UTC time in the user's zone).
     */
    private static function day(DateTimeProperty $start, DateTimeZone $zone): CarbonImmutable
    {
        $moment = CarbonImmutable::instance($start->getDateTime($zone));

        return self::zoned($start) || ! $start->hasTime() ? $moment : $moment->setTimezone($zone);
    }

    private static function zoned(DateTimeProperty $property): bool
    {
        return $property->offsetGet('TZID') instanceof Parameter;
    }

    /**
     * The repeat fields of a form or of read(), in one shape to compare.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function normalized(array $values): array
    {
        $repeat = is_string($values['repeat'] ?? null) ? $values['repeat'] : self::NONE;
        $ends = is_string($values['ends'] ?? null) ? $values['ends'] : self::ENDS_NEVER;
        $exceptions = [];

        foreach (is_array($values['exceptions'] ?? null) ? $values['exceptions'] : [] as $value) {
            $value = is_array($value) ? ($value['date'] ?? null) : $value;

            if (is_string($value) && $value !== '') {
                $exceptions[] = substr($value, 0, 10);
            }
        }

        sort($exceptions);

        return [
            'repeat' => $repeat,
            'interval' => (int) ($values['interval'] ?? 1),
            'weekdays' => $repeat === self::WEEKLY ? self::weekdays($values['weekdays'] ?? []) : [],
            'monthly' => $repeat === self::MONTHLY ? (string) ($values['monthly'] ?? self::BY_DAY) : '',
            'ends' => $ends,
            'until' => $ends === self::ENDS_ON && is_string($values['until'] ?? null) ? substr($values['until'], 0, 10) : null,
            'count' => $ends === self::ENDS_AFTER ? (int) ($values['count'] ?? 0) : null,
            'exceptions' => $repeat === self::NONE ? [] : array_values(array_unique($exceptions)),
        ];
    }

    private static function series(Component $master, string $timezone): RecurringSeries
    {
        return new RecurringSeries($master->parent instanceof VCalendar ? $master->parent : new VCalendar, $master->name, new DateTimeZone($timezone));
    }

    private static function weekday(CarbonImmutable $day): string
    {
        return self::WEEKDAYS[$day->dayOfWeekIso - 1];
    }

    /**
     * @return list<string>
     */
    private static function weekdays(mixed $value): array
    {
        return is_array($value) ? self::sorted(array_values(array_intersect(array_map('strval', $value), self::WEEKDAYS))) : [];
    }

    /**
     * @param  list<string>  $days
     * @return list<string>
     */
    private static function sorted(array $days): array
    {
        return array_values(array_intersect(self::WEEKDAYS, $days));
    }
}
