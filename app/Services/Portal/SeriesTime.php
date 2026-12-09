<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Throwable;

/**
 * The occurrence keys and wall-clock times of a recurring series (PR 78),
 * read in the user's zone: a floating time or a date is in that zone.
 */
final class SeriesTime
{
    public function __construct(private readonly DateTimeZone $zone) {}

    /**
     * The key of a start, RECURRENCE-ID or EXDATE value.
     */
    public function keyOf(DateTimeProperty $property): string
    {
        return $this->keyFor($property->getDateTime($this->zone), ! $property->hasTime());
    }

    public function keyFor(DateTimeInterface $moment, bool $date): string
    {
        return $date
            ? $moment->format('Ymd')
            : DateTimeImmutable::createFromInterface($moment)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    /**
     * How a time is written: a date, with a TZID, in UTC or floating.
     *
     * @return array{date: bool, tzid: ?string, utc: bool}
     */
    public function style(DateTimeProperty $property): array
    {
        if (! $property->hasTime()) {
            return ['date' => true, 'tzid' => null, 'utc' => false];
        }

        $tzid = $property->offsetGet('TZID');

        if ($tzid instanceof Parameter && is_string($tzid->getValue()) && $tzid->getValue() !== '') {
            try {
                $property->getDateTime();

                return ['date' => false, 'tzid' => $tzid->getValue(), 'utc' => false];
            } catch (Throwable) {
                // An unknown zone is read as UTC by sabre.
            }
        }

        return ['date' => false, 'tzid' => null, 'utc' => ! $property->isFloating()];
    }

    /**
     * The wall-clock time of a value in the zone it is written in, as a
     * UTC time with the same digits; a date is its midnight.
     */
    public function naive(DateTimeProperty $property): DateTimeImmutable
    {
        if (! $property->hasTime()) {
            return self::digits($property->getDateTime($this->zone)->format('Y-m-d 00:00:00'));
        }

        return self::digits($property->getDateTime($property->isFloating() ? $this->zone : null)->format('Y-m-d H:i:s'));
    }

    /**
     * A value for the wall-clock time in the style.
     *
     * @param  array{date: bool, tzid: ?string, utc: bool}  $style
     * @return array{0: string, 1: array<string, string>}
     */
    public function valueFor(DateTimeImmutable $naive, array $style): array
    {
        if ($style['date']) {
            return [$naive->format('Ymd'), ['VALUE' => 'DATE']];
        }

        if ($style['tzid'] !== null) {
            return [$naive->format('Ymd\THis'), ['TZID' => $style['tzid']]];
        }

        return [$naive->format($style['utc'] ? 'Ymd\THis\Z' : 'Ymd\THis'), []];
    }

    /**
     * The key's wall-clock time in the style of the series' start.
     */
    public function naiveKey(DateTimeProperty $start, string $key): DateTimeImmutable
    {
        if (strlen($key) === 8) {
            $day = self::digits(substr($key, 0, 4).'-'.substr($key, 4, 2).'-'.substr($key, 6, 2).' 00:00:00');

            if (! $start->hasTime()) {
                return $day;
            }

            [$hour, $minute, $second] = array_map('intval', explode(':', $this->naive($start)->format('H:i:s')));

            return $day->setTime($hour, $minute, $second);
        }

        $instant = self::instant($key);

        if (! $start->hasTime()) {
            return self::digits($instant->setTimezone($this->zone)->format('Y-m-d 00:00:00'));
        }

        $style = $this->style($start);
        $zone = $style['tzid'] !== null ? $start->getDateTime()->getTimezone() : ($style['utc'] ? new DateTimeZone('UTC') : $this->zone);

        return self::digits($instant->setTimezone($zone)->format('Y-m-d H:i:s'));
    }

    public function instantOf(DateTimeProperty $start, string $key): DateTimeImmutable
    {
        if (strlen($key) !== 8) {
            return self::instant($key);
        }

        return new DateTimeImmutable($this->naiveKey($start, $key)->format('Y-m-d H:i:s'), $start->getDateTime($this->zone)->getTimezone());
    }

    public static function shift(DateTimeImmutable $naive, int $seconds): DateTimeImmutable
    {
        return $naive->modify(sprintf('%+d seconds', $seconds));
    }

    private static function digits(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private static function instant(string $key): DateTimeImmutable
    {
        $instant = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $key, new DateTimeZone('UTC'));

        if ($instant === false) {
            throw new InvalidItem('That occurrence is not part of the series.');
        }

        return $instant;
    }
}
