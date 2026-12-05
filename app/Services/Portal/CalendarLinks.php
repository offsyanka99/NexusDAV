<?php

namespace App\Services\Portal;

use App\Models\CalendarLink;
use App\Models\User;
use App\Services\Portal\Exceptions\NotFound;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sabre\VObject\Component\VCalendar;
use Throwable;

/**
 * Read-only calendar links: an owner publishes one of their calendars at a
 * secret address, /ical/<token>.ics, that a calendar app subscribes to with
 * no sign-in. The feed holds the events only, without their reminders.
 *
 * The token is found by its SHA-256 and kept encrypted with the app key, so
 * the owner can copy the link again; a new link replaces it. A link answers
 * only while Calendar links and CalDAV are on, the owner is active and still
 * sees the calendar as its owner.
 */
final class CalendarLinks
{
    public function __construct(
        private PortalCollections $collections,
        private CalendarItemReader $reader,
    ) {}

    public static function enabled(): bool
    {
        return filter_var(config('nexusdav.features.calendar_links', false), FILTER_VALIDATE_BOOLEAN)
            && filter_var(config('nexusdav.features.caldav', true), FILTER_VALIDATE_BOOLEAN);
    }

    public function find(User $owner, int $calendarId): ?CalendarLink
    {
        $this->owned($owner, $calendarId);

        return CalendarLink::query()->where('calendar_id', $calendarId)->first();
    }

    /**
     * A new link for the calendar; an earlier one stops working.
     */
    public function create(User $owner, int $calendarId): CalendarLink
    {
        $this->owned($owner, $calendarId);
        $token = Str::random(48);

        return DB::transaction(fn (): CalendarLink => CalendarLink::query()->updateOrCreate(
            ['calendar_id' => $calendarId],
            ['user_id' => $owner->getKey(), 'token_hash' => self::hash($token), 'token' => $token, 'last_used_at' => null],
        ));
    }

    public function delete(User $owner, int $calendarId): bool
    {
        $this->owned($owner, $calendarId);

        return CalendarLink::query()->where('calendar_id', $calendarId)->delete() > 0;
    }

    /**
     * The address of the link; null when the app key changed and it can no
     * longer be read (a new link is needed).
     */
    public function url(CalendarLink $link): ?string
    {
        try {
            $token = (string) $link->getAttribute('token');
        } catch (Throwable) {
            return null;
        }

        return rtrim((string) config('app.url'), '/').'/ical/'.$token.'.ics';
    }

    public static function webcal(string $url): string
    {
        return (string) preg_replace('#^https?://#', 'webcal://', $url);
    }

    /**
     * The link, its owner and calendar for a token, or null when it does not answer.
     *
     * @return array{CalendarLink, User, CollectionRef}|null
     */
    public function resolve(string $token): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $link = CalendarLink::query()->where('token_hash', self::hash($token))->first();
        $owner = $link?->user;

        if (! $link instanceof CalendarLink || ! $owner instanceof User || ! $owner->is_active) {
            return null;
        }

        try {
            return [$link, $owner, $this->owned($owner, $link->calendar_id)];
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * Changes whenever the feed would: an object, the name, or a new link.
     */
    public function etag(CalendarLink $link, CollectionRef $ref): string
    {
        $syncToken = DB::table('calendars')->where('id', $ref->id)->value('synctoken');

        return '"'.hash('sha256', implode("\0", [$link->token_hash, (string) $syncToken, $ref->name])).'"';
    }

    public function used(CalendarLink $link): void
    {
        CalendarLink::query()
            ->whereKey($link->getKey())
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subMinutes(15)))
            ->update(['last_used_at' => now()]);
    }

    /**
     * The events of the calendar as one VCALENDAR, each VTIMEZONE once,
     * generated object by object.
     *
     * @return Generator<int, string>
     */
    public function feed(User $owner, CollectionRef $ref): Generator
    {
        $calendar = new VCalendar;

        yield "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//NexusDAV//Calendar link//EN\r\nCALSCALE:GREGORIAN\r\n"
            .$calendar->createProperty('NAME', $ref->name)->serialize()
            .$calendar->createProperty('X-WR-CALNAME', $ref->name)->serialize()
            ."REFRESH-INTERVAL;VALUE=DURATION:PT1H\r\nX-PUBLISHED-TTL:PT1H\r\n";

        $calendar->destroy();
        $zones = [];

        foreach ($this->reader->all($owner, $ref->id) as $item) {
            try {
                $object = $item->calendar();
            } catch (Throwable) {
                continue;
            }

            $events = $object->select('VEVENT');

            if ($events !== []) {
                foreach ($object->select('VTIMEZONE') as $zone) {
                    $tzid = (string) ($zone->TZID ?? '');

                    if (! isset($zones[$tzid])) {
                        $zones[$tzid] = true;

                        yield $zone->serialize();
                    }
                }

                foreach ($events as $event) {
                    $event->remove('VALARM');

                    yield $event->serialize();
                }
            }

            $object->destroy();
        }

        yield "END:VCALENDAR\r\n";
    }

    private function owned(User $owner, int $calendarId): CollectionRef
    {
        $ref = $this->collections->find($owner, CollectionRef::CALENDAR, $calendarId);

        if (! $ref->isOwner()) {
            throw new NotFound;
        }

        return $ref;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
