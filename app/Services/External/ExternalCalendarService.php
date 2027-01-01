<?php

namespace App\Services\External;

use App\Models\CalendarInstance;
use App\Models\ExternalCalendar;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Dav\DavWriteLock;
use App\Services\Dav\GeneratedCalendar;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Creates external calendars and keeps their events a copy of the feed
 * (docs/apps/calendar.md, External calendars).
 *
 * An external calendar is a normal calendar of its owner, with events only,
 * that clients can read but not change (CalendarNode), like a holiday
 * calendar. The feed is fetched first, outside any transaction; the events
 * are then written through the calendar backend in one transaction under
 * the calendar's write lock, so the sync token moves once per changed event
 * and WebDAV-Push is sent. A failed fetch keeps the last copy, stores a
 * fixed reason and tries again later, less often while it keeps failing.
 */
final class ExternalCalendarService
{
    /**
     * Minutes between refreshes a user can choose.
     */
    public const INTERVALS = [60, 360, 1440, 10080];

    public const DEFAULT_MINUTES = 360;

    /**
     * A failing feed is tried again at least this often.
     */
    public const MAX_RETRY_MINUTES = 1440;

    /**
     * Seconds between two refreshes a user asks for.
     */
    public const MANUAL_PAUSE_SECONDS = 60;

    public function __construct(
        private FeedFetcher $fetcher,
        private FeedEvents $events,
        private CollectionService $collections,
    ) {}

    public static function enabled(): bool
    {
        return filter_var(config('nexusdav.features.external_calendars', false), FILTER_VALIDATE_BOOLEAN)
            && filter_var(config('nexusdav.features.caldav', true), FILTER_VALIDATE_BOOLEAN);
    }

    public function create(User $user, string $uri, string $displayName, string $color, string $url, int $minutes = self::DEFAULT_MINUTES): ExternalCalendar
    {
        $this->assertEnabled();
        $url = FeedFetcher::normalize($url);
        $minutes = $this->minutes($minutes);
        $response = $this->fetcher->fetch($url) ?? throw FeedFailed::status(304);
        $wanted = $this->events->objects($response->body);

        return DB::transaction(function () use ($user, $uri, $displayName, $color, $url, $minutes, $response, $wanted): ExternalCalendar {
            $this->collections->createCalendar($user, $uri, $displayName, null, $color, false, false);

            $instance = CalendarInstance::query()
                ->where('principaluri', $user->principal_uri)
                ->where('uri', trim($uri))
                ->where('access', CalendarInstance::OWNER)
                ->firstOrFail();

            DavWriteLock::lockCalendar((int) $instance->calendarid);
            $external = new ExternalCalendar(['calendar_id' => (int) $instance->calendarid, 'url' => $url, 'refresh_minutes' => $minutes]);
            $this->succeeded($external, $response);
            GeneratedCalendar::sync((int) $instance->calendarid, (int) $instance->getKey(), $wanted, self::same(...));

            return $external;
        });
    }

    /**
     * A new address, fetched before it is kept, or a new interval.
     */
    public function update(ExternalCalendar $external, string $url, int $minutes): ?ExternalChanges
    {
        $url = FeedFetcher::normalize($url);
        $minutes = $this->minutes($minutes);

        if ($url === $this->address($external)) {
            $external->refresh_minutes = $minutes;
            $external->next_refresh_at = ($external->last_success_at ?? now())->copy()->addMinutes($minutes);
            $this->save($external);

            return null;
        }

        $this->assertEnabled();
        $response = $this->fetcher->fetch($url) ?? throw FeedFailed::status(304);
        $wanted = $this->events->objects($response->body);

        return $this->locked($external, function (ExternalCalendar $row, CalendarInstance $instance) use ($url, $minutes, $response, $wanted): ExternalChanges {
            $row->url = $url;
            $row->refresh_minutes = $minutes;

            return $this->write($row, $instance, $response, $wanted);
        });
    }

    /**
     * Fetches the feed again. A user's refresh waits MANUAL_PAUSE_SECONDS
     * after the last attempt.
     */
    public function refresh(ExternalCalendar $external, bool $manual = false): ExternalChanges
    {
        $this->assertEnabled();

        if ($manual && $external->last_attempt_at !== null && $external->last_attempt_at->gt(now()->subSeconds(self::MANUAL_PAUSE_SECONDS))) {
            throw new InvalidArgumentException('It was refreshed less than a minute ago. Try again shortly.');
        }

        try {
            $url = $this->address($external) ?? throw new FeedFailed(FeedFailed::UNREADABLE_ADDRESS);
            $response = $this->fetcher->fetch($url, $external->etag, $external->last_modified);
            $wanted = $response === null ? null : $this->events->objects($response->body);
        } catch (FeedFailed $failed) {
            $this->failed($external, $failed->reason);

            throw $failed;
        }

        return $this->locked($external, fn (ExternalCalendar $row, CalendarInstance $instance): ExternalChanges => $this->write($row, $instance, $response, $wanted));
    }

