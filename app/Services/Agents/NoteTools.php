<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\NoteFields;
use App\Services\Portal\PortalNotes;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use DateTimeZone;
use Sabre\VObject\Component;

/**
 * The note (journal) tools of the agent endpoint, through the portal's
 * services.
 */
final class NoteTools
{
    public function __construct(
        private PortalNotes $notes,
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
        $list = ['type' => 'integer', 'description' => 'The notebook (calendar) id from list_calendars.'];
        $uri = ['type' => 'string', 'description' => 'The note uri from list_notes.'];
        $fields = [
            'title' => ['type' => 'string'],
            'text' => ['type' => 'string'],
            'date' => ['type' => 'string', 'description' => 'A date, 2027-01-15, for a journal entry. An empty string removes it.'],
        ];

        return [
            new AgentTool(
                'list_notes',
                'List notes',
                'Notes and journal entries, newest date first. At most 500.',
                $scope,
                false,
                ['list_id' => $list, 'search' => ['type' => 'string', 'description' => 'Only notes containing every word.']],
                [],
                fn (AgentSession $session, Args $args): array => $this->rows($session, $args),
            ),
            new AgentTool(
                'get_note',
                'Get a note',
                'One note with its text.',
                $scope,
                false,
                ['list_id' => $list, 'uri' => $uri],
                ['list_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->describe($session, $this->item($session, $args)),
            ),
            new AgentTool(
                'create_note',
                'Create a note',
                'Creates a note. Without list_id it goes to the first notebook the user can change.',
                $scope,
                true,
                ['list_id' => $list, ...$fields],
                ['title'],
                fn (AgentSession $session, Args $args): array => $this->create($session, $args),
            ),
            new AgentTool(
                'update_note',
                'Change a note',
                'Changes the given fields of a note; the others stay.',
                $scope,
                true,
                ['list_id' => $list, 'uri' => $uri, ...$fields],
                ['list_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->update($session, $args),
            ),
            new AgentTool(
                'delete_note',
                'Delete a note',
                'Deletes a note. It goes to the Trash of its owner.',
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
        $listId = $args->int('list_id');
        $search = $args->string('search', 200);
        $search = $search === null || trim($search) === '' ? null : trim($search);
        $rows = [];

        foreach ($this->notes->rows($session->user, $listId, $search) as $row) {
            $rows[] = [
                'list_id' => $row['calendar']->id,
                'uri' => $row['uri'],
                'title' => $row['title'],
                'date' => $row['date']?->format('Y-m-d'),
                'recurring' => $row['recurring'],
                'writable' => $row['calendar']->isWritable(),
            ];
        }

        return ['notes' => $rows, 'truncated' => $this->notes->capped($session->user, $listId, $search)];
    }

    /**
     * @return array<string, mixed>
     */
    private function create(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $timezone = PortalTime::timezone($user);
        $ref = $this->targets->calendar($user, $args->int('list_id'), 'VJOURNAL');
        $data = $this->values($args, ['title' => '', 'text' => '', 'date' => null]);
        $result = $this->store->createFromForm($user, $ref->id, NoteFields::create($data, $timezone));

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
        $note = NoteFields::note($item->calendar()) ?? throw new NotFound;
        $data = $this->values($args, NoteFields::read($note, $timezone));
        $change = SeriesEdit::edit(
            new RecurringSeries($item->calendar(), 'VJOURNAL', new DateTimeZone($timezone)),
            RecurringSeries::ALL,
            null,
            fn (ItemEditor $editor) => NoteFields::apply($editor, $data, $timezone),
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
        $item = $this->item($session, $args);
        $this->store->delete($session->user, $item->collection->id, $item->uri, $item->etag);

        return ['deleted' => true];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(Args $args, array $data): array
    {
        foreach (['title' => 500, 'text' => 100000] as $name => $max) {
            if ($args->has($name)) {
                $data[$name] = (string) $args->string($name, $max);
            }
        }

        if (trim((string) $data['title']) === '') {
            throw new ToolError('The argument title is required.');
        }

        if ($args->has('date')) {
            $data['date'] = $args->date('date')?->format('Y-m-d');
        }

        return $data;
    }

    private function item(AgentSession $session, Args $args): StoredItem
    {
        $ref = $this->targets->readable($session->user, $args->requiredInt('list_id'), 'VJOURNAL');
        $item = $this->items->get($session->user, $ref->id, $args->requiredString('uri'));

        return NoteFields::note($item->calendar()) === null ? throw new NotFound : $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(AgentSession $session, StoredItem $item): array
    {
        $note = NoteFields::note($item->calendar()) ?? throw new NotFound;
        $values = NoteFields::read($note, PortalTime::timezone($session->user));

        return [
            'list_id' => $item->collection->id,
            'uri' => $item->uri,
            'title' => $values['title'],
            'text' => $values['text'],
            'date' => $values['date'],
            'recurring' => NoteFields::isRecurring($item->calendar()),
            'writable' => $item->collection->isWritable(),
        ];
    }
}
