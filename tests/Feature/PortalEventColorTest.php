<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Services\Portal\RecurringSeries;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 90: an event's own COLOR, and the calendar color when it has none.
 */
class PortalEventColorTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const CALENDAR = '/dav/calendars/ada/default/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00', 'UTC'));

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_set_change_and_clear_a_color_and_the_grid_uses_it(): void
    {
        $calendar = $this->calendarId($this->ada);

        Livewire::test(Calendar::class)
            ->mountAction('createEvent')
            ->assertSchemaStateSet(['use_calendar_color' => true])
            ->assertMountedActionModalSee('Use the calendar color');

        Livewire::test(Calendar::class)
            ->callAction('createEvent', data: [
                'title' => 'Painted', 'all_day' => false, 'start' => '2026-11-04 10:00:00', 'end' => '2026-11-04 11:00:00',
                'calendar' => $calendar, 'use_calendar_color' => false, 'use_calendar_color_initial' => true,
                'color' => '#E11D48', 'color_initial' => '',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Event created');

        $uri = (string) DB::table('calendarobjects')->where('calendarid', $calendar)->value('uri');
        $body = $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('COLOR:#E11D48', $body);

        $page = Livewire::test(Calendar::class)
            ->assertSeeHtml('background-color: #E11D48')
            ->assertSeeHtml('background-color: #1A73E8')
            ->call('setView', 'month')
            ->assertSeeHtml('background-color: #E11D48');

        $page->mountAction('viewEvent', ['calendar' => $calendar, 'uri' => $uri])
            ->assertSeeHtml('background-color: #E11D48')
            ->assertSeeHtml('background-color: #1A73E8');

        $arguments = ['calendar' => $calendar, 'uri' => $uri];
        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->assertMountedActionModalSee('Use the calendar color')
            ->assertSchemaStateSet(['use_calendar_color' => false, 'color' => '#E11D48'])
            ->fillForm(['color' => '#112233'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('COLOR:#112233', $body);
        $this->assertStringNotContainsString('COLOR:#E11D48', $body);

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->fillForm(['use_calendar_color' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringNotContainsString('COLOR:', $body);
        Livewire::test(Calendar::class)->assertDontSeeHtml('background-color: #112233');
    }

    public function test_an_unchanged_color_survives_an_edit_and_a_move(): void
    {
        $event = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Client//EN\r\nBEGIN:VEVENT\r\nUID:kept\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261104T100000Z\r\nDTEND:20261104T110000Z\r\nSUMMARY:Kept\r\nCOLOR:#aa00bb\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'kept.ics', $this->ada, $this->token, $event)->assertCreated();
        $arguments = ['calendar' => $this->calendarId($this->ada), 'uri' => 'kept.ics'];

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->assertSchemaStateSet(['color' => '#AA00BB', 'use_calendar_color' => false])
            ->fillForm(['title' => 'Kept renamed'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.'kept.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Kept renamed', $body);
        $this->assertStringContainsString('COLOR:#aa00bb', $body);

        $etag = (string) $this->dav('GET', self::CALENDAR.'kept.ics', 'ada', $this->token)->headers->get('ETag');
        Livewire::test(Calendar::class)
            ->callAction('moveEvent', arguments: [...$arguments, 'etag' => $etag, 'days' => 1])
            ->assertNotified('Event saved');

        $body = $this->body($this->dav('GET', self::CALENDAR.'kept.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('DTSTART:20261105T100000Z', $body);
        $this->assertStringContainsString('COLOR:#aa00bb', $body);

        $alpha = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Client//EN\r\nBEGIN:VEVENT\r\nUID:alpha\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261104T120000Z\r\nDTEND:20261104T130000Z\r\nSUMMARY:Alpha\r\nCOLOR:#112233AA\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'alpha.ics', $this->ada, $this->token, $alpha)->assertCreated();
        $alphaArguments = ['calendar' => $arguments['calendar'], 'uri' => 'alpha.ics'];

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $alphaArguments)
            ->assertSchemaStateSet(['color' => '#112233', 'use_calendar_color' => false])
            ->fillForm(['title' => 'Alpha renamed'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.'alpha.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Alpha renamed', $body);
        $this->assertStringContainsString('COLOR:#112233AA', $body);

        $named = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Client//EN\r\nBEGIN:VEVENT\r\nUID:named\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261104T140000Z\r\nDTEND:20261104T150000Z\r\nSUMMARY:Named\r\nCOLOR:lime\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'named.ics', $this->ada, $this->token, $named)->assertCreated();

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', ['calendar' => $arguments['calendar'], 'uri' => 'named.ics'])
            ->assertSchemaStateSet(['color' => '#1A73E8', 'color_initial' => '#1A73E8', 'use_calendar_color' => false])
            ->fillForm(['title' => 'Named renamed'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.'named.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Named renamed', $body);
        $this->assertStringContainsString('COLOR:lime', $body);
    }

    public function test_a_series_round_trips_color_and_one_occurrence_keeps_its_own(): void
    {
        $series = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Client//EN\r\nBEGIN:VEVENT\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20261102T100000Z\r\nDTEND:20261102T110000Z\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Weekly\r\nCOLOR:#aa00bb\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::CALENDAR.'weekly.ics', $this->ada, $this->token, $series)->assertCreated();
        $arguments = ['calendar' => $this->calendarId($this->ada), 'uri' => 'weekly.ics', 'recurrence' => '20261109T100000Z'];

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->assertMountedActionModalSee('Use the calendar color')
            ->fillForm(['scope' => RecurringSeries::ALL, 'title' => 'Weekly renamed'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.'weekly.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Weekly renamed', $body);
        $this->assertStringContainsString('COLOR:#aa00bb', $body);
        $this->assertStringNotContainsString('RECURRENCE-ID', $body);

        Livewire::test(Calendar::class)
            ->mountAction('editEvent', $arguments)
            ->fillForm(['scope' => RecurringSeries::ONE, 'use_calendar_color' => false, 'color' => '#E11D48'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::CALENDAR.'weekly.ics', 'ada', $this->token)->assertOk());
        $this->assertSame(2, preg_match_all('/BEGIN:VEVENT.*?END:VEVENT/s', $body, $events));
        $master = '';
        $override = '';

        foreach ($events[0] as $event) {
            if (str_contains($event, 'RECURRENCE-ID')) {
                $override = $event;
            } else {
                $master = $event;
            }
        }

        $this->assertStringContainsString('COLOR:#aa00bb', $master);
        $this->assertStringNotContainsString('COLOR:#E11D48', $master);
        $this->assertStringContainsString('COLOR:#E11D48', $override);
        $this->assertStringContainsString('RECURRENCE-ID:20261109T100000Z', $override);

        Livewire::test(Calendar::class)
            ->call('setView', 'month')
            ->assertSeeHtml('background-color: #E11D48')
            ->assertSeeHtml('background-color: #aa00bb')
            ->assertSeeHtml('background-color: #1A73E8');
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}
