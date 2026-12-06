<?php

namespace App\Services\Mail;

use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\DiagnosticEventWriter;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Recur\NoInstancesException;

/**
 * iTIP invitations by email to attendees who are not users of this server
 * (PR 98). CalendarBackend calls changed() after each event write or delete,
 * from DAV or the portal, inside the write's transaction; the mails are
 * queued after it commits. Only the organizer's events send: the ORGANIZER
 * must be an active user with this calendar in their home. A local attendee
 * (any principal's email, a disabled user's too), the organizer and an
 * attendee with SCHEDULE-AGENT=CLIENT or NONE are never mailed. An event that
 * is over sends nothing. Replies are not read: Reply-To is the organizer.
 */
class Invitations
{
    public const TYPE = 'invitation';

    public const PER_HOUR = 50;

    public const NEW = 'new';

    public const UPDATE = 'update';

    public const CANCEL = 'cancel';

    /**
     * A change to one of these, in any instance of the event, is sent to
     * every attendee. Others (color, categories, alarms, PARTSTAT) are not.
     */
    private const SIGNIFICANT = ['DTSTART', 'DTEND', 'DURATION', 'SUMMARY', 'LOCATION', 'DESCRIPTION', 'RRULE', 'RDATE', 'EXDATE'];

    private int $paused = 0;

    private int $unsent = 0;

    public function __construct(
        private OutboundMail $mail,
        private DiagnosticEventWriter $diagnostics,
        private MailTemplates $templates,
    ) {}

    /**
     * Runs the callback without invitations, for an import of a file.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutMail(Closure $callback): mixed
    {
        $this->paused++;

        try {
            return $callback();
        } finally {
            $this->paused--;
        }
    }

    /**
     * Invitations not sent because email is off, since the last call.
     */
    public function takeUnsent(): int
    {
        $unsent = $this->unsent;
        $this->unsent = 0;

        return $unsent;
    }

    public function changed(int $calendarId, string $objectUri, ?string $before, ?string $after): void
    {
        if ($this->paused > 0 || (! self::mentionsAttendees($before) && ! self::mentionsAttendees($after))) {
            return;
        }

        $old = self::parse($before);
        $new = self::parse($after);
        $current = $new ?? $old;

        if ($current === null) {
            return;
        }

        $master = self::master($current);
        $organizer = isset($master->ORGANIZER) ? self::address($master->ORGANIZER->getValue()) : null;
        $user = $organizer === null ? null : $this->organizer($organizer, $calendarId);

        if (! $user instanceof User) {
            return;
        }

        // A move is a create in one calendar of the home and a delete in the
        // other, in either order: the copy that stays is the previous body.
        if ($old === null || $new === null) {
            $copy = $this->copyElsewhere($user, $calendarId, self::uid($master));

            if ($copy !== null && $new === null) {
                return;
            }

            $old ??= $copy;
        }

        if (! self::upcoming($current)) {
            return;
        }

        $messages = $this->messages($old, $new, $organizer);

        if ($messages === []) {
            return;
        }

        if (! $this->mail->enabled()) {
            $this->unsent += count($messages);
            $this->diagnostics->recordMailNotSent($user->username, DiagnosticEvent::REASON_INVITATIONS_MAIL_OFF, count($messages));

            return;
        }

        $this->queue($user, $organizer, $messages);
    }

    /**
     * @return list<array{to: string, kind: string, calendar: VCalendar}>
     */
    private function messages(?VCalendar $old, ?VCalendar $new, string $organizer): array
    {
        $was = $old === null ? [] : $this->attendees($old, $organizer);
        $messages = [];

        if ($new === null) {
            foreach ($was as $address) {
                $messages[] = ['to' => $address, 'kind' => self::CANCEL, 'calendar' => $old];
            }

            return $messages;
        }

        $now = $this->attendees($new, $organizer);
        $wasCancelled = $old !== null && self::cancelled($old);

        if (self::cancelled($new)) {
            if ($old !== null && ! $wasCancelled) {
                foreach ($now as $address) {
                    $messages[] = ['to' => $address, 'kind' => self::CANCEL, 'calendar' => $new];
                }
            }

            return $messages;
        }

        $changed = $old === null || $wasCancelled || self::signature($old) !== self::signature($new);

        foreach ($now as $key => $address) {
            $invited = isset($was[$key]) && ! $wasCancelled;

            if ($changed || ! $invited) {
                $messages[] = ['to' => $address, 'kind' => $invited ? self::UPDATE : self::NEW, 'calendar' => $new];
            }
        }

        if ($old !== null && ! $wasCancelled) {
            foreach (array_diff_key($was, $now) as $address) {
                $messages[] = ['to' => $address, 'kind' => self::CANCEL, 'calendar' => $old];
            }
        }

        return $messages;
    }

