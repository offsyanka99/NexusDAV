<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeInterface;
use Throwable;

/**
 * The schedule of a task: a five-field cron expression (minute hour day
 * month weekday) in the server time zone, or "" for Off. A task runs at most
 * once an hour, so the minute is one number; a day of the month is 1 to 28,
 * so a monthly task never skips a month.
 */
final class CronSchedule
{
    public const OFF = '';

    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const CUSTOM = 'custom';

    /**
     * The expression in its stored form, "" for Off, or null when it is not
     * allowed.
     */
    public static function normalize(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $value = strtolower(trim((string) preg_replace('/\s+/', ' ', $raw)));

        if ($value === '' || $value === 'off') {
            return self::OFF;
        }

        $fields = explode(' ', $value);

        if (count($fields) !== 5) {
            return null;
        }

        [$minute, $hour, $day, $month, $weekday] = $fields;

        if (preg_match('/^\d{1,2}$/', $minute) !== 1 || (int) $minute > 59) {
            return null;
        }

        if ($day !== '*') {
            if (preg_match('/^\d{1,2}(,\d{1,2})*$/', $day) !== 1) {
                return null;
            }

            foreach (explode(',', $day) as $number) {
                if ((int) $number < 1 || (int) $number > 28) {
                    return null;
                }
            }
        }

        $expression = implode(' ', [(string) (int) $minute, $hour, $day, $month, $weekday]);

        try {
            return CronExpression::isValidExpression($expression) ? $expression : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The latest scheduled time at or before $now, in UTC; null when Off.
     */
    public static function previous(string $expression, DateTimeInterface $now): ?CarbonImmutable
    {
        if ($expression === self::OFF) {
            return null;
        }

        return CarbonImmutable::instance((new CronExpression($expression))->getPreviousRunDate(CarbonImmutable::instance($now)->setTimezone(self::zone()), 0, true, self::zone()))->utc();
    }

    /**
     * The first scheduled time after $now, in UTC; null when Off.
     */
    public static function next(string $expression, DateTimeInterface $now): ?CarbonImmutable
    {
        if ($expression === self::OFF) {
            return null;
        }

        return CarbonImmutable::instance((new CronExpression($expression))->getNextRunDate(CarbonImmutable::instance($now)->setTimezone(self::zone()), 0, false, self::zone()))->utc();
    }

    /**
     * The form's parts of an expression: a frequency, the time, the weekday
     * (0 Sunday to 6 Saturday) and the day of the month. Anything the form
     * cannot show is CUSTOM.
     *
     * @return array{frequency: string, time: string, weekday: int, day: int}
     */
    public static function parts(string $expression): array
    {
        $parts = ['frequency' => self::CUSTOM, 'time' => '03:00', 'weekday' => 1, 'day' => 1];

        if ($expression === self::OFF) {
            return [...$parts, 'frequency' => self::OFF];
        }

        if (preg_match('/^(\d{1,2}) (\d{1,2}) (\*|\d{1,2}) \* (\*|[0-7])$/', $expression, $match) !== 1 || (int) $match[2] > 23 || ($match[3] !== '*' && $match[4] !== '*')) {
            return $parts;
        }

        $parts['time'] = sprintf('%02d:%02d', (int) $match[2], (int) $match[1]);

        if ($match[3] !== '*') {
            return [...$parts, 'frequency' => self::MONTHLY, 'day' => (int) $match[3]];
        }

        if ($match[4] !== '*') {
            return [...$parts, 'frequency' => self::WEEKLY, 'weekday' => (int) $match[4] % 7];
        }

        return [...$parts, 'frequency' => self::DAILY];
    }

    /**
     * The expression for the form's parts; null when they are not valid.
     */
    public static function fromParts(string $frequency, ?string $time, mixed $weekday, mixed $day, ?string $custom = null): ?string
    {
        if ($frequency === self::OFF) {
            return self::OFF;
        }

        if ($frequency === self::CUSTOM) {
            $expression = self::normalize($custom);

            return $expression === self::OFF ? null : $expression;
        }

        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', $time, $match) !== 1) {
            return null;
        }

        $at = (int) $match[2].' '.(int) $match[1];

        $expression = match ($frequency) {
            self::DAILY => $at.' * * *',
            self::WEEKLY => is_numeric($weekday) ? $at.' * * '.((int) $weekday % 7) : null,
            self::MONTHLY => is_numeric($day) ? $at.' '.(int) $day.' * *' : null,
            default => null,
        };

        return $expression === null ? null : self::normalize($expression);
    }

    /**
     * The schedule in words: "Every day at 03:00".
     */
    public static function describe(string $expression): string
    {
        $parts = self::parts($expression);
        $time = self::time($parts['time']);

        return match ($parts['frequency']) {
            self::OFF => __('Off'),
            self::DAILY => __('Every day at :time', ['time' => $time]),
            self::WEEKLY => __('Every :weekday at :time', ['weekday' => self::weekdayName($parts['weekday']), 'time' => $time]),
            self::MONTHLY => __('Every month on day :day at :time', ['day' => $parts['day'], 'time' => $time]),
            default => __('Custom: :expression', ['expression' => $expression]),
        };
    }

    public static function weekdayName(int $weekday): string
    {
        return match ($weekday % 7) {
            0 => __('Sunday'),
            1 => __('Monday'),
            2 => __('Tuesday'),
            3 => __('Wednesday'),
            4 => __('Thursday'),
            5 => __('Friday'),
            default => __('Saturday'),
        };
    }

    public static function zone(): string
    {
        $zone = config('nexusdav.default_timezone', 'UTC');

        return is_string($zone) && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }

    private static function time(string $time): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return (string) config('nexusdav.time_format', '24') === '12'
            ? sprintf('%d:%02d %s', $hour % 12 ?: 12, $minute, $hour < 12 ? 'AM' : 'PM')
            : sprintf('%02d:%02d', $hour, $minute);
    }
}
