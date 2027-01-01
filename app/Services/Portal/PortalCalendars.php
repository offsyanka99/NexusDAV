<?php

namespace App\Services\Portal;

use App\Models\BirthdayCalendar;
use App\Models\CalendarInstance;
use App\Models\ExternalCalendar;
use App\Models\HolidayCalendar;
use App\Models\User;
use App\Services\Birthdays\BirthdayCalendarService;
use App\Services\Birthdays\BirthdayChanges;
use App\Services\Dav\CalendarBackend;
use App\Services\Dav\CollectionService;
use App\Services\Dav\DavWriteLock;
use App\Services\External\ExternalCalendarService;
use App\Services\External\ExternalChanges;
use App\Services\Holidays\HolidayCalendarService;
use App\Services\Holidays\HolidayChanges;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The user's own calendars in the portal (PR 54 and PR 55): create, edit
 * and delete through CollectionService, the same as the admin panel; the
 * user's own name and color for a calendar shared with them (their
 * instance, as a client's PROPPATCH would set them); holiday calendars
 * through HolidayCalendarService and birthday calendars through
 * BirthdayCalendarService. Every call looks the calendar up again
 * for the signed-in user (Decision 10).
 */
final class PortalCalendars
{
    public const HOLIDAY_COLOR = '#B91C1C';

    public const BIRTHDAY_COLOR = '#DB2777';

    public const EXTERNAL_COLOR = '#0D9488';

    public function __construct(
        private PortalCollections $collections,
        private CollectionService $service,
    ) {}

    /**
     * A new calendar with events, and tasks and notes when asked for while
     * their switches are on. Its URI comes from the name (see uri()).
     */
    public function create(User $user, string $name, string $color, ?string $description, bool $tasks, bool $notes, ?string $timezone = null): CollectionRef
    {
        $uri = $this->uri($user, $name);
        $this->call(fn () => $this->service->createCalendar($user, $uri, $name, $description, $color, $tasks, $notes));
        $ref = $this->byUri($user, $uri);

        if ($timezone !== null && $timezone !== $ref->timezone) {
            $this->call(fn () => $this->service->setCalendarTimezone($user, $this->instance($ref), $timezone));
            $ref = $this->byUri($user, $uri);
        }

        return $ref;
    }

    /**
     * The owner changes the calendar itself; a sharee changes only their own
     * name and color for it. The time zone is the user's own instance's.
     */
    public function update(User $user, int $calendarId, string $name, string $color, ?string $description, bool $tasks, bool $notes, ?string $timezone = null): void
    {
        $ref = $this->collections->find($user, CollectionRef::CALENDAR, $calendarId);
        $instance = $this->instance($ref);

        if ($timezone !== null && $timezone !== $ref->timezone) {
            $this->call(fn () => $this->service->setCalendarTimezone($user, $instance, $timezone));
            $instance->refresh();
        }

        if ($ref->isOwner()) {
            $this->call(fn () => $this->service->updateCalendar($user, $instance, $name, $description, $color, $tasks, $notes));

            return;
        }

        $name = trim($name);
        $color = strtoupper(trim($color));

        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidItem($name === '' ? 'Display name is required.' : 'Display name is too long.');
        }

        if (preg_match(CollectionService::COLOR_PATTERN, $color) !== 1) {
            throw new InvalidItem('Color must be #RRGGBB.');
        }