    /**
     * @param  list<array{to: string, kind: string, calendar: VCalendar}>  $messages
     */
    private function queue(User $user, string $organizer, array $messages): void
    {
        $key = 'nexusdav-invitation-mail:'.$user->getKey();
        $over = 0;

        foreach ($messages as $message) {
            if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
                RateLimiter::hit($key, 3600);
                $over++;

                continue;
            }

            RateLimiter::hit($key, 3600);
            $cancel = $message['kind'] === self::CANCEL;
            [$subject, $text, $values] = $this->text($user, $organizer, $message['kind'], self::master($message['calendar']));

            $this->mail->queue($this->templates->apply(new MailMessage(
                self::TYPE,
                $message['to'],
                $subject,
                $text,
                $organizer,
                self::itip($message['calendar'], $cancel ? 'CANCEL' : 'REQUEST'),
                $cancel ? 'CANCEL' : 'REQUEST',
            ), MailTemplates::INVITATION, $user->resolvedLocale(), $values));
        }

        if ($over > 0) {
            Log::notice('Mail not sent: hourly limit of invitations', [
                'type' => self::TYPE,
                'username' => $user->username,
                'over' => $over,
            ]);
        }
    }

    /**
     * The subject, the text, and the values a template gets.
     *
     * @return array{string, string, array<string, string>}
     */
    private function text(User $user, string $organizer, string $kind, Component $event): array
    {
        $locale = $user->resolvedLocale();
        $summary = trim((string) ($event->SUMMARY ?? ''));
        $replace = [
            'organizer' => $user->getFilamentName(),
            'summary' => $summary !== '' ? $summary : __('(no title)', [], $locale),
            'address' => $organizer,
        ];

        [$subject, $first] = match ($kind) {
            self::NEW => [__('Invitation: :summary', $replace, $locale), __(':organizer invites you to ":summary".', $replace, $locale)],
            self::UPDATE => [__('Updated invitation: :summary', $replace, $locale), __(':organizer changed ":summary".', $replace, $locale)],
            default => [__('Cancelled: :summary', $replace, $locale), __(':organizer cancelled ":summary".', $replace, $locale)],
        };

        $lines = [$first];
        $start = isset($event->DTSTART) ? $event->DTSTART : null;
        $when = $start instanceof DateTimeProperty ? self::when($start) : '';

        if ($when !== '') {
            $lines[] = __('When: :time', ['time' => $when], $locale);
        }

        $location = trim((string) ($event->LOCATION ?? ''));

        if ($location !== '') {
            $lines[] = __('Where: :location', ['location' => $location], $locale);
        }

        if ($kind !== self::CANCEL) {
            $lines[] = __('Open the attached invitation in your calendar app to add the event and answer.', [], $locale);
        }

        $lines[] = __('Replies to this email go to :address.', $replace, $locale);

        return [$subject, implode("\n\n", $lines), [
            'kind' => MailTemplates::invitationWord($kind, $locale),
            'title' => $replace['summary'],
            'when' => $when,
            'where' => $location,
            'description' => trim((string) ($event->DESCRIPTION ?? '')),
            'organizer' => $replace['organizer'],
        ]];
    }

    private static function when(DateTimeProperty $start): string
    {
        if (! $start->hasTime()) {
            return $start->getDateTime()->format('Y-m-d');
        }

        $time = $start->getDateTime();

        return $start->isFloating() ? $time->format('Y-m-d H:i') : $time->format('Y-m-d H:i').' ('.$time->getTimezone()->getName().')';
    }

    private static function itip(VCalendar $source, string $method): string
    {
        $calendar = clone $source;
        $calendar->remove('METHOD');
        $calendar->add('METHOD', $method);

        foreach ($calendar->select('VEVENT') as $event) {
            foreach ($event->select('VALARM') as $alarm) {
                $event->remove($alarm);
            }

            $event->DTSTAMP = now('UTC')->toDateTimeImmutable();

            if ($method === 'CANCEL') {
                $event->STATUS = 'CANCELLED';
                $event->SEQUENCE = (int) (string) ($event->SEQUENCE ?? 0) + 1;
            }
        }

        return $calendar->serialize();
    }

    /**
     * The external attendees, keyed by the address in lower case.
     *
     * @return array<string, string>
     */
    private function attendees(VCalendar $calendar, string $organizer): array
    {
        $found = [];

        foreach ($calendar->select('VEVENT') as $event) {
            foreach ($event->select('ATTENDEE') as $attendee) {
                $agent = strtoupper((string) ($attendee['SCHEDULE-AGENT'] ?? 'SERVER'));
                $address = self::address($attendee->getValue());

                if ($address !== null && $address !== $organizer && ! in_array($agent, ['CLIENT', 'NONE'], true)) {
                    $found[$address] = $address;
                }
            }
        }

        if ($found === []) {
            return [];
        }

        $local = DB::table('principals')
            ->whereNotNull('email')
            ->whereIn(DB::raw('lower(email)'), array_keys($found))
            ->pluck('email')
            ->map(static fn (mixed $email): string => mb_strtolower((string) $email))
            ->all();

        return array_diff_key($found, array_flip($local));
    }

    /**
     * The active user whose email is the organizer's and who has this
     * calendar in their home, as its owner or a sharee.
     */
    private function organizer(string $address, int $calendarId): ?User
    {
        $user = User::query()->where(DB::raw('lower(email)'), $address)->where('is_active', true)->first();

        if (! $user instanceof User) {
            return null;
        }

        $inHome = DB::table('calendarinstances')
            ->where('calendarid', $calendarId)
            ->where('principaluri', $user->principal_uri)
            ->exists();

        return $inHome ? $user : null;
    }

    private function copyElsewhere(User $user, int $calendarId, string $uid): ?VCalendar
    {
        if ($uid === '') {
            return null;
        }

        $calendars = DB::table('calendarinstances')
            ->where('principaluri', $user->principal_uri)
            ->where('calendarid', '!=', $calendarId)
            ->pluck('calendarid');
        $data = $calendars->isEmpty() ? null : DB::table('calendarobjects')
            ->whereIn('calendarid', $calendars)
            ->where('uid', $uid)
            ->value('calendardata');

        return $data === null ? null : self::parse(BinaryValue::toString($data));
    }

    private static function mentionsAttendees(?string $data): bool
    {
        return $data !== null && stripos($data, 'ATTENDEE') !== false;
    }

    private static function parse(?string $data): ?VCalendar
    {
        if ($data === null) {
            return null;
        }

        try {
            $calendar = Reader::read($data);
        } catch (ParseException) {
            return null;
        }

        return $calendar instanceof VCalendar && $calendar->select('VEVENT') !== [] ? $calendar : null;
    }

    /**
     * The event without RECURRENCE-ID, or the first one. parse() returns
     * only calendars with a VEVENT.
     */
    private static function master(VCalendar $calendar): Component
    {
        foreach ($calendar->select('VEVENT') as $event) {
            if ($event instanceof Component && ! isset($event->{'RECURRENCE-ID'})) {
                return $event;
            }
        }

        /** @var Component */
        return $calendar->VEVENT;
    }

    private static function uid(Component $event): string
    {
        return isset($event->UID) ? (string) $event->UID : '';
    }

    private static function address(mixed $value): ?string
    {
        $value = trim((string) $value);

        if (stripos($value, 'mailto:') !== 0) {
            return null;
        }

        $address = mb_strtolower(substr($value, 7));

        return filter_var($address, FILTER_VALIDATE_EMAIL) === false ? null : $address;
    }

    private static function cancelled(VCalendar $calendar): bool
    {
        return strtoupper((string) (self::master($calendar)->STATUS ?? '')) === 'CANCELLED';
    }

    /**
     * Whether an occurrence of the event ends after now.
     */
    private static function upcoming(VCalendar $calendar): bool
    {
        try {
            $iterator = new EventIterator($calendar, self::uid(self::master($calendar)));
        } catch (NoInstancesException) {
            return false;
        }

        if ($iterator->isInfinite()) {
            return true;
        }

        $iterator->fastForward(now()->toDateTimeImmutable());

        return $iterator->valid();
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    private static function signature(VCalendar $calendar): array
    {
        $signature = [];

        foreach ($calendar->select('VEVENT') as $event) {
            $recurrence = $event->{'RECURRENCE-ID'};
            $properties = [];

            foreach (self::SIGNIFICANT as $name) {
                foreach ($event->select($name) as $property) {
                    $properties[$name][] = $property->serialize();
                }
            }

            $signature[$recurrence === null ? 'master' : (string) $recurrence->getValue()] = $properties;
        }

        ksort($signature);

        return $signature;
    }
}
