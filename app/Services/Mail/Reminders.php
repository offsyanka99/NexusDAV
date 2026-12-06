<?php

namespace App\Services\Mail;

use App\Jobs\SendReminder;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\DiagnosticEventWriter;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Recur\NoInstancesException;
use Throwable;

/**
 * Email reminders (PR 99): an event's VALARM with ACTION:EMAIL is mailed to
 * the calendar's owner at its time. CalendarBackend calls changed() after
 * each write; the event's rows in calendar_reminders are replaced by the
 * next send of each email alarm, each with a delayed SendReminder job. For
 * a series only the next occurrence is queued; the job queues the one after
 * it. A job that finds its row gone or moved does nothing, and it deletes
 * the row before it sends, so a reminder goes out at most once. A job that
 * runs more than LATE_MINUTES after its time (the worker was down) sends
 * nothing. The event itself is never changed.
 */
class Reminders
{
    public const TYPE = 'reminder';

    public const LATE_MINUTES = 15;

    public const PER_HOUR = 50;

    /**
     * Occurrences looked at for the next send of the alarms of a series.
     */
    private const SEARCH = 500;

    public function __construct(
        private OutboundMail $mail,
        private DiagnosticEventWriter $diagnostics,
        private MailTemplates $templates,
    ) {}

    public function changed(int $calendarId, string $objectUri, ?string $before, ?string $after): void
    {
        if (! self::hasEmailAlarm($before) && ! self::hasEmailAlarm($after)) {
            return;
        }

        DB::table('calendar_reminders')->where('calendar_id', $calendarId)->where('object_uri', $objectUri)->delete();
        $calendar = self::hasEmailAlarm($after) ? self::parse($after) : null;
        $owner = $calendar === null ? null : $this->owner($calendarId);

        if ($calendar === null || ! $owner instanceof User) {
            return;
        }

        foreach (self::upcoming($calendar, new DateTimeZone($owner->resolvedTimezone()), CarbonImmutable::now()) as $alarm => $next) {
            $this->schedule($calendarId, $objectUri, $alarm, $next);
        }
    }

    /**
     * Runs from SendReminder at the row's fire time.
     */
    public function fire(int $id, string $fireAt): void
    {
        DB::transaction(function () use ($id, $fireAt): void {
            $row = DB::table('calendar_reminders')->where('id', $id)->first();

            // Claimed by deleting it: a second job for the row finds nothing.
            if ($row === null || ! self::sameTime($row->fire_at, $fireAt)
                || DB::table('calendar_reminders')->where('id', $id)->delete() !== 1) {
                return;
            }

            $calendarId = (int) $row->calendar_id;
            $objectUri = (string) $row->object_uri;
            $data = DB::table('calendarobjects')->where('calendarid', $calendarId)->where('uri', $objectUri)->value('calendardata');
            $calendar = $data === null ? null : self::parse(BinaryValue::toString($data));
            $owner = $calendar === null ? null : $this->owner($calendarId);

            if ($calendar === null || ! $owner instanceof User) {
                return;
            }

            $zone = new DateTimeZone($owner->resolvedTimezone());
            $fire = CarbonImmutable::parse((string) $row->fire_at, 'UTC');
            $this->send($owner, $calendar, $zone, $fire, CarbonImmutable::parse((string) $row->starts_at, 'UTC'));

            $after = $fire->max(CarbonImmutable::now());
            $next = self::upcoming($calendar, $zone, $after)[(int) $row->alarm] ?? null;

            if ($next !== null) {
                $this->schedule($calendarId, $objectUri, (int) $row->alarm, $next);
            }
        });
    }

    private function send(User $owner, VCalendar $calendar, DateTimeZone $zone, CarbonImmutable $fire, CarbonImmutable $start): void
    {
        if ($fire->addMinutes(self::LATE_MINUTES)->isPast()) {
            Log::info('Reminder not sent: too late', ['type' => self::TYPE, 'username' => $owner->username]);

            return;
        }

        if (! $this->mail->enabled()) {
            $this->diagnostics->recordMailNotSent($owner->username, DiagnosticEvent::REASON_REMINDERS_MAIL_OFF, 1);

            return;
        }

        if (! $owner->is_active || $owner->email === '') {
            return;
        }

        $key = 'nexusdav-reminder-mail:'.$owner->getKey();

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            RateLimiter::hit($key, 3600);
            Log::notice('Mail not sent: hourly limit of reminders', [
                'type' => self::TYPE,
                'username' => $owner->username,
                'over' => RateLimiter::attempts($key) - self::PER_HOUR,
            ]);

            return;
        }

        RateLimiter::hit($key, 3600);
        $event = self::occurrence($calendar, $zone, $start);
        $locale = $owner->resolvedLocale();
        $summary = trim((string) ($event->SUMMARY ?? ''));
        $local = $start->setTimezone($zone);
        $allDay = isset($event->DTSTART) && $event->DTSTART instanceof DateTimeProperty && ! $event->DTSTART->hasTime();
        $when = $allDay ? $local->format('Y-m-d') : $local->format('Y-m-d H:i').' ('.$zone->getName().')';
        $lines = [__('When: :time', ['time' => $when], $locale)];
        $location = trim((string) ($event->LOCATION ?? ''));
        $description = trim((string) ($event->DESCRIPTION ?? ''));

        if ($location !== '') {
            $lines[] = __('Where: :location', ['location' => $location], $locale);
        }

        if ($description !== '') {
            $lines[] = $description;
        }

        $title = $summary !== '' ? $summary : __('(no title)', [], $locale);
        $message = new MailMessage(self::TYPE, $owner->email, $title, implode("\n\n", $lines));