        DB::transaction(function () use ($ref, $instance, $name, $color): void {
            DavWriteLock::lockCalendar($ref->id);
            app(CalendarBackend::class)->updateCollection($ref->id, (int) $instance->getKey(), $name, $instance->description, $color);
        });
    }

    public function delete(User $user, int $calendarId): void
    {
        $ref = $this->owned($user, $calendarId);
        $this->call(fn () => $this->service->deleteCalendar($user, $this->instance($ref)));
    }

    /**
     * What deleting the calendar takes with it, for the confirmation.
     *
     * @return array{events: int, tasks: int, notes: int, sharees: int}
     */
    public function summary(User $user, int $calendarId): array
    {
        $ref = $this->owned($user, $calendarId);
        $counts = DB::table('calendarobjects')->where('calendarid', $ref->id)
            ->selectRaw('componenttype, count(*) as total')->groupBy('componenttype')->pluck('total', 'componenttype');

        return [
            'events' => (int) ($counts['VEVENT'] ?? 0),
            'tasks' => (int) ($counts['VTODO'] ?? 0),
            'notes' => (int) ($counts['VJOURNAL'] ?? 0),
            'sharees' => CalendarInstance::query()->where('calendarid', $ref->id)->where('access', '!=', CalendarInstance::OWNER)->count(),
        ];
    }

    /**
     * @param  list<string>  $types
     */
    public function createHoliday(User $user, string $name, string $color, string $region, string $locale, array $types): HolidayCalendar
    {
        $uri = $this->uri($user, $name, 'holidays');

        try {
            return app(HolidayCalendarService::class)->create($user, $uri, $name, $color, $region, $locale, $types);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }

    /**
     * New holiday choices, and the name and color, of the user's own holiday
     * calendar; the events follow.
     *
     * @param  list<string>  $types
     */
    public function updateHoliday(User $user, int $calendarId, string $name, string $color, string $region, string $locale, array $types): HolidayChanges
    {
        $holiday = $this->holiday($user, $calendarId);
        $this->update($user, $calendarId, $name, $color, $this->instance($this->owned($user, $calendarId))->description, false, false);

        try {
            return app(HolidayCalendarService::class)->update($holiday, $region, $locale, $types);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }

    /**
     * @param  list<int>  $bookIds
     */
    public function createBirthday(User $user, string $name, string $color, array $bookIds): BirthdayCalendar
    {
        $uri = $this->uri($user, $name, 'birthdays');

        try {
            return app(BirthdayCalendarService::class)->create($user, $uri, $name, $color, $bookIds);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }

    /**
     * New address books, and the name and color, of the user's own birthday
     * calendar; the events follow.
     *
     * @param  list<int>  $bookIds
     */
    public function updateBirthday(User $user, int $calendarId, string $name, string $color, array $bookIds): BirthdayChanges
    {
        $birthday = $this->birthday($user, $calendarId);
        $this->update($user, $calendarId, $name, $color, $this->instance($this->owned($user, $calendarId))->description, false, false);

        try {
            return app(BirthdayCalendarService::class)->setBooks($birthday, $user, $bookIds);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }

    public function refreshBirthday(User $user, int $calendarId): BirthdayChanges
    {
        return app(BirthdayCalendarService::class)->refresh($this->birthday($user, $calendarId));
    }

    /**
     * The settings of the user's own birthday calendar.
     */
    public function birthday(User $user, int $calendarId): BirthdayCalendar
    {
        $ref = $this->owned($user, $calendarId);

        return BirthdayCalendar::query()->where('calendar_id', $ref->id)->first() ?? throw new NotFound;
    }

    public function refreshHoliday(User $user, int $calendarId): HolidayChanges
    {
        return app(HolidayCalendarService::class)->refresh($this->holiday($user, $calendarId));
    }

    /**
     * A calendar that copies the feed at $url (docs/apps/calendar.md,
     * External calendars). The feed is fetched before anything is created.
     */
    public function createExternal(User $user, string $name, string $color, string $url, int $minutes): ExternalCalendar
    {
        $uri = $this->uri($user, $name, 'external');

        try {
            return app(ExternalCalendarService::class)->create($user, $uri, $name, $color, $url, $minutes);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }

    /**
     * A new address (fetched first: a feed that fails changes nothing), a
     * new interval, and the name and color of the user's own external
     * calendar.
     */
    public function updateExternal(User $user, int $calendarId, string $name, string $color, string $url, int $minutes): ?ExternalChanges
    {
        $external = $this->external($user, $calendarId);

        try {
            $changes = app(ExternalCalendarService::class)->update($external, $url, $minutes);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }

        $this->update($user, $calendarId, $name, $color, $this->instance($this->owned($user, $calendarId))->description, false, false);

        return $changes;
    }

    public function refreshExternal(User $user, int $calendarId): ExternalChanges
    {
        try {
            return app(ExternalCalendarService::class)->refresh($this->external($user, $calendarId), true);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }

    /**
     * The feed of the user's own external calendar.
     */
    public function external(User $user, int $calendarId): ExternalCalendar
    {
        $ref = $this->owned($user, $calendarId);

        return ExternalCalendar::query()->where('calendar_id', $ref->id)->first() ?? throw new NotFound;
    }

    /**
     * The holiday settings of the user's own holiday calendar.
     */
    public function holiday(User $user, int $calendarId): HolidayCalendar
    {
        $ref = $this->owned($user, $calendarId);

        return HolidayCalendar::query()->where('calendar_id', $ref->id)->first() ?? throw new NotFound;
    }

    /**
     * A calendar URI from the name: lower-case ASCII words joined by dashes
     * (Cyrillic is transliterated), at most 60 characters, else the prefix;
     * "-2", "-3", ... when the user's calendar home already has it.
     */
    public function uri(User $user, string $name, string $prefix = 'calendar'): string
    {
        $slug = substr(trim(Str::slug(Str::ascii($name)), '-'), 0, 60);
        $slug = rtrim($slug, '-');
        $base = preg_match(CollectionService::SLUG_PATTERN, $slug) === 1 ? $slug : $prefix;
        $candidate = $base;

        for ($i = 2; $this->service->calendarUriTaken($user, $candidate); $i++) {
            $candidate = $base.'-'.$i;
        }

        return $candidate;
    }

    private function owned(User $user, int $calendarId): CollectionRef
    {
        $ref = $this->collections->find($user, CollectionRef::CALENDAR, $calendarId);

        if (! $ref->isOwner()) {
            throw new NotFound;
        }

        return $ref;
    }

    private function instance(CollectionRef $ref): CalendarInstance
    {
        return CalendarInstance::query()->find($ref->instanceId) ?? throw new NotFound;
    }

    private function byUri(User $user, string $uri): CollectionRef
    {
        foreach ($this->collections->calendars($user) as $ref) {
            if ($ref->isOwner() && $ref->uri === $uri) {
                return $ref;
            }
        }

        throw new NotFound;
    }

    /**
     * CollectionService's refusals as the portal's InvalidItem.
     */
    private function call(callable $write): void
    {
        try {
            $write();
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }
}
