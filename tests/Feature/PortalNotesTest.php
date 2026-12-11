<?php

namespace Tests\Feature;

use App\Filament\Portal\Notes;
use App\Models\ItemIndex;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\Portal\PortalNotes;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 57: notes in the portal.
 */
class PortalNotesTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const LIST = '/dav/calendars/ada/journal/';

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
        app(CollectionService::class)->createCalendar($this->ada, 'journal', 'Journal', null, '#10B981', false, true);
        $this->actingAs($this->ada);
    }

    public function test_a_note_made_in_the_portal_reaches_a_client_as_jtx_board_stores_it(): void
    {
        Livewire::test(Notes::class)
            ->callAction(TestAction::make('createNote')->table(), data: ['title' => 'Ideas', 'text' => "First line\nSecond line", 'date' => null, 'list' => $this->calendarId($this->ada, 'journal')])
            ->assertHasNoActionErrors()
            ->assertNotified('Note created');

        $uri = (string) DB::table('item_index')->where('title', 'Ideas')->value('uri');
        $body = $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('BEGIN:VJOURNAL', $body);
        $this->assertStringContainsString('SUMMARY:Ideas', $body);
        $this->assertStringContainsString('DESCRIPTION:First line\nSecond line', $body);
        $this->assertStringContainsString('STATUS:FINAL', $body);
        // No date: jtx Board lists it as a note, not a journal entry.
        $this->assertStringNotContainsString('DTSTART', $body);

        Livewire::test(Notes::class)
            ->callAction(TestAction::make('createNote')->table(), data: ['title' => 'Diary', 'text' => 'Rain', 'date' => '2026-11-03', 'list' => $this->calendarId($this->ada, 'journal')])
            ->assertHasNoActionErrors();
        $uri = (string) DB::table('item_index')->where('title', 'Diary')->value('uri');
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20261103', $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token)));

        // A note from a client is listed, newest date first, undated ones after.
        $this->putDav(self::LIST.'jtx.ics', $this->ada, $this->token, $this->journal('jtx', 'Trip', "DTSTART;VALUE=DATE:20261101\r\n"))->assertCreated();
        $html = Livewire::test(Notes::class)->assertSee(['Ideas', 'Diary', 'Trip'])->html();
        $this->assertTrue(strpos($html, 'Diary') < strpos($html, 'Trip') && strpos($html, 'Trip') < strpos($html, 'Ideas'));
    }

    public function test_edit_keeps_what_the_portal_does_not_edit_and_delete_removes_it(): void
    {
        $this->putDav(self::LIST.'n.ics', $this->ada, $this->token, $this->journal('n', 'Meeting', "DTSTART;TZID=Europe/Berlin:20261102T143000\r\nDESCRIPTION:Notes\r\nCATEGORIES:Work\r\nATTACH:https://example.com/a.pdf\r\nX-JTX-COLOR:#ff0000\r\n", true))->assertCreated();
        $key = $this->recordKey('n.ics');

        // The table of the same page renders the saved change without a reload.
        $page = Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($key))
            ->assertSchemaStateSet(['title' => 'Meeting', 'text' => 'Notes', 'date' => '2026-11-02'])
            ->fillForm(['title' => 'Team meeting', 'text' => 'Agreed', 'date' => '2026-11-05'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Note saved')
            ->assertSee('Team meeting');

        $body = $this->body($this->dav('GET', self::LIST.'n.ics', 'ada', $this->token));
        $this->assertStringContainsString('SUMMARY:Team meeting', $body);
        $this->assertStringContainsString('DESCRIPTION:Agreed', $body);
        // A new date keeps the time of day and the time zone.
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20261105T143000', $body);
        $this->assertStringContainsString('CATEGORIES:Work', $body);
        $this->assertStringContainsString('ATTACH:https://example.com/a.pdf', $body);
        $this->assertStringContainsString('X-JTX-COLOR:#ff0000', $body);
        $this->assertStringContainsString('BEGIN:VTIMEZONE', $body);

        // The delete goes through the same page: the table drops the note at once.
        $page->callAction(TestAction::make('deleteNote')->table($key))
            ->assertNotified('Note deleted')
            ->assertDontSee('Team meeting');
        $this->dav('GET', self::LIST.'n.ics', 'ada', $this->token)->assertNotFound();
    }

    public function test_read_only_notes_open_read_only_and_recurring_ones_open_to_edit_and_search_and_filter(): void
    {
        $bob = $this->portalUser('bob');
        app(CollectionService::class)->createCalendar($bob, 'log', 'Bob log', null, '#3366CC', false, true);
        $this->putDav('/dav/calendars/bob/log/b.ics', $bob, $this->token($bob), $this->journal('b', 'Bob entry'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ, 'log');
        $this->putDav(self::LIST.'r.ics', $this->ada, $this->token, $this->journal('r', 'Weekly log', "DTSTART;VALUE=DATE:20261102\r\nRRULE:FREQ=WEEKLY\r\n"))->assertCreated();
        $this->putDav(self::LIST.'m.ics', $this->ada, $this->token, $this->journal('m', 'Shopping', "DESCRIPTION:apples and pears\r\n"))->assertCreated();

        $page = Livewire::test(Notes::class)->assertSee(['Bob entry', 'Weekly log', 'Recurring', 'Shopping']);
        $page->assertActionHidden(TestAction::make('editNote')->table($this->recordKey('b.ics')))
            ->assertActionHidden(TestAction::make('deleteNote')->table($this->recordKey('b.ics')))
            ->assertActionVisible(TestAction::make('viewNote')->table($this->recordKey('b.ics')))
            ->assertActionVisible(TestAction::make('editNote')->table($this->recordKey('r.ics')))
            ->assertActionVisible(TestAction::make('deleteNote')->table($this->recordKey('r.ics')))
            ->assertActionHidden(TestAction::make('viewNote')->table($this->recordKey('r.ics')));

        $page->mountAction(TestAction::make('viewNote')->table($this->recordKey('b.ics')))
            ->assertSchemaStateSet(['title' => 'Bob entry']);

        Livewire::test(Notes::class)->searchTable('pears')->assertSee('Shopping')->assertDontSee('Bob entry');
        Livewire::test(Notes::class)->filterTable('list', (string) $this->calendarId($bob, 'log'))->assertSee('Bob entry')->assertDontSee('Shopping');
    }

    public function test_another_users_note_is_not_listed_and_notes_off_hides_the_app(): void
    {
        $cleo = $this->portalUser('cleo');
        app(CollectionService::class)->createCalendar($cleo, 'journal', 'Cleo', null, '#3366CC', false, true);
        $this->putDav('/dav/calendars/cleo/journal/s.ics', $cleo, $this->token($cleo), $this->journal('s', 'Cleo secret'))->assertCreated();
        $this->putDav(self::LIST.'mine.ics', $this->ada, $this->token, $this->journal('mine', 'Mine'))->assertCreated();
        $cleoKey = (string) DB::table('item_index')->where('uri', 's.ics')->value('id');

        $page = Livewire::test(Notes::class)->assertSee('Mine')->assertDontSee('Cleo secret');
        $this->assertNull($page->instance()->getTableRecord($cleoKey));

        $this->get('/notes')->assertOk();
        app(SettingsService::class)->save(['notes' => false]);
        $this->get('/notes')->assertNotFound();
    }

    public function test_a_view_reads_at_most_max_items_notes_keeping_the_newest(): void
    {
        $calendar = $this->calendarId($this->ada, 'journal');
        $row = static fn (string $uri, string $title, ?string $date): array => ['calendar_id' => $calendar, 'uri' => $uri, 'kind' => ItemIndex::NOTE, 'title' => $title, 'search_text' => mb_strtolower($title), 'starts_at' => $date, 'etag' => 'e', 'indexer_version' => 1];

        foreach (array_chunk(range(1, PortalNotes::MAX_ITEMS - 1), 100) as $chunk) {
            DB::table('item_index')->insert(array_map(static fn (int $i): array => $row("n$i.ics", 'Filler', '2026-10-01 00:00:00'), $chunk));
        }

        DB::table('item_index')->insert([$row('new.ics', 'Newest one', '2026-11-03 00:00:00'), $row('none.ics', 'Undated one', null)]);

        $rows = app(PortalNotes::class)->rows($this->ada);
        $this->assertCount(PortalNotes::MAX_ITEMS, $rows);
        $this->assertSame('Newest one', $rows[0]['title']);
        $this->assertNotContains('Undated one', array_column($rows, 'title'));

        Livewire::test(Notes::class)->assertSee('Only the first 5,000 notes are shown.');
        Livewire::test(Notes::class)->searchTable('Undated')->assertSee('Undated one')->assertDontSee('Only the first');
    }

    public function test_a_note_does_not_list_or_delete_a_task_that_points_at_it(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'both', 'Both', null, '#3366CC', true, true);
        $list = '/dav/calendars/ada/both/';
        $this->putDav($list.'n.ics', $this->ada, $this->token, $this->journal('note', 'Shopping'))->assertCreated();
        $task = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VTODO\r\nUID:buy\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Buy milk\r\nRELATED-TO;RELTYPE=PARENT:note\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
        $this->putDav($list.'c.ics', $this->ada, $this->token, $task)->assertCreated();

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('createNote')->table())
            ->assertDontSee('Subtasks')
            ->assertDontSee('Add subtask');

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($this->recordKey('n.ics')))
            ->assertSchemaStateSet(['title' => 'Shopping'])
            ->assertDontSee('Subtasks')
            ->assertDontSee('Add subtask')
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Note saved');

        Livewire::test(Notes::class)
            ->callAction(TestAction::make('deleteNote')->table($this->recordKey('n.ics')))
            ->assertNotified('Note deleted');

        $this->dav('GET', $list.'n.ics', 'ada', $this->token)->assertNotFound();
        $left = $this->body($this->dav('GET', $list.'c.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Buy milk', $left);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:note', $left);
    }

    private function journal(string $uid, string $summary, string $extra = '', bool $berlin = false): string
    {
        $zone = $berlin ? "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nBEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n" : '';

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\n{$zone}BEGIN:VJOURNAL\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\n{$extra}END:VJOURNAL\r\nEND:VCALENDAR\r\n";
    }

    private function recordKey(string $uri): string
    {
        return (string) DB::table('item_index')->where('uri', $uri)->value('id');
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
