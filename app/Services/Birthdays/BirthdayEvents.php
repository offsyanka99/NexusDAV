<?php

namespace App\Services\Birthdays;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\InvalidDataException;

/**
 * Builds the events of a birthday calendar (PR 92): one all-day yearly
 * VEVENT per contact with a BDAY. The UID carries the address book's id and
 * the contact's UID, so it stays the same when the card is renamed, and the
 * object URI is made from the UID. The same contacts on the same day give
 * the same text, so a refresh writes only the differences.
 */
final class BirthdayEvents
{
    /**
     * The year of DTSTART when the birthday has no year: a leap year, so a
     * 29 February birthday starts on a real day.
     */
    private const NO_YEAR = 2000;

    /**
     * @return array{month: int, day: int, year: ?int}|null null when the card has no usable BDAY
     */
    public static function birthday(VCard $card): ?array
    {
        $property = $card->select('BDAY')[0] ?? null;

        if ($property === null || strtolower((string) ($property['VALUE'] ?? '')) === 'text') {
            return null;
        }

        try {
            $parts = DateTimeParser::parseVCardDateTime(trim((string) $property->getValue()));
        } catch (InvalidDataException) {
            return null;
        }

        $month = (int) ($parts['month'] ?? 0);
        $day = (int) ($parts['date'] ?? 0);
        $year = isset($parts['year']) ? (int) $parts['year'] : null;
        // Apple stores a birthday without a year in a placeholder year.
        $omitted = isset($property['X-APPLE-OMIT-YEAR']) ? (int) (string) $property['X-APPLE-OMIT-YEAR'] : null;

        if ($year === 0 || ($year !== null && $year === $omitted)) {
            $year = null;
        }

        if (! checkdate($month, $day, $year ?? self::NO_YEAR)) {
            return null;
        }

        return ['month' => $month, 'day' => $day, 'year' => $year];
    }

    public static function uid(int $addressBookId, string $contactUid): string
    {
        return 'birthday-'.$addressBookId.'-'.$contactUid.'@nexusdav';
    }

    public static function uri(string $uid): string
    {
        return sha1($uid).'.ics';
    }

    /**
     * @param  array{month: int, day: int, year: ?int}  $birthday
     * @param  string  $today  Y-m-d in the owner's time zone
     */
    public function event(string $uid, string $name, array $birthday, string $today, string $locale, DateTimeInterface $stamp): string
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-%02d', $birthday['year'] ?? self::NO_YEAR, $birthday['month'], $birthday['day']), new DateTimeZone('UTC'));

        if ($start === false) {
            throw new \RuntimeException('A birthday has no valid date.');
        }

        $calendar = new VCalendar(['PRODID' => '-//NexusDAV//Birthdays//EN']);
        $event = $calendar->createComponent('VEVENT', [
            'UID' => $uid,
            'DTSTAMP' => (new DateTimeImmutable('@'.$stamp->getTimestamp()))->setTimezone(new DateTimeZone('UTC')),
            'SUMMARY' => trans(":name's birthday", ['name' => $name], $locale),
            'TRANSP' => 'TRANSPARENT',
            'CLASS' => 'PUBLIC',
        ]);
        $event->add('DTSTART', $start, ['VALUE' => 'DATE']);
        $event->add('DTEND', $start->modify('+1 day'), ['VALUE' => 'DATE']);
        // 29 February falls on the last day of February in other years.
        $event->add('RRULE', $birthday['month'] === 2 && $birthday['day'] === 29 ? 'FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=-1' : 'FREQ=YEARLY');

        if ($birthday['year'] !== null) {
            $age = $this->nextYear($birthday, $today) - $birthday['year'];

            if ($age > 0) {
                $event->add('DESCRIPTION', trans('Turns :age', ['age' => $age], $locale));
            }
        }

        $calendar->add($event);

        return $calendar->serialize();
    }

    /**
     * The year of the coming birthday, today included.
     *
     * @param  array{month: int, day: int, year: ?int}  $birthday
     */
    private function nextYear(array $birthday, string $today): int
    {
        $year = (int) substr($today, 0, 4);
        $day = $birthday['month'] === 2 && $birthday['day'] === 29 && ! checkdate(2, 29, $year) ? 28 : $birthday['day'];

        return sprintf('%02d-%02d', $birthday['month'], $day) >= substr($today, 5) ? $year : $year + 1;
    }
}
