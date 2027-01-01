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
use Filament\Notifications\Notification;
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

    public function test_a_click_on_a_task_opens_it_for_editing_or_read_only(): void
    {
        $bob = $this->portalUser('bob');
        app(CollectionService::class)->createCalendar($bob, 'chores', 'Chores', null, '#3366CC', true, false);
        $this->putDav('/dav/calendars/bob/chores/b.ics', $bob, $this->token($bob), $this->todo('b', 'Bob chore', "DESCRIPTION:Sweep\r\n"))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ, 'chores');
        $this->putDav(self::LIST.'mine.ics', $this->ada, $this->token, $this->todo('mine', 'Mine', "DESCRIPTION:Plan\r\n"))->assertCreated();

        $page = Livewire::test(Tasks::class);
        $table = $page->instance()->getTable();
        $this->assertSame('editTask', $table->getRecordAction($page->instance()->getTableRecord($this->recordKey('mine.ics'))));
        $this->assertSame('viewTask', $table->getRecordAction($page->instance()->getTableRecord($this->recordKey('b.ics'))));

        $page->assertActionHidden(TestAction::make('viewTask')->table($this->recordKey('mine.ics')))
            ->assertActionVisible(TestAction::make('viewTask')->table($this->recordKey('b.ics')))
            ->mountAction(TestAction::make('viewTask')->table($this->recordKey('b.ics')))
            ->assertSchemaStateSet(['title' => 'Bob chore', 'description' => 'Sweep']);

        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($this->recordKey('mine.ics')))
            ->assertSchemaStateSet(['title' => 'Mine', 'description' => 'Plan']);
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

    public function test_edit_lists_every_direct_subtask_including_completed_ones(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Shop'))->assertCreated();
        $this->putDav(self::LIST.'later.ics', $this->ada, $this->token, $this->todo('later', 'Later', "RELATED-TO;RELTYPE=PARENT:p\r\nX-APPLE-SORT-ORDER:5\r\n"))->assertCreated();
        $this->putDav(self::LIST.'done.ics', $this->ada, $this->token, $this->todo('done', 'Already', "RELATED-TO;RELTYPE=PARENT:p\r\nSTATUS:COMPLETED\r\nX-APPLE-SORT-ORDER:-1\r\n"))->assertCreated();

        Livewire::test(Tasks::class)->assertDontSee('Already')->assertSee('Later');

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->assertSame(['Already', 'Later'], $this->subtaskTitles($page));
        $done = [];

        foreach ($page->instance()->mountedActions[0]['data']['subtasks'] as $row) {
            $done[$row['title']] = (bool) $row['done'];
        }

        $this->assertSame(['Already' => true, 'Later' => false], $done);
        $html = $page->getMountedActionModalHtml();
        $this->assertStringContainsString('aria-label="Reopen &quot;Already&quot;"', $html);
        $this->assertStringContainsString('aria-label="Mark complete &quot;Later&quot;"', $html);
        $this->assertStringNotContainsString('type="checkbox"', $html);
        $this->assertSame(1, substr_count($html, 'fi-color-success'));
        $this->assertSame(1, substr_count($html, 'line-through'));
        $this->assertHeaderIconBeforeDelete($html);
    }

    public function test_due_sits_beside_due_at_a_time_and_a_subtask_title_is_required(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Shop'))->assertCreated();
        $this->putChild('c', 'Child');

        $create = Livewire::test(Tasks::class)->mountAction(TestAction::make('createTask')->table())->getMountedActionModalHtml();
        $this->assertMatchesRegularExpression('/class="[^"]*fi-sc-flex[^"]*fi-vertical-align-center[^"]*"/', $create);
        $this->assertStringNotContainsString('fi-dense', $create);
        $this->assertSame(1, substr_count($create, 'fi-sc-flex'));
        $this->assertSame(1, substr_count($create, 'nexusdav-due-field'));
        $this->assertMatchesRegularExpression('/class="[^"]*nexusdav-due-field[^"]*fi-fo-field-has-inline-label[^"]*"/', $create);
        $this->assertMatchesRegularExpression('/Due at a time.{0,4000}Due/s', $create);
        $this->assertStringContainsString('rows="4"', $create);
        $this->assertStringNotContainsString('rows="1"', $create);
        $this->assertStringNotContainsString('type="checkbox"', $create);

        $edit = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')))->getMountedActionModalHtml();
        $this->assertSame(2, substr_count($edit, 'fi-sc-flex'));
        $this->assertSame(2, substr_count($edit, 'nexusdav-due-field'));
        $this->assertStringContainsString('rows="1"', $edit);
        $this->assertStringContainsString('height: 2.25rem', $edit);
        $this->assertMatchesRegularExpression('/subtasks\.[^"]+\.title"[^>]*required="required"/', $edit);
        $this->assertStringContainsString('aria-label="Mark complete &quot;Child&quot;"', $edit);
        $this->assertStringContainsString('fi-color-success', $edit);
        $this->assertStringNotContainsString('type="checkbox"', $edit);
        $this->assertStringNotContainsString('line-through', $edit);
        $this->assertHeaderIconBeforeDelete($edit);
    }

    public function test_the_subtask_header_marks_complete_and_save_writes_it(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Shop'))->assertCreated();
        $this->putChild('c', 'Child');
        $parent = $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $item = $this->subtaskKey($page, 'Child');
        $before = $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token));
        $page->callAction(
            TestAction::make('toggleComplete')->schemaComponent('subtasks', 'mountedActionSchema0'),
            arguments: ['item' => $item],
        );

        $this->assertTrue((bool) $page->instance()->mountedActions[0]['data']['subtasks'][$item]['done']);
        $this->assertSame($before, $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));

        $page->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');
        $child = $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token));
        $this->assertStringContainsString('STATUS:COMPLETED', $child);
        $this->assertStringContainsString('PERCENT-COMPLETE:100', $child);
        $this->assertStringContainsString('COMPLETED:20261104T090000Z', $child);
        $this->assertSame($parent, $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $item = $this->subtaskKey($page, 'Child');
        $page->callAction(
            TestAction::make('toggleComplete')->schemaComponent('subtasks', 'mountedActionSchema0'),
            arguments: ['item' => $item],
        )->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');

        $reopened = $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token));
        $this->assertStringContainsString('STATUS:NEEDS-ACTION', $reopened);
        $this->assertStringNotContainsString('PERCENT-COMPLETE', $reopened);
        $this->assertStringNotContainsString('COMPLETED:', $reopened);
        $this->assertSame($parent, $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));
    }

    public function test_saving_a_subtask_changes_only_that_child(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Shop'))->assertCreated();
        $this->putDav(self::LIST.'pack.ics', $this->ada, $this->token, $this->todo('pack', 'Pack', "RELATED-TO;RELTYPE=PARENT:p\r\n"))->assertCreated();
        $this->putDav(self::LIST.'label.ics', $this->ada, $this->token, $this->todo('label', 'Label', "RELATED-TO:p\r\n"))->assertCreated();
        $label = $this->body($this->dav('GET', self::LIST.'label.ics', 'ada', $this->token));
        $labelEtag = $this->etag('label.ics');
        $parent = $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $page->fillForm([
            'subtasks' => $this->rows($page, 'Pack', ['title' => 'Pack now', 'has_time' => false, 'due_date' => '2026-11-20', 'done' => true]),
        ])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');

        $pack = $this->body($this->dav('GET', self::LIST.'pack.ics', 'ada', $this->token));
        $this->assertStringContainsString('SUMMARY:Pack now', $pack);
        $this->assertStringContainsString('DUE;VALUE=DATE:20261120', $pack);
        $this->assertStringContainsString('STATUS:COMPLETED', $pack);
        $this->assertStringContainsString('PERCENT-COMPLETE:100', $pack);
        $this->assertStringContainsString('COMPLETED:20261104T090000Z', $pack);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $pack);
        $this->assertSame($label, $this->body($this->dav('GET', self::LIST.'label.ics', 'ada', $this->token)));
        $this->assertSame($labelEtag, $this->etag('label.ics'));
        $this->assertSame($parent, $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));
    }

    public function test_renaming_a_subtask_keeps_its_due_and_duration(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Shop'))->assertCreated();
        $this->putDav(self::LIST.'pack.ics', $this->ada, $this->token, $this->todo('pack', 'Pack', "RELATED-TO;RELTYPE=PARENT:p\r\nDUE;VALUE=DATE:20261120\r\nDURATION:PT30M\r\n"))->assertCreated();

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $page->fillForm([
            'subtasks' => $this->rows($page, 'Pack', ['title' => 'Pack now']),
        ])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');

        $pack = $this->body($this->dav('GET', self::LIST.'pack.ics', 'ada', $this->token));
        $this->assertStringContainsString('SUMMARY:Pack now', $pack);
        $this->assertStringContainsString('DUE;VALUE=DATE:20261120', $pack);
        $this->assertStringContainsString('DURATION:PT30M', $pack);
    }

    public function test_a_stale_task_index_refuses_the_save_instead_of_skipping_a_subtask(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putChild('c', 'Child');
        $child = $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        DB::table('item_index')->where('uri', 'c.ics')->update(['parent_uid' => null, 'indexer_version' => 3]);
        $page->fillForm(['subtasks' => $this->rows($page, 'Child', ['title' => 'Child from portal'])])
            ->callMountedAction()
            ->assertNotified(Notification::make()->danger()->title('This could not be saved.')->body('These tasks are still being indexed. Try again once that has finished.'));

        $this->assertSame($child, $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));
        $this->assertStringContainsString('SUMMARY:Parent', $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));
    }

    public function test_reordering_numbers_shown_children_and_deleting_one_does_not(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putDav(self::LIST.'a.ics', $this->ada, $this->token, $this->todo('a', 'Alpha', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:0\r\n"))->assertCreated();
        $this->putDav(self::LIST.'b.ics', $this->ada, $this->token, $this->todo('b', 'Beta', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:1\r\n"))->assertCreated();
        $this->putDav(self::LIST.'c.ics', $this->ada, $this->token, $this->todo('c', 'Gamma', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:2\r\n"))->assertCreated();
        $beta = $this->etag('b.ics');

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->reorderSubtasks($page, ['Gamma', 'Beta', 'Alpha']);
        $this->assertSame(['Gamma', 'Beta', 'Alpha'], $this->subtaskTitles($page));
        $page->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task saved');

        $this->assertStringContainsString('X-APPLE-SORT-ORDER:0', $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));
        $this->assertStringContainsString('X-APPLE-SORT-ORDER:2', $this->body($this->dav('GET', self::LIST.'a.ics', 'ada', $this->token)));
        $this->assertStringContainsString('X-APPLE-SORT-ORDER:1', $this->body($this->dav('GET', self::LIST.'b.ics', 'ada', $this->token)));
        $this->assertSame($beta, $this->etag('b.ics'));
        $this->assertSame(['Parent', 'Gamma', 'Beta', 'Alpha'], $this->titles(Livewire::test(Tasks::class)->html(), ['Parent', 'Alpha', 'Beta', 'Gamma']));

        $this->putDav(self::LIST.'a.ics', $this->ada, $this->token, $this->todo('a', 'Alpha', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:0\r\n"))->assertNoContent();
        $this->putDav(self::LIST.'b.ics', $this->ada, $this->token, $this->todo('b', 'Beta', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:1\r\n"))->assertNoContent();
        $this->putDav(self::LIST.'c.ics', $this->ada, $this->token, $this->todo('c', 'Gamma', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:2\r\n"))->assertNoContent();
        $alpha = $this->etag('a.ics');
        $gamma = $this->etag('c.ics');
        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->removeSubtask($page, 'Beta');
        $page->callMountedAction()->assertHasNoActionErrors();

        $this->assertStringContainsString('X-APPLE-SORT-ORDER:0', $this->body($this->dav('GET', self::LIST.'a.ics', 'ada', $this->token)));
        $this->assertStringContainsString('X-APPLE-SORT-ORDER:2', $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));
        $this->assertSame($alpha, $this->etag('a.ics'));
        $this->assertSame($gamma, $this->etag('c.ics'));
        $this->dav('GET', self::LIST.'b.ics', 'ada', $this->token)->assertNotFound();
        $this->assertSame(1, DB::table('deleted_objects')->where('uri', 'b.ics')->count());
    }

    public function test_sort_order_uses_whole_numbers_and_created_and_ignores_the_rest(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putDav(self::LIST.'soon.ics', $this->ada, $this->token, $this->todo('soon', 'Middle', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:soon\r\n"))->assertCreated();
        $this->putDav(self::LIST.'apple.ics', $this->ada, $this->token, $this->todo('apple', 'Apple', "RELATED-TO:p\r\n"))->assertCreated();
        $this->putDav(self::LIST.'zulu.ics', $this->ada, $this->token, $this->todo('zulu', 'Zulu', "RELATED-TO:p\r\n"))->assertCreated();
        $soon = $this->body($this->dav('GET', self::LIST.'soon.ics', 'ada', $this->token));

        $this->assertSame(['Parent', 'Apple', 'Middle', 'Zulu'], $this->titles(Livewire::test(Tasks::class)->html(), ['Parent', 'Apple', 'Middle', 'Zulu']));
        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')))
            ->callMountedAction()
            ->assertNotified('Task saved');
        $this->assertSame($soon, $this->body($this->dav('GET', self::LIST.'soon.ics', 'ada', $this->token)));
        $this->assertNull(DB::table('item_index')->where('uri', 'soon.ics')->value('sort_order'));

        $this->putDav(self::LIST.'early.ics', $this->ada, $this->token, $this->todo('early', 'Early', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:-5\r\n"))->assertCreated();
        $this->putDav(self::LIST.'late.ics', $this->ada, $this->token, $this->todo('late', 'Late', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:633734058\r\n"))->assertCreated();
        $this->putDav(self::LIST.'junk.ics', $this->ada, $this->token, $this->todo('junk', 'Junk', "RELATED-TO:p\r\nX-APPLE-SORT-ORDER:soon\r\nCREATED:20190101T000000Z\r\n"))->assertCreated();
        $this->putDav(self::LIST.'mid.ics', $this->ada, $this->token, $this->todo('mid', 'Mid', "RELATED-TO:p\r\nCREATED:20200101T000000Z\r\n"))->assertCreated();
        $this->putDav(self::LIST.'root.ics', $this->ada, $this->token, $this->todo('root', 'Zebra', "X-APPLE-SORT-ORDER:-100\r\n"))->assertCreated();

        $this->assertSame(-5, (int) DB::table('item_index')->where('uri', 'early.ics')->value('sort_order'));
        $this->assertSame(633734058, (int) DB::table('item_index')->where('uri', 'late.ics')->value('sort_key'));
        $this->assertNull(DB::table('item_index')->where('uri', 'junk.ics')->value('sort_order'));
        $this->assertSame(567993600, (int) DB::table('item_index')->where('uri', 'junk.ics')->value('sort_key'));
        $this->assertSame(599529600, (int) DB::table('item_index')->where('uri', 'mid.ics')->value('sort_key'));
        $html = Livewire::test(Tasks::class)->html();
        $this->assertSame(['Parent', 'Early', 'Junk', 'Mid', 'Late'], $this->titles($html, ['Parent', 'Early', 'Junk', 'Mid', 'Late']));
        $this->assertSame(['Parent', 'Zebra'], $this->titles($html, ['Parent', 'Zebra']));

        $junk = $this->body($this->dav('GET', self::LIST.'junk.ics', 'ada', $this->token));
        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')))
            ->callMountedAction()
            ->assertNotified('Task saved');
        $this->assertSame($junk, $this->body($this->dav('GET', self::LIST.'junk.ics', 'ada', $this->token)));
    }

    public function test_adding_rows_creates_subtasks_and_a_blank_or_invalid_row_does_not(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $kept = $this->etag((string) $this->putChild('kept', 'Kept'));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $subtasks = $page->instance()->mountedActions[0]['data']['subtasks'];
        $subtasks['new'] = ['title' => 'Added', 'has_time' => false, 'done' => false, 'description' => ''];
        $page->fillForm(['subtasks' => $subtasks])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');

        $added = (string) DB::table('item_index')->where('title', 'Added')->value('uri');
        $body = $this->body($this->dav('GET', self::LIST.$added, 'ada', $this->token));
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $body);
        $this->assertStringContainsString('STATUS:NEEDS-ACTION', $body);
        $this->assertStringNotContainsString('X-APPLE-SORT-ORDER', $body);
        $this->assertSame($kept, $this->etag('kept.ics'));

        $list = $this->calendarId($this->ada, 'todo');
        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('createTask')->table(), data: [
                'title' => 'Errand',
                'has_time' => false,
                'list' => $list,
                'subtasks' => [
                    ['title' => 'Milk', 'has_time' => false, 'done' => false],
                    ['title' => 'Bread', 'has_time' => false, 'done' => true],
                ],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Task created');

        $parent = (string) DB::table('item_index')->where('title', 'Errand')->value('uid');
        $this->assertNotSame('', $parent);
        foreach (['Milk', 'Bread'] as $title) {
            $uri = (string) DB::table('item_index')->where('title', $title)->value('uri');
            $child = $this->body($this->dav('GET', self::LIST.$uri, 'ada', $this->token));
            $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:'.$parent, $child);
            $this->assertStringNotContainsString('X-APPLE-SORT-ORDER', $child);
        }

        $this->assertStringContainsString('STATUS:COMPLETED', $this->body($this->dav('GET', self::LIST.(string) DB::table('item_index')->where('title', 'Bread')->value('uri'), 'ada', $this->token)));
        $this->assertNull(DB::table('item_index')->where('title', '')->value('uri'));

        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('createTask')->table(), data: [
                'title' => '',
                'has_time' => false,
                'list' => $list,
                'subtasks' => [['title' => 'Orphan', 'has_time' => false]],
            ])
            ->assertHasActionErrors(['title']);
        $this->assertNull(DB::table('item_index')->where('title', 'Orphan')->value('uri'));

        $before = DB::table('calendarobjects')->where('calendarid', $list)->count();
        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('createTask')->table(), data: [
                'title' => 'Needs a name',
                'has_time' => false,
                'list' => $list,
                'subtasks' => [['title' => '', 'description' => 'Notes', 'has_time' => false, 'done' => false]],
            ])
            ->assertNotNotified('Task created');
        $this->assertSame($before, DB::table('calendarobjects')->where('calendarid', $list)->count());

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $page->fillForm(['subtasks' => $this->rows($page, 'Kept', ['title' => ''])])
            ->callMountedAction()
            ->assertHasActionErrors()
            ->assertNotNotified('Task saved');
        $this->assertStringContainsString('SUMMARY:Kept', $this->body($this->dav('GET', self::LIST.'kept.ics', 'ada', $this->token)));
    }

    public function test_save_ignores_a_child_it_did_not_load_and_a_task_that_is_not_a_child(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putChild('c', 'Child');
        $this->putDav(self::LIST.'x.ics', $this->ada, $this->token, $this->todo('x', 'Unrelated'))->assertCreated();
        $unrelated = $this->body($this->dav('GET', self::LIST.'x.ics', 'ada', $this->token));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->putDav(self::LIST.'phone.ics', $this->ada, $this->token, $this->todo('phone', 'From the phone', "RELATED-TO:p\r\n"))->assertCreated();
        $page->callMountedAction()->assertNotified('Task saved');
        $this->dav('GET', self::LIST.'phone.ics', 'ada', $this->token)->assertOk();
        $this->assertStringContainsString('SUMMARY:From the phone', $this->body($this->dav('GET', self::LIST.'phone.ics', 'ada', $this->token)));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $data = $page->instance()->mountedActions[0]['data'];
        $data['subtask_snapshot'][] = ['uri' => 'x.ics', 'etag' => $this->etag('x.ics')];
        $data['subtasks']['stranger'] = ['title' => 'Hijacked', 'uri' => 'x.ics', 'etag' => $this->etag('x.ics'), 'has_time' => false, 'done' => false];
        $page->fillForm(['subtasks' => $data['subtasks'], 'subtask_snapshot' => $data['subtask_snapshot']])
            ->callMountedAction()
            ->assertNotified('Task saved');
        $this->assertSame($unrelated, $this->body($this->dav('GET', self::LIST.'x.ics', 'ada', $this->token)));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $snapshot = $page->instance()->mountedActions[0]['data']['subtask_snapshot'];
        $snapshot[] = ['uri' => 'x.ics', 'etag' => $this->etag('x.ics')];
        $page->fillForm(['subtask_snapshot' => $snapshot])->callMountedAction()->assertNotified('Task saved');
        $this->dav('GET', self::LIST.'x.ics', 'ada', $this->token)->assertOk();
        $this->assertSame($unrelated, $this->body($this->dav('GET', self::LIST.'x.ics', 'ada', $this->token)));
    }

    public function test_a_stale_etag_refuses_the_whole_save(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putChild('c', 'Child');

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->putDav(self::LIST.'c.ics', $this->ada, $this->token, $this->todo('c', 'Child from phone', "RELATED-TO:p\r\n"))->assertNoContent();
        $page->fillForm(['title' => 'Parent from portal'])->callMountedAction()
            ->assertNotified('This item was changed on another device. Reload to see the new version.');
        $this->assertStringContainsString('SUMMARY:Parent', $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));
        $this->assertStringNotContainsString('Parent from portal', $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));
        $this->assertStringContainsString('SUMMARY:Child from phone', $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent from phone'))->assertNoContent();
        $page->fillForm(['subtasks' => $this->rows($page, 'Child from phone', ['title' => 'Child from portal'])])
            ->callMountedAction()
            ->assertNotified('This item was changed on another device. Reload to see the new version.');
        $this->assertStringContainsString('SUMMARY:Parent from phone', $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));
        $this->assertStringContainsString('SUMMARY:Child from phone', $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));
        $this->assertStringNotContainsString('Child from portal', $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));
    }

    public function test_a_recurring_parent_saves_subtasks_only_for_every_occurrence(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Review', "DTSTART;VALUE=DATE:20261102\r\nDUE;VALUE=DATE:20261102\r\nRRULE:FREQ=WEEKLY\r\n"))->assertCreated();
        $this->putChild('c', 'Collect');
        $collect = $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token));
        $key = $this->recordKey('p.ics');

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($key));
        $page->assertMountedActionModalSee('Subtasks belong to the whole series.');
        $page->fillForm([
            'title' => 'Review once',
            'subtasks' => $this->rows($page, 'Collect', ['title' => 'Collect once']),
        ])->callMountedAction()->assertNotified('Task saved');
        $this->assertSame($collect, $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));
        $this->assertStringContainsString('SUMMARY:Review once', $this->body($this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($key));
        $page->fillForm([
            'scope' => 'all',
            'subtasks' => $this->rows($page, 'Collect', ['title' => 'Collect all']),
        ])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');
        $this->assertStringContainsString('SUMMARY:Collect all', $this->body($this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)));

        $override = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\n"
            ."BEGIN:VTODO\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Weekly chore\r\n"
            ."DTSTART;VALUE=DATE:20261102\r\nDUE;VALUE=DATE:20261102\r\nRRULE:FREQ=WEEKLY\r\nRELATED-TO;RELTYPE=PARENT:p\r\nEND:VTODO\r\n"
            ."BEGIN:VTODO\r\nUID:weekly\r\nDTSTAMP:20260101T000000Z\r\nRECURRENCE-ID;VALUE=DATE:20261109\r\n"
            ."DTSTART;VALUE=DATE:20261109\r\nSUMMARY:Special week\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
        $this->putDav(self::LIST.'weekly.ics', $this->ada, $this->token, $override)->assertCreated();

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($key));
        $item = $this->subtaskKey($page, 'Weekly chore');
        // This occurrence disables the whole block. All occurrences leaves the
        // title editable and keeps the due date off.
        $page->fillForm(['scope' => 'all']);
        $page->assertFormFieldDisabled('subtasks.'.$item.'.due_date');
        $page->assertFormFieldDisabled('subtasks.'.$item.'.done');
        $page->assertFormFieldEnabled('subtasks.'.$item.'.title');
        $locked = $page->getMountedActionModalHtml();
        $this->assertMatchesRegularExpression('/aria-label="Mark complete &quot;Weekly chore&quot;"[^>]*disabled="disabled"/s', $locked);
        $page->callAction(
            TestAction::make('toggleComplete')->schemaComponent('subtasks', 'mountedActionSchema0'),
            arguments: ['item' => $item],
        );
        $this->assertFalse((bool) $page->instance()->mountedActions[0]['data']['subtasks'][$item]['done']);
        $page->fillForm([
            'subtasks' => $this->rows($page, 'Weekly chore', ['title' => 'Renamed chore', 'done' => true]),
        ])->callMountedAction()->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::LIST.'weekly.ics', 'ada', $this->token));
        $this->assertStringContainsString('SUMMARY:Renamed chore', $body);
        $this->assertStringContainsString('SUMMARY:Special week', $body);
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY', $body);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $body);
        $this->assertStringNotContainsString('STATUS:COMPLETED', $body);
    }

    public function test_removing_a_subtask_asks_and_save_trashes_it_with_its_own_subtask(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putChild('c', 'Child');
        $this->putDav(self::LIST.'g.ics', $this->ada, $this->token, $this->todo('g', 'Grandchild', "RELATED-TO:c\r\n"))->assertCreated();

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $item = array_key_first($page->instance()->mountedActions[0]['data']['subtasks']);
        $page->mountAction(TestAction::make('delete')->schemaComponent('subtasks', 'mountedActionSchema0'), ['item' => $item])
            ->assertMountedActionModalSee('The task and its 1 subtask are deleted on every device.')
            ->callMountedAction();
        $this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)->assertOk();
        $this->dav('GET', self::LIST.'g.ics', 'ada', $this->token)->assertOk();
        $this->assertSame(0, DB::table('deleted_objects')->count());

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $page->fillForm(['subtasks' => []])->callMountedAction()->assertNotified('Task saved');
        $this->dav('GET', self::LIST.'c.ics', 'ada', $this->token)->assertNotFound();
        $this->dav('GET', self::LIST.'g.ics', 'ada', $this->token)->assertNotFound();
        $this->dav('GET', self::LIST.'p.ics', 'ada', $this->token)->assertOk();
        $this->assertSame(2, DB::table('deleted_objects')->count());
    }

    public function test_moving_the_parent_saves_the_subtask_changes_with_it(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'work', 'Work', null, '#3366CC', true, false);
        $work = $this->calendarId($this->ada, 'work');
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putChild('keep', 'Keep');
        $this->putChild('drop', 'Drop');
        $this->putDav(self::LIST.'g.ics', $this->ada, $this->token, $this->todo('g', 'Grandchild', "RELATED-TO:drop\r\n"))->assertCreated();
        $this->putDav(self::LIST.'x.ics', $this->ada, $this->token, $this->todo('x', 'Unrelated'))->assertCreated();

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $subtasks = $page->instance()->mountedActions[0]['data']['subtasks'];
        $subtasks['new'] = ['title' => 'Added', 'has_time' => false, 'done' => false, 'description' => ''];

        foreach ($subtasks as $key => $row) {
            if (($row['title'] ?? '') === 'Keep') {
                $subtasks[$key]['title'] = 'Kept';
            }
        }

        $page->fillForm(['title' => 'Parent moved', 'list' => $work, 'subtasks' => $subtasks]);
        $this->removeSubtask($page, 'Drop');
        $page->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task moved');

        foreach (['p.ics', 'keep.ics', 'drop.ics', 'g.ics'] as $uri) {
            $this->dav('GET', self::LIST.$uri, 'ada', $this->token)->assertNotFound();
        }

        $this->dav('GET', self::LIST.'x.ics', 'ada', $this->token)->assertOk();
        $kept = $this->body($this->dav('GET', '/dav/calendars/ada/work/keep.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Kept', $kept);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $kept);
        $added = (string) DB::table('item_index')->where('title', 'Added')->value('uri');
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $this->body($this->dav('GET', '/dav/calendars/ada/work/'.$added, 'ada', $this->token)->assertOk()));
        $this->dav('GET', '/dav/calendars/ada/work/drop.ics', 'ada', $this->token)->assertNotFound();
        $this->dav('GET', '/dav/calendars/ada/work/g.ics', 'ada', $this->token)->assertNotFound();
        $this->assertSame(2, DB::table('deleted_objects')->whereIn('uri', ['drop.ics', 'g.ics'])->count());
    }

    public function test_only_the_first_100_subtasks_are_shown_and_the_rest_stay(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();

        for ($i = 1; $i <= 101; $i++) {
            $name = sprintf('Child %03d', $i);
            $this->putDav(self::LIST."c{$i}.ics", $this->ada, $this->token, $this->todo("c{$i}", $name, "RELATED-TO:p\r\n"))->assertCreated();
        }

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $page->assertMountedActionModalSee('Only the first 100 subtasks are shown.');
        $titles = $this->subtaskTitles($page);
        $this->assertContains('Child 001', $titles);
        $this->assertNotContains('Child 101', $titles);
        $this->assertCount(100, $titles);

        $page->fillForm(['subtasks' => $this->rows($page, 'Child 001', ['title' => 'Child renamed'])])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task saved');

        $this->assertStringContainsString('SUMMARY:Child renamed', $this->body($this->dav('GET', self::LIST.'c1.ics', 'ada', $this->token)));
        $this->dav('GET', self::LIST.'c101.ics', 'ada', $this->token)->assertOk();
        $this->assertSame(102, DB::table('calendarobjects')->where('calendarid', $this->calendarId($this->ada, 'todo'))->count());
    }

    public function test_a_task_under_a_note_is_listed_as_a_task_and_can_move_on_its_own(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'both', 'Both', null, '#3366CC', true, true);
        app(CollectionService::class)->createCalendar($this->ada, 'other', 'Other', null, '#F59E0B', true, false);
        $list = '/dav/calendars/ada/both/';
        $note = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VJOURNAL\r\nUID:note\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Shopping\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n";
        $this->putDav($list.'n.ics', $this->ada, $this->token, $note)->assertCreated();
        $this->putDav($list.'c.ics', $this->ada, $this->token, $this->todo('c', 'Buy milk', "RELATED-TO;RELTYPE=PARENT:note\r\n"))->assertCreated();

        $html = Livewire::test(Tasks::class)->html();
        $this->assertStringContainsString('Buy milk', $html);
        $this->assertStringNotContainsString('↳ ', $html);

        $other = $this->calendarId($this->ada, 'other');
        Livewire::test(Tasks::class)
            ->mountAction(TestAction::make('editTask')->table($this->recordKey('c.ics')))
            ->assertSchemaStateSet(['subtask' => false])
            ->assertFormFieldEnabled('list')
            ->fillForm(['list' => $other])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Task moved');

        $this->dav('GET', $list.'n.ics', 'ada', $this->token)->assertOk();
        $this->dav('GET', $list.'c.ics', 'ada', $this->token)->assertNotFound();
        $moved = $this->body($this->dav('GET', '/dav/calendars/ada/other/c.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Buy milk', $moved);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:note', $moved);
    }

    public function test_a_new_subtask_dragged_above_unsorted_siblings_keeps_its_place(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putChild('a', 'Alpha');
        $this->putChild('b', 'Beta');

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $subtasks = $page->instance()->mountedActions[0]['data']['subtasks'];
        $subtasks['new'] = ['title' => 'First', 'has_time' => false, 'done' => false, 'description' => ''];
        $page->fillForm(['subtasks' => $subtasks]);
        $this->reorderSubtasks($page, ['First', 'Alpha', 'Beta']);
        $page->callMountedAction()->assertHasNoActionErrors()->assertNotified('Task saved');

        $added = (string) DB::table('item_index')->where('title', 'First')->value('uri');
        $first = $this->body($this->dav('GET', self::LIST.$added, 'ada', $this->token));
        $this->assertStringContainsString('X-APPLE-SORT-ORDER:0', $first);
        $this->assertStringContainsString('RELATED-TO;RELTYPE=PARENT:p', $first);
        $this->assertStringContainsString('X-APPLE-SORT-ORDER:1', $this->body($this->dav('GET', self::LIST.'a.ics', 'ada', $this->token)));
        $this->assertStringContainsString('X-APPLE-SORT-ORDER:2', $this->body($this->dav('GET', self::LIST.'b.ics', 'ada', $this->token)));

        $again = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->assertSame(['First', 'Alpha', 'Beta'], $this->subtaskTitles($again));
        $this->assertSame(['Parent', 'First', 'Alpha', 'Beta'], $this->titles(Livewire::test(Tasks::class)->html(), ['Parent', 'First', 'Alpha', 'Beta']));
    }

    public function test_the_table_follows_sort_order_when_only_a_completed_sibling_is_numbered(): void
    {
        $this->putDav(self::LIST.'p.ics', $this->ada, $this->token, $this->todo('p', 'Parent'))->assertCreated();
        $this->putDav(self::LIST.'zebra.ics', $this->ada, $this->token, $this->todo('zebra', 'Zebra', "RELATED-TO;RELTYPE=PARENT:p\r\nCREATED:20190101T000000Z\r\n"))->assertCreated();
        $this->putDav(self::LIST.'alpha.ics', $this->ada, $this->token, $this->todo('alpha', 'Alpha', "RELATED-TO;RELTYPE=PARENT:p\r\nCREATED:20200101T000000Z\r\n"))->assertCreated();
        $this->putDav(self::LIST.'done.ics', $this->ada, $this->token, $this->todo('done', 'Already', "RELATED-TO;RELTYPE=PARENT:p\r\nSTATUS:COMPLETED\r\nX-APPLE-SORT-ORDER:-1\r\n"))->assertCreated();

        $this->assertNull(DB::table('item_index')->where('uri', 'zebra.ics')->value('sort_order'));
        $this->assertSame(567993600, (int) DB::table('item_index')->where('uri', 'zebra.ics')->value('sort_key'));
        $this->assertSame(599529600, (int) DB::table('item_index')->where('uri', 'alpha.ics')->value('sort_key'));
        $this->assertSame(-1, (int) DB::table('item_index')->where('uri', 'done.ics')->value('sort_order'));

        $html = Livewire::test(Tasks::class)->assertDontSee('Already')->html();
        $this->assertSame(['Parent', 'Zebra', 'Alpha'], $this->titles($html, ['Parent', 'Zebra', 'Alpha']));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('p.ics')));
        $this->assertSame(['Already', 'Zebra', 'Alpha'], $this->subtaskTitles($page));
    }

    public function test_a_task_that_names_itself_as_its_parent_is_not_its_own_subtask(): void
    {
        $this->putDav(self::LIST.'loop.ics', $this->ada, $this->token, $this->todo('loop', 'Loop', "RELATED-TO:loop\r\n"))->assertCreated();
        $this->putDav(self::LIST.'real.ics', $this->ada, $this->token, $this->todo('real', 'Real', "RELATED-TO:loop\r\n"))->assertCreated();
        $real = $this->etag('real.ics');

        $children = app(PortalTasks::class)->children($this->calendarId($this->ada, 'todo'), 'loop');
        $this->assertSame(['real.ics'], array_map(static fn ($child): string => $child->uri, $children));

        $page = Livewire::test(Tasks::class)->mountAction(TestAction::make('editTask')->table($this->recordKey('loop.ics')));
        $this->assertSame(['Real'], $this->subtaskTitles($page));

        $snapshot = $page->instance()->mountedActions[0]['data']['subtask_snapshot'];
        $snapshot[] = ['uri' => 'loop.ics', 'etag' => $this->etag('loop.ics')];
        $page->fillForm(['subtask_snapshot' => $snapshot])->callMountedAction()->assertNotified('Task saved');

        $loop = $this->body($this->dav('GET', self::LIST.'loop.ics', 'ada', $this->token)->assertOk());
        $this->assertStringContainsString('SUMMARY:Loop', $loop);
        $this->assertMatchesRegularExpression('/RELATED-TO(?:;[^:]*)?:loop/', $loop);
        $this->assertSame(0, DB::table('deleted_objects')->where('uri', 'loop.ics')->count());
        $this->assertSame($real, $this->etag('real.ics'));
        $this->dav('GET', self::LIST.'real.ics', 'ada', $this->token)->assertOk();
    }

    private function putChild(string $uid, string $summary): string
    {
        $this->putDav(self::LIST.$uid.'.ics', $this->ada, $this->token, $this->todo($uid, $summary, "RELATED-TO;RELTYPE=PARENT:p\r\n"))->assertCreated();

        return $uid.'.ics';
    }

    private function etag(string $uri): string
    {
        return (string) $this->dav('GET', self::LIST.$uri, 'ada', $this->token)->headers->get('ETag');
    }

    /**
     * @return list<string>
     */
    private function subtaskTitles(mixed $page): array
    {
        return array_map(fn (array $row): string => (string) $row['title'], array_values($page->instance()->mountedActions[0]['data']['subtasks']));
    }

    /**
     * The open subtasks, with one row's fields replaced.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function rows(mixed $page, string $title, array $changes): array
    {
        $subtasks = $page->instance()->mountedActions[0]['data']['subtasks'];

        foreach ($subtasks as $key => $row) {
            if (($row['title'] ?? null) === $title) {
                $subtasks[$key] = [...$row, ...$changes];

                return $subtasks;
            }
        }

        $this->fail('No subtask named '.$title);
    }

    private function assertHeaderIconBeforeDelete(string $html): void
    {
        preg_match_all('/<ul class="fi-fo-repeater-item-header-end-actions">.*?<\/ul>/s', $html, $headers);
        $this->assertNotEmpty($headers[0]);

        foreach ($headers[0] as $header) {
            $icon = strpos($header, 'Mark complete');
            $icon = $icon === false ? strpos($header, 'Reopen') : $icon;
            $delete = strpos($header, 'aria-label="Delete"');
            $this->assertNotFalse($icon);
            $this->assertNotFalse($delete);
            $this->assertLessThan($delete, $icon);
        }
    }

    private function subtaskKey(mixed $page, string $title): string
    {
        foreach ($page->instance()->mountedActions[0]['data']['subtasks'] as $key => $row) {
            if (($row['title'] ?? null) === $title) {
                return (string) $key;
            }
        }

        $this->fail('No subtask named '.$title);
    }

    /**
     * @param  list<string>  $titles
     */
    private function reorderSubtasks(mixed $page, array $titles): void
    {
        $page->mountAction(
            TestAction::make('reorder')->schemaComponent('subtasks', 'mountedActionSchema0'),
            ['items' => array_map(fn (string $title): string => $this->subtaskKey($page, $title), $titles)],
        );
    }

    private function removeSubtask(mixed $page, string $title): void
    {
        $page->mountAction(
            TestAction::make('delete')->schemaComponent('subtasks', 'mountedActionSchema0'),
            ['item' => $this->subtaskKey($page, $title)],
        )->callMountedAction();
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
