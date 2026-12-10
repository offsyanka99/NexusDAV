<?php

namespace Tests\Feature;

use App\Filament\Portal\Tasks;
use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\Cards\OverdueTasksCard;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\Portal\PortalTasks;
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
 * PR 56: tasks and subtasks in the portal.
 */
class PortalTasksTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const LIST = '/dav/calendars/ada/todo/';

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
        app(CollectionService::class)->createCalendar($this->ada, 'todo', 'To do', null, '#10B981', true, false);
        $this->actingAs($this->ada);
    }

    public function test_a_subtask_made_in_the_portal_is_a_subtask_in_a_client_and_the_other_way_round(): void
    {
        $this->putDav(self::LIST.'parent.ics', $this->ada, $this->token, $this->todo('parent', 'Move house'))->assertCreated();
        $parent = $this->recordKey('parent.ics');

        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('addSubtask')->table($parent), data: ['title' => 'Pack books', 'has_time' => false, 'due_date' => '2026-11-10'])
            ->assertHasNoActionErrors()
            ->assertNotified('Subtask created');

        $uri = (string) DB::table('item_index')->where('title', 'Pack books')->value('uri');
        $body = $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:parent', $body);
        $this->assertStringContainsString('DUE;VALUE=DATE:20261110', $body);
        $this->assertStringContainsString('STATUS:NEEDS-ACTION', $body);

        // jtx Board writes RELATED-TO with RELTYPE=PARENT; some apps leave RELTYPE out (PARENT is the default).
        $this->putDav(self::LIST.'jtx.ics', $this->ada, $this->token, $this->todo('jtx', 'Label boxes', "RELATED-TO;RELTYPE=PARENT:parent\r\n"))->assertCreated();
        $this->putDav(self::LIST.'plain.ics', $this->ada, $this->token, $this->todo('plain', 'Call movers', "RELATED-TO:jtx\r\n"))->assertCreated();
        $this->putDav(self::LIST.'other.ics', $this->ada, $this->token, $this->todo('other', 'Water plants'))->assertCreated();

        $html = Livewire::test(Tasks::class)->html();
        $this->assertMatchesRegularExpression('/Move house.*↳.*Call movers|Move house.*↳.*Label boxes/s', $html);
        // Subtasks with a due date come first under their parent, then the rest by title.
        $order = $this->titles($html, ['Move house', 'Label boxes', 'Call movers', 'Pack books', 'Water plants']);
        $this->assertSame(['Move house', 'Pack books', 'Label boxes', 'Call movers', 'Water plants'], $order);
        $this->assertSame(1, substr_count($this->rowOf($html, 'Label boxes'), '↳'));
        $this->assertStringContainsString('width:1.5rem', $this->rowOf($html, 'Call movers'), 'A subtask of a subtask is one level deeper.');
    }

    public function test_create_edit_complete_and_reopen_reach_a_client_and_the_filters(): void
    {
        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('createTask')->table(), data: ['title' => 'File taxes', 'has_time' => true, 'due' => '2026-11-20 17:00:00', 'description' => 'Forms', 'list' => $this->calendarId($this->ada, 'todo')])
            ->assertHasNoActionErrors()
            ->assertNotified('Task created');

        $uri = (string) DB::table('item_index')->where('title', 'File taxes')->value('uri');
        $body = $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('BEGIN:VTODO', $body);
        $this->assertStringContainsString('DUE:20261120T170000Z', $body);
        $key = $this->recordKey($uri);

        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($key))
            ->assertSchemaStateSet(['title' => 'File taxes', 'has_time' => true, 'due' => '2026-11-20 17:00', 'description' => 'Forms'])
            ->fillForm(['title' => 'File taxes now', 'has_time' => false, 'due_date' => '2026-11-15'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task saved');

        $this->assertStringContainsString('DUE;VALUE=DATE:20261115', $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token)));

        Livewire::test(Tasks::class)->callAction(TestAction::make('toggleComplete')->table($key))->assertNotified('Task completed');
        $body = $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token));
        $this->assertStringContainsString('STATUS:COMPLETED', $body);
        $this->assertStringContainsString('PERCENT-COMPLETE:100', $body);
        $this->assertStringContainsString('COMPLETED:20261104T090000Z', $body);

        // Completed tasks are hidden until shown; the list filter narrows.
        $this->putDav('/dav/calendars/ada/default/home.ics', $this->ada, $this->token, $this->todo('home', 'Home chore'))->assertCreated();
        Livewire::test(Tasks::class)
            ->assertDontSee('File taxes now')
            ->assertSee('Home chore')
            ->filterTable('completed', true)
            ->assertSee('File taxes now')
            ->filterTable('list', (string) $this->calendarId($this->ada, 'todo'))
            ->assertDontSee('Home chore')
            ->callAction(TestAction::make('toggleComplete')->table($key))
            ->assertNotified('Task reopened');

        $body = $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token));
        $this->assertStringContainsString('STATUS:NEEDS-ACTION', $body);
        $this->assertStringNotContainsString('COMPLETED:', $body);
        $this->assertStringNotContainsString('PERCENT-COMPLETE', $body);
    }

    public function test_overdue_in_the_users_time_zone(): void
    {
        $this->ada->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        // Now is 18:00 on 4 November in Tokyo.
        $this->putDav(self::LIST.'a.ics', $this->ada, $this->token, $this->todo('a', 'Due yesterday', "DUE;VALUE=DATE:20261103\r\n"))->assertCreated();
        $this->putDav(self::LIST.'b.ics', $this->ada, $this->token, $this->todo('b', 'Due today', "DUE;VALUE=DATE:20261104\r\n"))->assertCreated();
        $this->putDav(self::LIST.'c.ics', $this->ada, $this->token, $this->todo('c', 'Due an hour ago', "DUE:20261104T080000Z\r\n"))->assertCreated();
        $this->putDav(self::LIST.'d.ics', $this->ada, $this->token, $this->todo('d', 'Due tonight floating', "DUE:20261104T200000\r\n"))->assertCreated();
        $this->putDav(self::LIST.'e.ics', $this->ada, $this->token, $this->todo('e', 'Done late', "DUE;VALUE=DATE:20261101\r\nSTATUS:COMPLETED\r\n"))->assertCreated();

        $html = Livewire::test(Tasks::class)->html();

        foreach (['Due yesterday' => true, 'Due an hour ago' => true, 'Due today' => false, 'Due tonight floating' => false] as $title => $overdue) {
            $this->assertSame($overdue, str_contains($this->rowOf($html, $title), 'Overdue'), $title);
        }

        Livewire::test(OverdueTasksCard::class)
            ->assertSee(['Overdue tasks', 'Due yesterday', '1 day late', 'Due an hour ago', 'Earlier today', 'Nov 4, 2026 17:00'])
            ->assertDontSee(['Due today', 'Done late']);
    }

    public function test_deleting_a_task_deletes_its_subtasks_after_counting_them(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putDav(self::LIST.'c1.ics', $this->ada, $this->token, $this->todo('c1', 'Child', "RELATED-TO;RELTYPE=PARENT:p\r\n"))->assertCreated();
        $this->putDav(self::LIST.'g1.ics', $this->ada, $this->token, $this->todo('g1', 'Grandchild', "RELATED-TO;RELTYPE=PARENT:c1\r\n"))->assertCreated();
        $this->putDav(self::LIST.'x.ics', $this->ada, $this->token, $this->todo('x', 'Unrelated'))->assertCreated();

        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('deleteTask')->table($this->recordKey('p.ics')))
            ->assertMountedActionModalSee('The task and its 2 subtasks are deleted on every device.')
            ->callMountedAction()
            ->assertNotified('Task deleted');

        foreach (['p.ics', 'c1.ics', 'g1.ics'] as $uri) {
            $this->dav('GET', self::LIST.$uri, 'ada', $this->token)->assertNotFound();
        }

        $this->dav('GET', self::LIST.'x.ics', 'ada', $this->token)->assertOk();
    }

    public function test_recurring_tasks_are_edited_here_and_completed_in_a_task_app_and_read_only_lists_are_view_only(): void
    {
        $bob = $this->portalUser('bob');
        app(CollectionService::class)->createCalendar($bob, 'chores', 'Chores', null, '#3366CC', true, false);
        $this->putDav('/dav/calendars/bob/chores/b.ics', $bob, $this->token($bob), $this->todo('b', 'Bob chore'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ, 'chores');
        $this->putDav(self::LIST.'r.ics', $this->ada, $this->token, $this->todo('r', 'Weekly review', "DUE:20261106T100000Z\r\nRRULE:FREQ=WEEKLY\r\n"))->assertCreated();

        $page = Livewire::test(Tasks::class)->assertSee(['Bob chore', 'Weekly review', 'Recurring']);

        foreach (['toggleComplete', 'editTask', 'deleteTask', 'addSubtask'] as $action) {
            $page->assertActionHidden(TestAction::make($action)->table($this->recordKey('b.ics')));
        }

        $page->assertActionHidden(TestAction::make('toggleComplete')->table($this->recordKey('r.ics')));

        foreach (['editTask', 'deleteTask', 'addSubtask'] as $action) {
            $page->assertActionVisible(TestAction::make($action)->table($this->recordKey('r.ics')));
        }
    }

    public function test_another_users_task_is_not_listed_or_reached_and_tasks_off_hides_the_app(): void
    {
        $cleo = $this->portalUser('cleo');
        app(CollectionService::class)->createCalendar($cleo, 'todo', 'Cleo', null, '#3366CC', true, false);
        $this->putDav('/dav/calendars/cleo/todo/s.ics', $cleo, $this->token($cleo), $this->todo('s', 'Cleo secret'))->assertCreated();
        $this->putDav(self::LIST.'mine.ics', $this->ada, $this->token, $this->todo('mine', 'Mine'))->assertCreated();
        $cleoKey = (string) DB::table('item_index')->where('uri', 's.ics')->value('id');

        $page = Livewire::test(Tasks::class)->assertSee('Mine')->assertDontSee('Cleo secret');
        $this->assertNull($page->instance()->getTableRecord($cleoKey));
        $this->assertNotNull($page->instance()->getTableRecord($this->recordKey('mine.ics')));

        $this->get('/tasks')->assertOk();
        app(SettingsService::class)->save(['tasks' => false]);
        $this->get('/tasks')->assertNotFound();
    }

    public function test_the_columns_and_the_hidden_percent_complete_column(): void
    {
        $this->putDav(self::LIST.'half.ics', $this->ada, $this->token, $this->todo('half', 'Half done', "STATUS:IN-PROCESS\r\nPERCENT-COMPLETE:40\r\n"))->assertCreated();
        $this->putDav(self::LIST.'none.ics', $this->ada, $this->token, $this->todo('none', 'No percent'))->assertCreated();
        $this->putDav(self::LIST.'done.ics', $this->ada, $this->token, $this->todo('done', 'Finished', "STATUS:COMPLETED\r\n"))->assertCreated();

        $page = Livewire::test(Tasks::class);
        $table = $page->instance()->getTable();
        $this->assertSame(['title', 'due', 'percent', 'status', 'list'], array_keys($table->getColumns()));
        $this->assertTrue($table->getColumn('percent')->isToggledHiddenByDefault());
        $this->assertSame('Complete', (string) $table->getColumn('percent')->getLabel());
        $page->assertDontSee('40 %');

        // The column manager's state: the same list with the column switched on.
        $shown = Livewire::test(Tasks::class);
        $shown->set('tableColumns', array_map(static fn (array $column): array => $column['name'] === 'percent' ? [...$column, 'isToggled' => true] : $column, $shown->get('tableColumns')))->filterTable('completed', true);
        $html = $shown->html();
        $this->assertStringContainsString('40 %', $this->rowOf($html, 'Half done'));
        $this->assertStringNotContainsString('%', $this->rowOf($html, 'No percent'), 'An absent value is not shown as 0.');
        $this->assertStringContainsString('100 %', $this->rowOf($html, 'Finished'), 'A completed task is 100 %.');

        $this->assertSame(40, DB::table('item_index')->where('uri', 'half.ics')->value('percent_complete'));
        $this->assertNull(DB::table('item_index')->where('uri', 'none.ics')->value('percent_complete'));
    }

    public function test_a_view_reads_at_most_max_items_tasks_keeping_open_ones_with_the_earliest_due(): void
    {
        $calendar = $this->calendarId($this->ada, 'todo');
        $row = static fn (string $uri, string $title, ?string $due): array => ['calendar_id' => $calendar, 'uri' => $uri, 'kind' => ItemIndex::TASK, 'title' => $title, 'search_text' => mb_strtolower($title), 'due_at' => $due, 'etag' => 'e', 'indexer_version' => 1];

        foreach (array_chunk(range(1, PortalTasks::MAX_ITEMS - 1), 100) as $chunk) {
            DB::table('item_index')->insert(array_map(static fn (int $i): array => $row("t$i.ics", 'Filler', '2026-12-01 00:00:00'), $chunk));
        }

        DB::table('item_index')->insert([$row('late.ics', 'Overdue one', '2026-11-01 00:00:00'), $row('none.ics', 'Undated one', null)]);

        $rows = app(PortalTasks::class)->rows($this->ada);
        $this->assertCount(PortalTasks::MAX_ITEMS, $rows);
        $this->assertSame('Overdue one', $rows[0]['title']);
        $this->assertNotContains('Undated one', array_column($rows, 'title'));
        $this->assertSame(['Overdue one'], array_column(app(PortalTasks::class)->overdue($this->ada, 5), 'title'));

        Livewire::test(Tasks::class)->assertSee('Only the first 5,000 tasks are shown.');
        Livewire::test(Tasks::class)->searchTable('Undated')->assertSee('Undated one')->assertDontSee('Only the first');
    }

    private function todo(string $uid, string $summary, string $extra = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\n{$extra}END:VTODO\r\nEND:VCALENDAR\r\n";
    }

    private function recordKey(string $uri): string
    {
        return (string) DB::table('item_index')->where('uri', $uri)->value('id');
    }

    /**
     * @param  list<string>  $titles
     * @return list<string>
     */
    private function titles(string $html, array $titles): array
    {
        $positions = [];

        foreach ($titles as $title) {
            $positions[$title] = strpos($html, '>'.$title.'</span>');
        }

        asort($positions);

        return array_keys($positions);
    }

    /**
     * The table row that shows the title.
     */
    private function rowOf(string $html, string $title): string
    {
        $at = strpos($html, '>'.$title.'</span>');
        $this->assertNotFalse($at, $title.' is not listed.');
        $start = strrpos(substr($html, 0, $at), '<tr');
        $end = strpos($html, '</tr>', $at);

        return substr($html, (int) $start, (int) $end - (int) $start);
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