    /**
     * Refreshes the external calendars that are due, oldest first, until
     * $seconds have passed; the rest wait for the next run. A calendar that
     * fails is logged by id and reason, and the others go on.
     *
     * @return array{refreshed: int, failed: int}
     */
    public function refreshDue(int $seconds = 480): array
    {
        $counts = ['refreshed' => 0, 'failed' => 0];

        if (! self::enabled()) {
            return $counts;
        }

        $started = microtime(true);
        $due = ExternalCalendar::query()
            ->where(fn ($query) => $query->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()))
            ->orderBy('next_refresh_at')->orderBy('id')
            ->pluck('id');

        foreach ($due as $id) {
            if (microtime(true) - $started > $seconds) {
                break;
            }

            $external = ExternalCalendar::query()->find($id);

            if (! $external instanceof ExternalCalendar) {
                continue;
            }

            try {
                $this->refresh($external);
                $counts['refreshed']++;
            } catch (FeedFailed $failed) {
                $counts['failed']++;
                Log::warning('An external calendar could not be refreshed', ['calendar_id' => $external->calendar_id, 'reason' => $failed->reason]);
            } catch (Throwable $exception) {
                $counts['failed']++;
                Log::error('An external calendar could not be refreshed', ['calendar_id' => $external->calendar_id, 'exception' => $exception::class]);
            }
        }

        return $counts;
    }

    /**
     * The stored address, or null when APP_KEY changed and it cannot be read.
     */
    public function address(ExternalCalendar $external): ?string
    {
        try {
            $url = $external->getAttribute('url');
        } catch (DecryptException) {
            return null;
        }

        return is_string($url) ? $url : null;
    }

    /**
     * Two texts of one event are the same when only DTSTAMP differs: many
     * feeds set it to the time of the request.
     */
    public static function same(string $stored, string $wanted): bool
    {
        $strip = static fn (string $data): string => (string) preg_replace('/^DTSTAMP[:;][^\r\n]*\r?\n/m', '', $data);

        return $strip($stored) === $strip($wanted);
    }

    /**
     * @param  array<string, string>|null  $wanted  null: not modified
     */
    private function write(ExternalCalendar $row, CalendarInstance $instance, ?FeedResponse $response, ?array $wanted): ExternalChanges
    {
        $changes = new ExternalChanges(0, 0, 0, true);

        if ($wanted !== null) {
            [$added, $changed, $removed] = GeneratedCalendar::sync((int) $instance->calendarid, (int) $instance->getKey(), $wanted, self::same(...));
            $changes = new ExternalChanges($added, $changed, $removed);
        }

        $this->succeeded($row, $response);

        return $changes;
    }

    private function succeeded(ExternalCalendar $row, ?FeedResponse $response): void
    {
        if ($response !== null) {
            $row->etag = $response->etag;
            $row->last_modified = $response->lastModified;
        }

        $row->last_attempt_at = now();
        $row->last_success_at = now();
        $row->last_error = null;
        $row->failures = 0;
        $row->next_refresh_at = now()->addMinutes($row->refresh_minutes ?? self::DEFAULT_MINUTES);
        $this->save($row);
    }

    private function failed(ExternalCalendar $external, string $reason): void
    {
        $failures = $external->failures + 1;
        $interval = $external->refresh_minutes ?? self::DEFAULT_MINUTES;
        $wait = min(max($interval, 60 * 2 ** min($failures - 1, 10)), self::MAX_RETRY_MINUTES);

        ExternalCalendar::query()->whereKey($external->getKey())->update([
            'last_attempt_at' => now(),
            'last_error' => $reason,
            'failures' => $failures,
            'next_refresh_at' => now()->addMinutes($wait),
        ]);

        $external->refresh();
    }

    /**
     * @param  callable(ExternalCalendar, CalendarInstance): ExternalChanges  $change
     */
    private function locked(ExternalCalendar $external, callable $change): ExternalChanges
    {
        return DB::transaction(function () use ($external, $change): ExternalChanges {
            DavWriteLock::lockCalendar($external->calendar_id);

            $row = ExternalCalendar::query()->lockForUpdate()->find($external->getKey());
            $instance = $row?->ownerInstance();

            if (! $row instanceof ExternalCalendar || ! $instance instanceof CalendarInstance) {
                throw new InvalidArgumentException('That collection no longer exists.');
            }

            $changes = $change($row, $instance);
            $external->setRawAttributes($row->getAttributes(), true);

            return $changes;
        });
    }

    private function minutes(int $minutes): int
    {
        if (! in_array($minutes, self::INTERVALS, true)) {
            throw new InvalidArgumentException('Choose how often the calendar is refreshed.');
        }

        return $minutes;
    }

    private function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new InvalidArgumentException('External calendars are turned off on this server.');
        }
    }

    private function save(ExternalCalendar $row): void
    {
        if (! $row->save()) {
            throw new RuntimeException('The external calendar could not be saved.');
        }
    }
}
