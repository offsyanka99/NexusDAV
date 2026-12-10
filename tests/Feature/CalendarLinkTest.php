<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\CalendarLink;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\FactoryReset;
use App\Services\Portal\CalendarLinks;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\PortalCollections;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PDOException;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * Read-only calendar links: an owner publishes a calendar's events at a
 * secret /ical/ address that answers without a sign-in.
 */
class CalendarLinkTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const CALENDAR = '/dav/calendars/ada/default/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => [], 'app.url' => 'https://dav.example.org']);
        Cache::flush();
        app(SettingsService::class)->save(['portal' => true, 'tasks' => true, 'calendar_links' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_an_owner_creates_renews_and_turns_off_a_link(): void
    {
        $calendar = $this->calendarId($this->ada);
        $own = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $calendar);
        $this->assertContains('calendarLink', array_column(Livewire::test(Calendar::class)->instance()->calendarMenu($own), 'action'));

        $component = Livewire::test(Calendar::class)
            ->mountAction('calendarLink', ['calendar' => $calendar])
            ->assertMountedActionModalSee('This calendar has no link.')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $link = CalendarLink::query()->sole();
        $secret = $link->token;
        $url = (string) app(CalendarLinks::class)->url($link);

        // The dialog stays open and shows the new link.
        $component->assertActionMounted('calendarLink')->assertMountedActionModalSee([$url, 'New link']);
        $this->assertSame('https://dav.example.org/ical/'.$secret.'.ics', $url);
        $this->assertSame(hash('sha256', $secret), $link->token_hash);
        $this->assertStringNotContainsString($secret, (string) DB::table('calendar_links')->value('token'), 'The token is stored encrypted.');

        Livewire::test(Calendar::class)
            ->mountAction('calendarLink', ['calendar' => $calendar])
            ->assertMountedActionModalSee([$url, 'webcal://dav.example.org/ical/'.$secret.'.ics', 'Never']);
        $this->feed($secret)->assertOk();

        // A new link replaces the old one.
        Livewire::test(Calendar::class)->callAction('calendarLink', arguments: ['calendar' => $calendar, 'link' => 'new'])->assertHasNoActionErrors();
        $renewed = CalendarLink::query()->sole()->token;
        $this->assertNotSame($secret, $renewed);
        $this->feed($secret)->assertNotFound();
        $this->feed($renewed)->assertOk();

        Livewire::test(Calendar::class)->callAction('calendarLink', arguments: ['calendar' => $calendar, 'link' => 'off'])->assertNotified('Calendar link turned off');
        $this->assertSame(0, CalendarLink::query()->count());
        $this->feed($renewed)->assertNotFound();
    }

    public function test_only_the_owner_can_publish_a_calendar(): void
    {
        $bob = $this->user('bob');
        $cleo = $this->user('cleo');
        $this->shareCalendar($bob, $this->ada, SharingService::READ_WRITE);
        $bobs = $this->calendarId($bob);
        $shared = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $bobs);

        $this->assertNotContains('calendarLink', array_column(Livewire::test(Calendar::class)->instance()->calendarMenu($shared), 'action'));
        $this->assertRefused(NotFound::class, fn () => app(CalendarLinks::class)->create($this->ada, $bobs));
        $this->assertRefused(NotFound::class, fn () => app(CalendarLinks::class)->create($this->ada, $this->calendarId($cleo)));
        Livewire::test(Calendar::class)->callAction('calendarLink', arguments: ['calendar' => $bobs]);
        $this->assertSame(0, CalendarLink::query()->count());

        // Switched off, the menu has no link and the action does nothing.
        config(['nexusdav.features.calendar_links' => false]);
        $own = app(PortalCollections::class)->find($this->ada, CollectionRef::CALENDAR, $this->calendarId($this->ada));
        $this->assertNotContains('calendarLink', array_column(Livewire::test(Calendar::class)->instance()->calendarMenu($own), 'action'));
        Livewire::test(Calendar::class)->assertActionHidden('calendarLink');
        $this->assertSame(0, CalendarLink::query()->count());
    }

    public function test_the_feed_holds_the_events_once_with_each_time_zone_once_and_no_reminders(): void
    {
        $this->putDav(self::CALENDAR.'dst.ics', $this->ada, $this->token, $this->dstSeries())->assertCreated();
        $this->putDav(self::CALENDAR.'alarm.ics', $this->ada, $this->token, $this->alarmEvent())->assertCreated();
        $this->putDav(self::CALENDAR.'t.ics', $this->ada, $this->token, $this->task('t', 'Shop'))->assertCreated();
        DB::table('calendarinstances')->where('calendarid', $this->calendarId($this->ada))->update(['displayname' => 'Work, home; and more']);
        $secret = app(CalendarLinks::class)->create($this->ada, $this->calendarId($this->ada))->token;

        $response = $this->feed($secret)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
        $body = $response->streamedContent();

        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $body);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $body);
        $this->assertStringContainsString("X-WR-CALNAME:Work\\, home\\; and more\r\n", $body);
        $this->assertStringContainsString("REFRESH-INTERVAL;VALUE=DURATION:PT1H\r\n", $body);
        $this->assertSame(1, substr_count($body, 'BEGIN:VTIMEZONE'));
        $this->assertSame(3, substr_count($body, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('SUMMARY:Stand-up (moved)', $body);
        $this->assertStringContainsString('SUMMARY:Meeting', $body);
        $this->assertStringNotContainsString('VALARM', $body);
        $this->assertStringNotContainsString('VTODO', $body);
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertNotNull(CalendarLink::query()->sole()->last_used_at);

        // Unchanged: 304. A change gives a new ETag.
        $etag = (string) $response->headers->get('ETag');
        $this->feed($secret, ['If-None-Match' => $etag])->assertStatus(304)->assertContent('');
        $this->feed($secret, ['If-None-Match' => 'W/'.$etag])->assertStatus(304);
        $this->putDav(self::CALENDAR.'e.ics', $this->ada, $this->token, $this->event('e', 'Lunch'))->assertCreated();
        $changed = $this->feed($secret, ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
        $this->assertStringContainsString('SUMMARY:Lunch', $changed->streamedContent());
    }

    public function test_a_link_answers_404_when_it_should_not_answer_and_the_token_is_never_logged(): void
    {
        $lines = [];
        Log::listen(function (MessageLogged $event) use (&$lines): void {
            $lines[] = [$event->message, $event->context];
        });
        $secret = app(CalendarLinks::class)->create($this->ada, $this->calendarId($this->ada))->token;
        $this->feed($secret)->assertOk();

        config(['nexusdav.features.calendar_links' => false]);
        $this->feed($secret)->assertNotFound();
        config(['nexusdav.features.calendar_links' => true, 'nexusdav.features.caldav' => false]);
        $this->feed($secret)->assertNotFound();
        config(['nexusdav.features.caldav' => true]);
        $this->ada->forceFill(['is_active' => false])->save();
        $this->feed($secret)->assertNotFound();
        $this->ada->forceFill(['is_active' => true])->save();
        $this->feed($secret)->assertOk();

        $this->assertNotEmpty(array_filter($lines, fn (array $line): bool => $line[0] === 'Request' && $line[1]['path'] === '/ical/(…)'));
        $this->assertStringNotContainsString($secret, (string) json_encode($lines));
        $this->assertStringNotContainsString(hash('sha256', $secret), (string) json_encode($lines));

        // Deleting the calendar deletes its link.
        $this->dav('DELETE', self::CALENDAR, 'ada', $this->token)->assertNoContent();
        $this->assertSame(0, CalendarLink::query()->count());
        $this->feed($secret)->assertNotFound();
        $this->assertContains('calendar_links', FactoryReset::RESET_TABLES);
    }

    public function test_a_busy_database_while_noting_the_use_does_not_fail_the_feed(): void
    {
        $secret = app(CalendarLinks::class)->create($this->ada, $this->calendarId($this->ada))->token;
        $busy = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$busy): void {
            if ($busy && str_starts_with(strtolower($query), 'update') && str_contains($query, 'calendar_links')) {
                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
            }
        });

        try {
            $response = $this->feed($secret)->assertOk();
            $this->assertStringContainsString('BEGIN:VCALENDAR', $response->streamedContent());
            $this->assertNull(CalendarLink::query()->sole()->last_used_at);
        } finally {
            $busy = false;
        }
    }

    public function test_unknown_tokens_are_throttled(): void
    {
        config(['nexusdav.rate_limit.max_attempts' => 3]);
        $secret = app(CalendarLinks::class)->create($this->ada, $this->calendarId($this->ada))->token;

        for ($i = 0; $i < 3; $i++) {
            $this->feed(str_repeat('a', 48))->assertNotFound();
        }

        $this->feed(str_repeat('a', 48))->assertStatus(429)->assertHeader('Retry-After');
        $this->feed($secret)->assertStatus(429);
        $this->get('/ical/short.ics')->assertNotFound();
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function feed(string $token, array $headers = []): TestResponse
    {
        return $this->withHeaders($headers)->get('/ical/'.$token.'.ics');
    }

    private function alarmEvent(): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\n"
            ."BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\n"
            ."BEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n"
            ."BEGIN:VEVENT\r\nUID:alarm\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=Europe/Berlin:20260601T090000\r\nDTEND;TZID=Europe/Berlin:20260601T100000\r\nSUMMARY:Meeting\r\n"
            ."BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Soon\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }
}
