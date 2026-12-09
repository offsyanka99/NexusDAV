<?php

namespace Tests\Feature;

use App\Filament\Portal\Calendar;
use App\Models\User;
use App\Services\Dav\CalendarBackend;
use App\Services\Dav\TooManyCandidates;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 124: a calendar-query loads at most CalendarBackend::MAX_CANDIDATES
 * objects (507 above), and an expanded report covers at most ten years
 * (403 above).
 */
class CalendarQueryLimitTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const CALENDAR = '/dav/calendars/ada/default/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = $this->user('ada');
        $this->token = $this->token($this->ada);
    }

    public function test_a_query_over_too_many_candidates_answers_507_and_one_within_the_limit_answers(): void
    {
        $this->events(CalendarBackend::MAX_CANDIDATES + 1);
        $reasons = [];
        Log::listen(function (MessageLogged $event) use (&$reasons): void {
            if ($event->message === 'Request' && ($event->context['status'] ?? null) === 507) {
                $reasons[] = $event->context['reason'] ?? null;
            }
        });

        $refused = $this->report('<c:time-range start="20260601T000000Z" end="20260602T000000Z"/>');
        $refused->assertStatus(507);
        $body = $this->body($refused);
        $this->assertStringContainsString('number-of-matches-within-limits', $body);
        $this->assertStringContainsString(TooManyCandidates::MESSAGE, $body);
        $this->assertSame([TooManyCandidates::MESSAGE], $reasons);

        // Without a time range every event is a candidate.
        $this->report()->assertStatus(507);

        // The stored occurrences leave none of them in another range.
        $this->assertStringNotContainsString('.ics', $this->body($this->report('<c:time-range start="20270101T000000Z" end="20270102T000000Z"/>')->assertStatus(207)));

        // Sync and multiget read by name and are not limited.
        $this->assertCount(CalendarBackend::MAX_CANDIDATES + 1, $this->syncedSince(self::CALENDAR, $this->ada, $this->token, ''));
        $multiget = '<?xml version="1.0"?><c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/></d:prop>'
            .'<d:href>'.self::CALENDAR.'e1.ics</d:href><d:href>'.self::CALENDAR.'e2.ics</d:href></c:calendar-multiget>';
        $this->assertSame(2, substr_count($this->body($this->dav('REPORT', self::CALENDAR, 'ada', $this->token, ['Depth' => '1', 'Content-Type' => 'application/xml'], $multiget)->assertStatus(207)), '<d:getetag>'));

        // At the limit the query is answered.
        DB::table('calendarobjects')->where('uri', 'e0.ics')->delete();
        $this->assertSame(CalendarBackend::MAX_CANDIDATES, substr_count($this->body($this->report('<c:time-range start="20260601T000000Z" end="20260602T000000Z"/>')->assertStatus(207)), '<d:getetag>'));
    }

    public function test_an_expanded_range_over_ten_years_is_refused(): void
    {
        $this->putDav(self::CALENDAR.'daily.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:daily\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260101T090000Z\r\nDTEND:20260101T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Daily\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->assertCreated();

        $range = fn (string $end): string => '<c:time-range start="20260101T000000Z" end="'.$end.'"/>';
        $expand = fn (string $end): string => '<c:calendar-data><c:expand start="20260101T000000Z" end="'.$end.'"/></c:calendar-data>';

        $this->report($range('20360101T000001Z'), $expand('20360101T000001Z'))->assertForbidden();
        $answered = $this->body($this->report($range('20360101T000000Z'), $expand('20360101T000000Z'))->assertStatus(207));
        $this->assertSame(3, substr_count($answered, 'RECURRENCE-ID'));

        $multiget = fn (string $end): string => '<?xml version="1.0"?><c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop>'.$expand($end).'</d:prop>'
            .'<d:href>'.self::CALENDAR.'daily.ics</d:href></c:calendar-multiget>';
        $this->dav('REPORT', self::CALENDAR, 'ada', $this->token, ['Depth' => '1', 'Content-Type' => 'application/xml'], $multiget('20360101T000001Z'))->assertForbidden();
        $this->assertSame(3, substr_count($this->body($this->dav('REPORT', self::CALENDAR, 'ada', $this->token, ['Depth' => '1', 'Content-Type' => 'application/xml'], $multiget('20270101T000000Z'))->assertStatus(207)), 'RECURRENCE-ID'));
    }

    public function test_the_portal_shows_a_message_for_a_calendar_with_too_many_events(): void
    {
        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00', 'UTC'));
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->actingAs($this->ada);

        Livewire::test(Calendar::class)->assertDontSee('This period has too many events to show.');

        $this->events(CalendarBackend::MAX_CANDIDATES + 1);

        Livewire::test(Calendar::class)
            ->assertOk()
            ->assertSee('This period has too many events to show. Choose a shorter view.');
    }

    /**
     * Events on June 1, 2026, 10:00 to 11:00 UTC, written straight into the
     * table with their stored first and last occurrence.
     */
    private function events(int $count): void
    {
        $calendar = $this->calendarId($this->ada);
        $start = CarbonImmutable::parse('2026-06-01 10:00', 'UTC')->getTimestamp();
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $data = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:e$i\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260601T100000Z\r\nDTEND:20260601T110000Z\r\nSUMMARY:E $i\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            $rows[] = ['calendarid' => $calendar, 'uri' => "e$i.ics", 'calendardata' => $data, 'etag' => md5($data), 'size' => strlen($data), 'lastmodified' => time(), 'componenttype' => 'VEVENT', 'uid' => "e$i", 'firstoccurence' => $start, 'lastoccurence' => $start + 3600];

            if (count($rows) === 500) {
                DB::table('calendarobjects')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            DB::table('calendarobjects')->insert($rows);
        }
    }

    private function report(string $timeRange = '', string $data = ''): TestResponse
    {
        $report = '<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/>'.$data.'</d:prop>'
            .'<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'.$timeRange.'</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';

        return $this->dav('REPORT', self::CALENDAR, 'ada', $this->token, ['Depth' => '1', 'Content-Type' => 'application/xml'], $report);
    }
}
