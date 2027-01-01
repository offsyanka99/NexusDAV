<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalTasks;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use App\Services\Portal\TaskFields;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;

/**
 * The task tools of the agent endpoint, through the portal's services.
 */
final class TaskTools
{
    public function __construct(
        private PortalTasks $tasks,
        private CalendarItemReader $items,
        private CalendarItemStore $store,
        private Targets $targets,
    ) {}

    /**
     * @return list<AgentTool>
     */
    public function tools(): array
    {
        $scope = AppPassword::SCOPE_CALENDARS;
        $list = ['type' => 'integer', 'description' => 'The task list (calendar) id from list_calendars.'];
        $uri = ['type' => 'string', 'description' => 'The task uri from list_tasks.'];
        $fields = [
            'title' => ['type' => 'string'],
            'due' => ['type' => 'string', 'description' => "Due date (2027-01-15) or date and time (2027-01-15T17:00), in the user's time zone unless it has an offset. An empty string removes it."],
            'description' => ['type' => 'string'],
        ];

        return [
            new AgentTool(
                'list_tasks',
                'List tasks',
                'Tasks, open first, then by due date; subtasks follow their task. At most 500.',
                $scope,
                false,
                [
                    'list_id' => $list,
                    'include_completed' => ['type' => 'boolean', 'description' => 'Also completed tasks. Default: false.'],
                    'search' => ['type' => 'string', 'description' => 'Only tasks containing every word.'],
                ],
                [],
                fn (AgentSession $session, Args $args): array => $this->rows($session, $args),
            ),
            new AgentTool(
                'get_task',
                'Get a task',
                'One task with its details.',
                $scope,
                false,
                ['list_id' => $list, 'uri' => $uri],
                ['list_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->describe($session, $this->item($session, $args)),
            ),
            new AgentTool(
                'create_task',
                'Create a task',
                'Creates a task, or a subtask of parent_uri. Without list_id it goes to the first task list the user can change.',
                $scope,
                true,
                ['list_id' => $list, ...$fields, 'parent_uri' => ['type' => 'string', 'description' => 'Make it a subtask of this task (same list).']],
                ['title'],
                fn (AgentSession $session, Args $args): array => $this->create($session, $args),
            ),
            new AgentTool(
                'update_task',
                'Change a task',
                'Changes the given fields of a task; the others stay. completed marks it done or open again (not for a repeating task).',
                $scope,
                true,
                ['list_id' => $list, 'uri' => $uri, ...$fields, 'completed' => ['type' => 'boolean']],
                ['list_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->update($session, $args),
            ),
            new AgentTool(
                'delete_task',
                'Delete a task',
                'Deletes a task with its subtasks. They go to the Trash of their owner.',
                $scope,
                true,
                ['list_id' => $list, 'uri' => $uri],
                ['list_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->delete($session, $args),
                destructive: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rows(AgentSession $session, Args $args): array
    {
        $timezone = PortalTime::timezone($session->user);
        $listId = $args->int('list_id');
        $completed = (bool) $args->bool('include_completed', false);
        $search = $args->string('search', 200);
        $search = $search === null || trim($search) === '' ? null : trim($search);
        $rows = [];

        foreach ($this->tasks->rows($session->user, $listId, $completed, $search) as $row) {
            $rows[] = [
                'list_id' => $row['calendar']->id,
                'uri' => $row['uri'],
                'title' => $row['title'],
                'due' => $row['due'] === null ? null : ($row['dueHasTime'] ? AgentOutput::moment($row['due'], $timezone) : $row['due']->format('Y-m-d')),
                'overdue' => $row['overdue'],
                'completed' => $row['done'],
                'percent_complete' => $row['percent'],
                'recurring' => $row['recurring'],
                'depth' => $row['depth'],
                'writable' => $row['calendar']->isWritable(),
            ];
        }

        return ['timezone' => $timezone, 'tasks' => $rows, 'truncated' => $this->tasks->capped($session->user, $listId, $completed, $search)];
    }

    /**
     * @return array<string, mixed>
     */
    private function create(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $timezone = PortalTime::timezone($user);
        $ref = $this->targets->calendar($user, $args->int('list_id'), 'VTODO');
        $parentUid = null;

        if ($args->has('parent_uri')) {
            $parent = TaskFields::task($this->items->get($user, $ref->id, $args->requiredString('parent_uri'))->calendar());
            $parentUid = $parent !== null && isset($parent->UID) ? (string) $parent->UID : throw new NotFound;
        }

        $data = $this->values($args, ['title' => '', 'has_time' => false, 'due' => null, 'due_date' => null, 'description' => ''], $timezone);
        $result = $this->store->createFromForm($user, $ref->id, TaskFields::create($data, $timezone, $parentUid));

        return $this->describe($session, $this->items->get($user, $ref->id, $result->uri));
    }

    /**
     * @return array<string, mixed>
     */
    private function update(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $timezone = PortalTime::timezone($user);
        $item = $this->item($session, $args);
        $task = TaskFields::task($item->calendar()) ?? throw new NotFound;
        $recurring = TaskFields::isRecurring($item->calendar());
        $completed = $args->bool('completed');

        if ($completed !== null && $recurring) {
            throw new ToolError('A repeating task cannot be completed here; use a task app.');
        }

        $data = $this->values($args, TaskFields::read($task, $timezone), $timezone);
        $withDue = $args->has('due');
        $change = SeriesEdit::edit(
            new RecurringSeries($item->calendar(), 'VTODO', new DateTimeZone($timezone)),
            RecurringSeries::ALL,
            null,
            function (ItemEditor $editor) use ($data, $timezone, $withDue, $completed): void {
                TaskFields::apply($editor, $data, $timezone, $withDue);

                if ($completed !== null) {
                    TaskFields::complete($editor, $completed);
                }
            },
            fn (Component $component, ?array $shown): bool => false,
        );
        $this->store->update($user, $item->collection->id, $item->uri, $change['data'], $item->etag);

        return $this->describe($session, $this->items->get($user, $item->collection->id, $item->uri));
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $item = $this->item($session, $args);
        $task = TaskFields::task($item->calendar()) ?? throw new NotFound;
        $uid = isset($task->UID) ? (string) $task->UID : null;
        $items = [];

        // Subtasks first, deepest first, in one step, as the Tasks page does.
        foreach ($uid === null ? [] : $this->tasks->descendants($item->collection->id, $uid) as $uri) {
            $child = $this->items->get($user, $item->collection->id, $uri);
            $items[] = ['uri' => $child->uri, 'etag' => $child->etag];
        }

        $items[] = ['uri' => $item->uri, 'etag' => $item->etag];
        $this->store->deleteMany($user, $item->collection->id, $items);

        return ['deleted' => true, 'subtasks_deleted' => count($items) - 1];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(Args $args, array $data, string $timezone): array
    {
        foreach (['title' => 500, 'description' => 20000] as $name => $max) {
            if ($args->has($name)) {
                $data[$name] = (string) $args->string($name, $max);
            }
        }

        if (trim((string) $data['title']) === '') {
            throw new ToolError('The argument title is required.');
        }

        if ($args->has('due')) {
            $hasTime = $args->hasTime('due');
            $due = $args->moment('due', $timezone);
            $data['has_time'] = $hasTime;
            $data['due'] = $due !== null && $hasTime ? $due->utc()->format('Y-m-d H:i:s') : null;
            $data['due_date'] = $due?->format('Y-m-d');
        }

        return $data;
    }

    private function item(AgentSession $session, Args $args): StoredItem
    {
        $ref = $this->targets->readable($session->user, $args->requiredInt('list_id'), 'VTODO');
        $item = $this->items->get($session->user, $ref->id, $args->requiredString('uri'));

        return TaskFields::task($item->calendar()) === null ? throw new NotFound : $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(AgentSession $session, StoredItem $item): array
    {
        $timezone = PortalTime::timezone($session->user);
        $task = TaskFields::task($item->calendar()) ?? throw new NotFound;
        $values = TaskFields::read($task, $timezone);
        $due = null;

        if ($values['has_time'] && $values['due'] !== null) {
            $due = AgentOutput::moment(CarbonImmutable::parse($values['due'], 'UTC'), $timezone);
        } elseif ($values['due_date'] !== null) {
            $due = $values['due_date'];
        }

        $parent = null;

        foreach ($task->select('RELATED-TO') as $related) {
            $type = strtoupper((string) ($related['RELTYPE'] ?? 'PARENT'));

            if ($type === 'PARENT') {
                $parent = (string) $related;
            }
        }

        return [
            'list_id' => $item->collection->id,
            'uri' => $item->uri,
            'title' => $values['title'],
            'due' => $due,
            'description' => $values['description'],
            'completed' => TaskFields::done($task),
            'recurring' => TaskFields::isRecurring($item->calendar()),
            'parent_uid' => $parent,
            'uid' => isset($task->UID) ? (string) $task->UID : null,
            'writable' => $item->collection->isWritable(),
        ];
    }
}