        $this->mail->queue($this->templates->apply($message, MailTemplates::REMINDER, $locale, [
            'title' => $title,
            'when' => $when,
            'where' => $location,
            'description' => $description,
        ]));
    }

    /**
     * @param  array{fire: CarbonImmutable, start: CarbonImmutable}  $next
     */
    private function schedule(int $calendarId, string $objectUri, int $alarm, array $next): void
    {
        $fireAt = $next['fire']->format('Y-m-d H:i:s');
        $id = (int) DB::table('calendar_reminders')->insertGetId([
            'calendar_id' => $calendarId,
            'object_uri' => $objectUri,
            'alarm' => $alarm,
            'fire_at' => $fireAt,
            'starts_at' => $next['start']->format('Y-m-d H:i:s'),
        ]);

        SendReminder::dispatch($id, $fireAt)->delay($next['fire'])->afterCommit();
    }

    /**
     * The next send after $after of each email alarm, keyed by the alarm's
     * place among the email alarms of its occurrence. Times are UTC.
     *
     * @return array<int, array{fire: CarbonImmutable, start: CarbonImmutable}>
     */
    private static function upcoming(VCalendar $calendar, DateTimeZone $zone, DateTimeInterface $after): array
    {
        $wanted = 0;

        foreach ($calendar->select('VEVENT') as $event) {
            $wanted = max($wanted, count(self::emailAlarms($event)));
        }

        try {
            $iterator = new EventIterator($calendar, self::uid($calendar), $zone);
        } catch (NoInstancesException|InvalidDataException|InvalidArgumentException) {
            return [];
        }

        // An alarm can fire after its occurrence ends; a week covers the
        // usual ones.
        $iterator->fastForward(DateTimeImmutable::createFromInterface($after)->modify('-7 days'));
        $found = [];

        for ($i = 0; $wanted > count($found) && $iterator->valid() && $i < self::SEARCH; $i++, $iterator->next()) {
            $event = $iterator->getEventObject();

            foreach (self::emailAlarms($event) as $alarm => $component) {
                $fire = self::fireTime($component, $iterator->getDtStart(), $iterator->getDtEnd());

                if (! isset($found[$alarm]) && $fire !== null && $fire > $after) {
                    $found[$alarm] = [
                        'fire' => CarbonImmutable::instance($fire)->utc(),
                        'start' => CarbonImmutable::instance($iterator->getDtStart())->utc(),
                    ];
                }
            }
        }

        return $found;
    }

    private static function fireTime(Component $alarm, DateTimeImmutable $start, DateTimeImmutable $end): ?DateTimeImmutable
    {
        $trigger = isset($alarm->TRIGGER) ? $alarm->TRIGGER : null;

        if ($trigger === null) {
            return null;
        }

        try {
            if ($trigger instanceof DateTimeProperty) {
                return $trigger->getDateTime();
            }

            $related = strtoupper((string) ($trigger['RELATED'] ?? 'START')) === 'END' ? $end : $start;

            return $related->add(DateTimeParser::parseDuration((string) $trigger));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<Component>
     */
    private static function emailAlarms(Component $event): array
    {
        $alarms = [];

        foreach ($event->select('VALARM') as $alarm) {
            if ($alarm instanceof Component && isset($alarm->ACTION) && strtoupper(trim((string) $alarm->ACTION)) === 'EMAIL') {
                $alarms[] = $alarm;
            }
        }

        return $alarms;
    }

    /**
     * The occurrence that starts at $start, as its own VEVENT, or the first
     * VEVENT when it is not found.
     */
    private static function occurrence(VCalendar $calendar, DateTimeZone $zone, CarbonImmutable $start): Component
    {
        try {
            $iterator = new EventIterator($calendar, self::uid($calendar), $zone);
            $iterator->fastForward($start->toDateTimeImmutable());

            for ($i = 0; $iterator->valid() && $i < self::SEARCH; $i++, $iterator->next()) {
                if ($iterator->getDtStart()->getTimestamp() === $start->getTimestamp()) {
                    return $iterator->getEventObject();
                }

                if ($iterator->getDtStart()->getTimestamp() > $start->getTimestamp()) {
                    break;
                }
            }
        } catch (NoInstancesException|InvalidDataException|InvalidArgumentException) {
        }

        /** @var Component */
        return $calendar->VEVENT;
    }

    private function owner(int $calendarId): ?User
    {
        $principal = (string) DB::table('calendarinstances')->where('calendarid', $calendarId)->where('access', 1)->value('principaluri');

        return str_starts_with($principal, 'principals/')
            ? User::query()->where('username', substr($principal, strlen('principals/')))->first()
            : null;
    }

    private static function uid(VCalendar $calendar): string
    {
        foreach ($calendar->select('VEVENT') as $event) {
            if ($event instanceof Component && isset($event->UID)) {
                return (string) $event->UID;
            }
        }

        return '';
    }

    private static function sameTime(mixed $stored, string $fireAt): bool
    {
        return CarbonImmutable::parse((string) $stored, 'UTC')->equalTo(CarbonImmutable::parse($fireAt, 'UTC'));
    }

    private static function hasEmailAlarm(?string $data): bool
    {
        return $data !== null && stripos($data, 'ACTION:EMAIL') !== false;
    }

    private static function parse(string $data): ?VCalendar
    {
        try {
            $calendar = Reader::read($data);
        } catch (ParseException) {
            return null;
        }

        return $calendar instanceof VCalendar && $calendar->select('VEVENT') !== [] ? $calendar : null;
    }
}
