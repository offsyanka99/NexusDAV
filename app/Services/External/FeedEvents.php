<?php

namespace App\Services\External;

use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Splits a feed into the calendar objects of an external calendar: one per
 * UID, with its recurrence overrides and the time zones it uses. Only
 * events are kept (tasks and notes of the feed are not), and their alarms
 * are dropped, so a copy does not ring on every device. An event without a
 * UID gets one made from its content; one without DTSTART is left out.
 */
final class FeedEvents
{
    public const MAX_EVENTS = 20000;

    private const PRODID = '-//NexusDAV//External calendar//EN';

    /**
     * @return array<string, string> the calendar data by object URI
     */
    public function objects(string $data): array
    {
        try {
            $feed = Reader::read($data, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (Throwable) {
            throw new FeedFailed(FeedFailed::NOT_CALENDAR);
        }

        if (! $feed instanceof VCalendar) {
            throw new FeedFailed(FeedFailed::NOT_CALENDAR);
        }

        $zones = [];

        foreach ($feed->select('VTIMEZONE') as $zone) {
            if ($zone instanceof Component && isset($zone->TZID)) {
                $zones[(string) $zone->TZID] ??= $zone;
            }
        }

        $groups = [];

        foreach ($feed->select('VEVENT') as $event) {
            if (! $event instanceof Component || ! isset($event->DTSTART)) {
                continue;
            }

            $uid = isset($event->UID) ? trim((string) $event->UID) : '';

            if ($uid === '') {
                $uid = 'external-'.sha1($event->serialize()).'@nexusdav';
                $event->add('UID', $uid);
            }

            $recurrence = isset($event->{'RECURRENCE-ID'}) ? (string) $event->{'RECURRENCE-ID'} : '';

            if (! isset($groups[$uid]) && count($groups) >= self::MAX_EVENTS) {
                throw new FeedFailed(FeedFailed::TOO_MANY_EVENTS);
            }

            // A second copy of one occurrence in a broken feed is left out.
            $groups[$uid][$recurrence] ??= $event;
        }

        $objects = [];

        foreach ($groups as $uid => $events) {
            $objects[self::uri((string) $uid)] = $this->object($events, $zones);
        }

        ksort($objects);

        return $objects;
    }

    public static function uri(string $uid): string
    {
        return sha1($uid).'.ics';
    }

    /**
     * @param  array<string, Component>  $events
     * @param  array<string, Component>  $zones
     */
    private function object(array $events, array $zones): string
    {
        $calendar = new VCalendar(['PRODID' => self::PRODID]);
        $copies = [];
        $used = [];

        foreach ($events as $event) {
            $copy = clone $event;
            $copy->remove('VALARM');
            $copies[] = $copy;

            foreach ($copy->children() as $property) {
                $tzid = $property instanceof Property ? $property['TZID'] : null;

                if ($tzid instanceof Parameter) {
                    $used[(string) $tzid->getValue()] = true;
                }
            }
        }

        foreach (array_keys($used) as $tzid) {
            if (isset($zones[$tzid])) {
                $calendar->add(clone $zones[$tzid]);
            }
        }

        foreach ($copies as $copy) {
            $calendar->add($copy);
        }

        return $calendar->serialize();
    }
}
