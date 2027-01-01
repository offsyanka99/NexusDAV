<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\CalendarInstance;
use App\Models\ExternalCalendar;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\External\ExternalCalendarService;
use App\Services\External\FeedEvents;
use App\Services\External\FeedFailed;
use App\Services\External\FeedResponse;
use App\Services\External\FeedTransport;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\PortalCalendars;
use App\Services\Portal\PortalCollections;
use App\Services\Push\PushEndpoint;
use App\Services\Push\PushResolver;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\ExternalCalendarsRefreshTask;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * External calendars (docs/apps/calendar.md): a read-only copy of a feed
 * published elsewhere, fetched only from public https addresses.
 */
class ExternalCalendarTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const URL = 'https://calendar.example.com/team.ics?token=s3cret-feed-token';

    private User $ada;

    private string $adaToken;

    /**
     * @var object{responses: array<string, list<FeedResponse>>, requests: list<array{url: string, address: string, headers: array<string, string>}>}&FeedTransport
     */
    private object $feeds;

    /**
     * @var list<string>
     */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00', 'UTC'));
        config(['nexusdav.features.external_calendars' => true]);
        $this->ada = $this->user('ada');
        $this->adaToken = $this->token($this->ada);

        $this->app->instance(PushResolver::class, new class implements PushResolver
        {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'calendar.example.com' => ['93.184.216.34'],
                    'cdn.example.com', 'push.example.net' => ['93.184.216.35'],
                    'intranet.example.com' => ['10.0.0.5'],
                    'mixed.example.com' => ['93.184.216.36', '127.0.0.1'],
                    default => [],
                };
            }
        });

        $this->feeds = new class implements FeedTransport
        {
            /**
             * @var array<string, list<FeedResponse>>
             */
            public array $responses = [];

            /**
             * @var list<array{url: string, address: string, headers: array<string, string>}>
             */
            public array $requests = [];

            public function get(PushEndpoint $endpoint, string $url, array $headers): FeedResponse
            {
                $this->requests[] = ['url' => $url, 'address' => $endpoint->address, 'headers' => $headers];
                $queue = $this->responses[$url] ?? [];

                if ($queue === []) {
                    throw new FeedFailed(FeedFailed::UNREACHABLE);
                }

                return count($queue) > 1 ? array_shift($this->responses[$url]) : $queue[0];
            }
        };
        $this->app->instance(FeedTransport::class, $this->feeds);

        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    public function test_the_setting_is_off_by_default_and_registered(): void
    {
        $definitions = SettingsService::definitions();
        $this->assertSame('NEXUSDAV_EXTERNAL_CALENDARS', $definitions['external_calendars']['env']);
        $this->assertSame('10 * * * *', (new ExternalCalendarsRefreshTask)->defaultSchedule());

        config(['nexusdav.features.external_calendars' => false]);
        $this->assertFalse(ExternalCalendarService::enabled());

        try {
            $this->create();
            $this->fail('The switch should refuse a new external calendar.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('External calendars are turned off on this server.', $exception->getMessage());
        }

        $this->assertSame([], $this->feeds->requests);
        $this->assertSame(['refreshed' => 0, 'failed' => 0], app(ExternalCalendarService::class)->refreshDue());

        config(['nexusdav.features.external_calendars' => true, 'nexusdav.features.caldav' => false]);
        $this->assertFalse(ExternalCalendarService::enabled());
    }

    public function test_it_copies_the_events_of_the_feed(): void
    {
        $zone = "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            ."BEGIN:VTIMEZONE\r\nTZID:Unused/Zone\r\nBEGIN:STANDARD\r\nDTSTART:19700101T000000\r\nTZOFFSETFROM:+0000\r\nTZOFFSETTO:+0000\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";
        $this->serve(self::URL, $this->feed([
            $this->vevent('standup', 'Standup', 'DTSTART;TZID=Europe/Berlin:20261201T100000', "RRULE:FREQ=DAILY\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT5M\r\nEND:VALARM\r\n"),
            $this->vevent('standup', 'Late standup', 'DTSTART;TZID=Europe/Berlin:20261202T110000', "RECURRENCE-ID;TZID=Europe/Berlin:20261202T100000\r\n"),
            $this->vevent('standup', 'Duplicate', 'DTSTART;TZID=Europe/Berlin:20261202T120000', "RECURRENCE-ID;TZID=Europe/Berlin:20261202T100000\r\n"),
            $this->vevent('party', 'Party'),
            "BEGIN:VEVENT\r\nDTSTAMP:20261110T120000Z\r\nDTSTART:20261224T180000Z\r\nSUMMARY:No uid\r\nEND:VEVENT\r\n",
            "BEGIN:VEVENT\r\nUID:nostart\r\nDTSTAMP:20261110T120000Z\r\nSUMMARY:No start\r\nEND:VEVENT\r\n",
            "BEGIN:VTODO\r\nUID:todo\r\nDTSTAMP:20261110T120000Z\r\nSUMMARY:Task\r\nEND:VTODO\r\n",
        ], $zone));

        $external = app(ExternalCalendarService::class)->create($this->ada, 'team', 'Team', '#0D9488', 'webcal://calendar.example.com/team.ics?token=s3cret-feed-token', 60);

        $this->assertSame(self::URL, $external->url);
        $this->assertSame(60, $external->refresh_minutes);
        $this->assertSame('"v1"', $external->etag);
        $this->assertNull($external->last_error);
        $this->assertTrue($external->next_refresh_at?->eq(now()->addHour()));
        $this->assertStringNotContainsString('s3cret', (string) DB::table('external_calendars')->value('url'));
        $this->assertSame('VEVENT', DB::table('calendars')->where('id', $external->calendar_id)->value('components'));
        $this->assertSame([['url' => self::URL, 'address' => '93.184.216.34', 'headers' => ['Accept' => 'text/calendar, */*;q=0.5']]], $this->feeds->requests);

        $this->assertCount(3, $this->uris($external));
        $standup = $this->object($external, 'standup');
        $this->assertStringContainsString('PRODID:-//NexusDAV//External calendar//EN', $standup);
        $this->assertStringContainsString('SUMMARY:Late standup', $standup);
        $this->assertStringNotContainsString('Duplicate', $standup);
        $this->assertStringNotContainsString('VALARM', $standup);
        $this->assertStringContainsString('TZID:Europe/Berlin', $standup);
        $this->assertStringNotContainsString('Unused/Zone', $standup);
        $this->assertStringNotContainsString('VTODO', implode('', $this->objects($external)));
        $this->assertStringNotContainsString('No start', implode('', $this->objects($external)));
        $this->assertStringContainsString('SUMMARY:No uid', implode('', $this->objects($external)));

        $ref = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $external->calendar_id);
        $this->assertTrue($ref->external);
        $this->assertContains(CollectionRef::REASON_EXTERNAL, $ref->readOnlyReasons);
        $this->assertNotContains(self::URL, $this->logged);
        $this->assertStringNotContainsString('s3cret', implode("\n", $this->logged));
    }

    public function test_a_refresh_adds_changes_and_removes_events_and_sends_push(): void
    {
        config(['nexusdav.features.push' => true, 'app.url' => 'https://dav.example.org']);
        $this->fakeDelivery();
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A'), $this->vevent('b', 'B')]));
        $external = $this->create();
        $path = '/dav/calendars/ada/team/';
        $subscription = $this->subscribe($path, 'ada', $this->adaToken);
        $before = $this->syncToken($path, $this->ada, $this->adaToken);
        Queue::fake();

        $this->travel(2)->minutes();
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A changed'), $this->vevent('c', 'C')]), '"v2"');
        $changes = app(ExternalCalendarService::class)->refresh($external);

        $this->assertSame([1, 1, 1, false], [$changes->added, $changes->changed, $changes->removed, $changes->notModified]);
        $this->assertEqualsCanonicalizing([FeedEvents::uri('a'), FeedEvents::uri('c')], $this->uris($external));
        $this->assertStringContainsString('SUMMARY:A changed', $this->object($external, 'a'));
        $this->assertSame('"v2"', $external->etag);
        $this->assertSame(['If-None-Match' => '"v1"'], array_intersect_key($this->feeds->requests[1]['headers'], ['If-None-Match' => true]));
        $this->assertPushQueued($subscription->topic);
        $after = $this->syncToken($path, $this->ada, $this->adaToken);
        $this->assertNotSame($before, $after);
        $this->assertEqualsCanonicalizing([FeedEvents::uri('a'), FeedEvents::uri('b'), FeedEvents::uri('c')], $this->syncedSince($path, $this->ada, $this->adaToken, $before));

        // Only DTSTAMP moved: nothing is written.
        $this->serve(self::URL, str_replace('DTSTAMP:20261110T120000Z', 'DTSTAMP:20261111T080000Z', $this->feed([$this->vevent('a', 'A changed'), $this->vevent('c', 'C')])), '"v3"');
        $this->assertTrue(app(ExternalCalendarService::class)->refresh($external)->none());
        $this->assertSame($after, $this->syncToken($path, $this->ada, $this->adaToken));

        // Not modified: nothing is written, the next refresh is planned.
        $this->travel(2)->hours();
        $this->serve(self::URL, new FeedResponse(304));
        $changes = app(ExternalCalendarService::class)->refresh($external);
        $this->assertTrue($changes->notModified);
        $this->assertSame($after, $this->syncToken($path, $this->ada, $this->adaToken));
        $this->assertTrue($external->last_success_at?->eq(now()));
        $this->assertTrue($external->next_refresh_at?->eq(now()->addMinutes(360)));
    }

    public function test_a_failed_fetch_keeps_the_copy_and_backs_off(): void
    {
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        $external = $this->create();
        $token = DB::table('calendars')->where('id', $external->calendar_id)->value('synctoken');

        $this->travel(7)->hours();
        $this->serve(self::URL, new FeedResponse(500, 'Internal error with '.self::URL));
        $this->assertFeedFails(fn () => app(ExternalCalendarService::class)->refresh($external), 'status 500');

        $external->refresh();
        $this->assertSame('status 500', $external->last_error);
        $this->assertSame(1, $external->failures);
        $this->assertTrue($external->next_refresh_at?->eq(now()->addMinutes(360)));
        $this->assertSame([FeedEvents::uri('a')], $this->uris($external));
        $this->assertSame($token, DB::table('calendars')->where('id', $external->calendar_id)->value('synctoken'));

        // It keeps failing: it waits longer, at most a day.
        foreach ([2 => 360, 3 => 360, 4 => 480, 5 => 960, 6 => 1440, 7 => 1440] as $failures => $minutes) {
            $this->assertFeedFails(fn () => app(ExternalCalendarService::class)->refresh($external), 'status 500');
            $this->assertSame($failures, $external->failures);
            $this->assertTrue($external->next_refresh_at?->eq(now()->addMinutes($minutes)), "After {$failures} failures");
        }

        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        app(ExternalCalendarService::class)->refresh($external);
        $this->assertSame([0, null], [$external->failures, $external->last_error]);
    }

    public function test_the_guard_refuses_addresses_that_are_not_public_https(): void
    {
        $cases = [
            'http://calendar.example.com/a.ics' => FeedFailed::NOT_HTTPS,
            'ftp://calendar.example.com/a.ics' => FeedFailed::NOT_HTTPS,
            'https://user:pass@calendar.example.com/a.ics' => FeedFailed::NOT_HTTPS,
            'https://intranet.example.com/a.ics' => FeedFailed::PRIVATE_NETWORK,
            'https://mixed.example.com/a.ics' => FeedFailed::PRIVATE_NETWORK,
            'https://127.0.0.1/a.ics' => FeedFailed::PRIVATE_NETWORK,
            'https://[::1]/a.ics' => FeedFailed::PRIVATE_NETWORK,
            'https://169.254.169.254/latest/meta-data' => FeedFailed::PRIVATE_NETWORK,
            'https://nowhere.example.com/a.ics' => FeedFailed::UNRESOLVED,
            'https://bad_host!/a.ics' => FeedFailed::INVALID_HOST,
            'https://calendar.example.com/a b.ics' => FeedFailed::NOT_HTTPS,
            'https://calendar.example.com/'.str_repeat('a', 2048) => FeedFailed::NOT_HTTPS,
        ];

        foreach ($cases as $url => $reason) {
            $this->assertFeedFails(fn () => $this->create($url), $reason, $url);
        }

        $this->assertSame([], $this->feeds->requests);
        $this->assertSame(0, ExternalCalendar::query()->count());
        $this->assertSame(0, CalendarInstance::query()->where('uri', 'team')->count());
    }

    public function test_redirects_are_checked_and_limited(): void
    {
        // A redirect to a public address is followed, relative to the current one.
        $this->serve('https://calendar.example.com/old.ics', new FeedResponse(301, location: 'https://cdn.example.com/feeds/team.ics'));
        $this->serve('https://cdn.example.com/feeds/team.ics', new FeedResponse(302, location: 'current.ics'));
        $this->serve('https://cdn.example.com/feeds/current.ics', $this->feed([$this->vevent('a', 'A')]));
        $external = $this->create('https://calendar.example.com/old.ics');
        $this->assertCount(1, $this->uris($external));
        $this->assertSame('93.184.216.35', $this->feeds->requests[2]['address']);
        $this->assertSame('https://calendar.example.com/old.ics', $external->url);

        // A redirect to a private address or to http is refused before it is fetched.
        $this->feeds->requests = [];
        $this->serve('https://calendar.example.com/private.ics', new FeedResponse(302, location: 'https://intranet.example.com/a.ics'));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/private.ics', 'private'), FeedFailed::PRIVATE_NETWORK);
        $this->serve('https://calendar.example.com/plain.ics', new FeedResponse(302, location: 'http://calendar.example.com/a.ics'));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/plain.ics', 'plain'), FeedFailed::NOT_HTTPS);
        $this->assertSame(['https://calendar.example.com/private.ics', 'https://calendar.example.com/plain.ics'], array_column($this->feeds->requests, 'url'));

        // A loop stops after MAX_REDIRECTS.
        $this->serve('https://calendar.example.com/loop.ics', new FeedResponse(302, location: '/loop.ics'));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/loop.ics', 'loop'), FeedFailed::TOO_MANY_REDIRECTS);
    }

    public function test_a_feed_that_is_too_large_or_not_a_calendar_is_refused(): void
    {
        $this->serve('https://calendar.example.com/big.ics', new FeedResponse(200, 'BEGIN:VCALENDAR', truncated: true));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/big.ics'), FeedFailed::TOO_LARGE);

        $this->serve('https://calendar.example.com/page.html', new FeedResponse(200, '<html><body>Login</body></html>'));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/page.html'), FeedFailed::NOT_CALENDAR);

        $this->serve('https://calendar.example.com/card.vcf', new FeedResponse(200, "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:A\r\nEND:VCARD\r\n"));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/card.vcf'), FeedFailed::NOT_CALENDAR);

        $this->serve('https://calendar.example.com/gone.ics', new FeedResponse(404));
        $this->assertFeedFails(fn () => $this->create('https://calendar.example.com/gone.ics'), 'status 404');

        $this->assertSame(0, ExternalCalendar::query()->count());
        $this->assertSame(0, CalendarInstance::query()->where('uri', 'team')->count());
    }

    public function test_clients_and_sharees_cannot_change_it(): void
    {
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        $external = $this->create();
        $path = '/dav/calendars/ada/team/';
        $uri = FeedEvents::uri('a');

        $this->putDav($path.'new.ics', $this->ada, $this->adaToken, $this->event('new'))->assertForbidden();
        $this->putDav($path.$uri, $this->ada, $this->adaToken, $this->event('a', 'Mine'))->assertForbidden();
        $this->dav('DELETE', $path.$uri, 'ada', $this->adaToken)->assertForbidden();
        $this->dav('GET', $path.$uri, 'ada', $this->adaToken)->assertOk();

        $bob = $this->user('bob');
        $instance = CalendarInstance::query()->where('calendarid', $external->calendar_id)->where('access', CalendarInstance::OWNER)->firstOrFail();

        try {
            app(SharingService::class)->share($instance, $bob, SharingService::READ_WRITE);
            $this->fail('A read-write share should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('An external calendar can only be shared read only.', $exception->getMessage());
        }

        $share = app(SharingService::class)->share($instance, $bob, SharingService::READ);
        $this->dav('GET', '/dav/calendars/bob/'.$share->uri.'/'.$uri, 'bob', $this->token($bob))->assertOk();

        // Bob cannot reach Ada's feed through the portal.
        $this->expectException(NotFound::class);
        app(PortalCalendars::class)->external($bob, $external->calendar_id);
    }

    public function test_deleting_the_calendar_removes_the_feed(): void
    {
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        $this->create();

        $this->dav('DELETE', '/dav/calendars/ada/team/', 'ada', $this->adaToken)->assertNoContent();

        $this->assertSame(0, ExternalCalendar::query()->count());
    }

    public function test_the_scheduled_task_refreshes_only_due_calendars(): void
    {
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        $due = $this->create();
        $this->serve('https://calendar.example.com/weekly.ics', $this->feed([$this->vevent('w', 'W')]));
        $weekly = app(ExternalCalendarService::class)->create($this->ada, 'weekly', 'Weekly', '#0D9488', 'https://calendar.example.com/weekly.ics', 10080);
        $this->serve('https://calendar.example.com/broken.ics', $this->feed([$this->vevent('b', 'B')]));
        $broken = app(ExternalCalendarService::class)->create($this->ada, 'broken', 'Broken', '#0D9488', 'https://calendar.example.com/broken.ics', 60);
        $this->feeds->requests = [];

        $this->travel(7)->hours();
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A'), $this->vevent('a2', 'A2')]));
        $this->serve('https://calendar.example.com/broken.ics', new FeedResponse(503));

        $run = app(ScheduledTaskRunner::class)->runNow(new ExternalCalendarsRefreshTask, ScheduledTaskRun::TRIGGER_SCHEDULED);

        $this->assertSame('warning', $run->status);
        $this->assertSame('1 calendar refreshed, 1 failed.', $run->summaryText());
        $this->assertEqualsCanonicalizing([self::URL, 'https://calendar.example.com/broken.ics'], array_column($this->feeds->requests, 'url'));
        $this->assertCount(2, $this->uris($due->refresh()));
        $this->assertSame('status 503', $broken->refresh()->last_error);
        $this->assertNull($weekly->refresh()->last_error);
        $this->assertStringContainsString('"reason":"status 503"', implode("\n", $this->logged));
        $this->assertStringNotContainsString('example.com', implode("\n", $this->logged));
    }

    public function test_a_manual_refresh_waits_a_minute(): void
    {
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        $external = $this->create();

        try {
            app(PortalCalendars::class)->refreshExternal($this->ada, $external->calendar_id);
            $this->fail('A refresh right after the last should be refused.');
        } catch (InvalidItem $exception) {
            $this->assertSame('It was refreshed less than a minute ago. Try again shortly.', $exception->getMessage());
        }

        $this->travel(61)->seconds();
        $this->assertTrue(app(PortalCalendars::class)->refreshExternal($this->ada, $external->calendar_id)->none());
    }

    public function test_a_changed_address_is_fetched_before_it_is_kept(): void
    {
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A')]));
        $external = $this->create();

        $this->assertFeedFails(fn () => app(ExternalCalendarService::class)->update($external, 'https://intranet.example.com/a.ics', 60), FeedFailed::PRIVATE_NETWORK);
        $this->assertSame(self::URL, $external->refresh()->url);

        $this->serve('https://cdn.example.com/b.ics', $this->feed([$this->vevent('b', 'B')]));
        $changes = app(ExternalCalendarService::class)->update($external, 'https://cdn.example.com/b.ics', 1440);
        $this->assertSame([1, 0, 1], [$changes?->added, $changes?->changed, $changes?->removed]);
        $this->assertSame(['https://cdn.example.com/b.ics', 1440], [$external->url, $external->refresh_minutes]);

        // The same address: only the interval changes, nothing is fetched.
        $requests = count($this->feeds->requests);
        $this->assertNull(app(ExternalCalendarService::class)->update($external, 'https://cdn.example.com/b.ics', 60));
        $this->assertSame(60, $external->refresh()->refresh_minutes);
        $this->assertCount($requests, $this->feeds->requests);

        $this->expectException(InvalidArgumentException::class);
        app(ExternalCalendarService::class)->update($external, 'https://cdn.example.com/b.ics', 5);
    }

    public function test_the_portal_adds_edits_and_refreshes_it(): void
    {
        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['portal' => true, 'external_calendars' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->actingAs($this->ada);
        $this->serve(self::URL, $this->feed([$this->vevent('a', 'A'), $this->vevent('b', 'B')]));

        Livewire::test(Calendar::class)
            ->mountAction('addExternalCalendar')
            ->assertSchemaStateSet(['minutes' => ExternalCalendarService::DEFAULT_MINUTES])
            ->fillForm(['name' => 'Team', 'url' => 'webcal://calendar.example.com/team.ics?token=s3cret-feed-token'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Created with 2 events')
            ->assertSee('External calendar: read only');

        $external = ExternalCalendar::query()->firstOrFail();
        $arguments = ['calendar' => $external->calendar_id];
        $this->assertSame(self::URL, $external->url);

        // A refresh within a minute is refused; later it runs.
        Livewire::test(Calendar::class)
            ->callAction('refreshExternal', arguments: $arguments)
            ->assertNotified('This could not be saved.');
        $this->assertCount(1, $this->feeds->requests);

        $this->travel(2)->minutes();
        Livewire::test(Calendar::class)
            ->callAction('refreshExternal', arguments: $arguments)
            ->assertNotified('Calendar refreshed');

        // A failing address is shown and nothing changes.
        Livewire::test(Calendar::class)
            ->mountAction('editCalendar', $arguments)
            ->assertSchemaStateSet(['url' => self::URL, 'minutes' => 360, 'name' => 'Team'])
            ->fillForm(['name' => 'Renamed', 'url' => 'https://intranet.example.com/a.ics'])
            ->callMountedAction()
            ->assertNotified('The feed could not be fetched');
        $this->assertSame('Team', DB::table('calendarinstances')->where('calendarid', $external->calendar_id)->value('displayname'));
        $this->assertSame(self::URL, $external->refresh()->url);

        Livewire::test(Calendar::class)
            ->mountAction('editCalendar', $arguments)
            ->fillForm(['name' => 'Renamed', 'minutes' => 1440])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame('Renamed', DB::table('calendarinstances')->where('calendarid', $external->calendar_id)->value('displayname'));
        $this->assertSame(1440, $external->refresh()->refresh_minutes);

        // Switched off: no new calendar and no refresh; the copy stays.
        app(SettingsService::class)->save(['external_calendars' => false]);
        Livewire::test(Calendar::class)
            ->assertActionHidden('addExternalCalendar')
            ->assertDontSee('webcal');
        $this->assertSame(2, DB::table('calendarobjects')->where('calendarid', $external->calendar_id)->count());
        $this->assertStringNotContainsString('s3cret', implode("\n", $this->logged));
    }

    private function create(string $url = self::URL, string $uri = 'team'): ExternalCalendar
    {
        return app(ExternalCalendarService::class)->create($this->ada, $uri, 'Team', '#0D9488', $url, ExternalCalendarService::DEFAULT_MINUTES);
    }

    private function serve(string $url, FeedResponse|string $response, string $etag = '"v1"'): void
    {
        $this->feeds->responses[$url] = [is_string($response) ? new FeedResponse(200, $response, $etag) : $response];
    }

    private function assertFeedFails(callable $call, string $reason, string $message = ''): void
    {
        try {
            $call();
            $this->fail('The feed should fail with '.$reason.'. '.$message);
        } catch (FeedFailed $failed) {
            $this->assertSame($reason, $failed->reason, $message);
        }
    }

    /**
     * @param  list<string>  $events
     */
    private function feed(array $events, string $zones = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//Feed//EN\r\n".$zones.implode('', $events)."END:VCALENDAR\r\n";
    }

    private function vevent(string $uid, string $summary, string $start = 'DTSTART:20261201T100000Z', string $extra = ''): string
    {
        return "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20261110T120000Z\r\n{$start}\r\nDURATION:PT1H\r\nSUMMARY:{$summary}\r\n{$extra}END:VEVENT\r\n";
    }

    /**
     * @return list<string>
     */
    private function uris(ExternalCalendar $external): array
    {
        return DB::table('calendarobjects')->where('calendarid', $external->calendar_id)->orderBy('uri')->pluck('uri')->map(static fn (mixed $uri): string => (string) $uri)->all();
    }

    /**
     * @return list<string>
     */
    private function objects(ExternalCalendar $external): array
    {
        return DB::table('calendarobjects')->where('calendarid', $external->calendar_id)->pluck('calendardata')
            ->map(static fn (mixed $data): string => is_resource($data) ? (string) stream_get_contents($data) : (string) $data)->all();
    }

    private function object(ExternalCalendar $external, string $uid): string
    {
        $data = DB::table('calendarobjects')->where('calendarid', $external->calendar_id)->where('uri', FeedEvents::uri($uid))->value('calendardata');

        return is_resource($data) ? (string) stream_get_contents($data) : (string) $data;
    }
}
