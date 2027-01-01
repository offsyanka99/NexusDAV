<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Models\ItemIndex;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\EventFields;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\Occurrence;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Sabre\VObject\Component;

/**
 * The calendar tools of the agent endpoint: the user's calendars and their
 * events, read and written through the portal's services, so every rule of
 * the portal (access, read-only calendars, the write lock, push) holds.
 */
final class CalendarTools
{
    private const MAX_RESULTS = 500;

    public function __construct(
        private PortalCollections $collections,
        private CalendarReader $reader,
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
        $calendar = ['type' => 'integer', 'description' => 'The calendar id from list_calendars.'];
        $uri = ['type' => 'string', 'description' => 'The event uri from list_events or search_events.'];
        $fields = [
            'title' => ['type' => 'string', 'description' => 'The title.'],
            'start' => ['type' => 'string', 'description' => "ISO 8601 start, such as 2027-01-15T09:30, in the user's time zone unless it has an offset. A date (2027-01-15) for an all-day event."],
            'end' => ['type' => 'string', 'description' => 'ISO 8601 end, as start. For an all-day event the last day. Default: the usual event length after start, or the same day.'],
            'all_day' => ['type' => 'boolean', 'description' => 'An all-day event.'],
            'location' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'timezone' => ['type' => 'string', 'description' => "The IANA time zone the event is kept in, such as Europe/Berlin; times without an offset are read in it. Default: the user's."],
        ];

        return [
            new AgentTool(
                'list_calendars',
                'List calendars',
                "The user's calendars: id, name, whether they can be changed, and whether they hold events, tasks and notes. Also the user's time zone.",
                $scope,
                false,
                [],
                [],
                fn (AgentSession $session, Args $args): array => $this->calendars($session),
            ),
            new AgentTool(
                'list_events',
                'List events',
                'The events between two moments, recurring events expanded into occurrences, earliest first. At most 366 days.',
                $scope,
                false,
                [
                    'start' => ['type' => 'string', 'description' => "ISO 8601 date or date and time, in the user's time zone unless it has an offset."],
                    'end' => ['type' => 'string', 'description' => 'ISO 8601 date or date and time (exclusive).'],
                    'calendar_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only these calendars. Default: all.'],
                    'limit' => ['type' => 'integer', 'description' => 'At most this many (1-500, default 200).'],
                ],
                ['start', 'end'],
                fn (AgentSession $session, Args $args): array => $this->events($session, $args),
            ),
            new AgentTool(
                'search_events',
                'Search events',
                'Events whose title, location or description contains every word of the query, newest first.',
                $scope,
                false,
                [
                    'query' => ['type' => 'string', 'description' => 'At least 2 characters.'],
                    'limit' => ['type' => 'integer', 'description' => 'At most this many (1-100, default 25).'],
                ],
                ['query'],
                fn (AgentSession $session, Args $args): array => $this->search($session, $args),
            ),
            new AgentTool(
                'get_event',
                'Get an event',
                'One event with its details. A recurring event is shown as its series.',
                $scope,
                false,
                ['calendar_id' => $calendar, 'uri' => $uri],
                ['calendar_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->event($session, $args),
            ),
            new AgentTool(
                'create_event',
                'Create an event',
                'Creates an event. Without calendar_id it goes to the first calendar the user can change.',
                $scope,
                true,
                ['calendar_id' => $calendar, ...$fields],
                ['title', 'start'],
                fn (AgentSession $session, Args $args): array => $this->create($session, $args),
            ),
            new AgentTool(
                'update_event',
                'Change an event',
                'Changes the given fields of an event; the others stay. For a recurring event the whole series changes.',
                $scope,
                true,
                ['calendar_id' => $calendar, 'uri' => $uri, ...$fields],
                ['calendar_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->update($session, $args),
            ),
            new AgentTool(
                'delete_event',
                'Delete an event',
                'Deletes an event, a recurring event with all its occurrences. It goes to the Trash of its owner.',
                $scope,
                true,
                ['calendar_id' => $calendar, 'uri' => $uri],
                ['calendar_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->delete($session, $args),
                destructive: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function calendars(AgentSession $session): array
    {
        $calendars = [];

        foreach ($this->collections->calendars($session->user) as $ref) {
            $calendars[] = [
                ...AgentOutput::collection($ref),
                'events' => $ref->takes('VEVENT'),
                'tasks' => $ref->takes('VTODO'),
                'notes' => $ref->takes('VJOURNAL'),
                'timezone' => $ref->timezone,
            ];
        }

        return ['timezone' => PortalTime::timezone($session->user), 'calendars' => $calendars];
    }

    /**
     * @return array<string, mixed>
     */
    private function events(AgentSession $session, Args $args): array
    {
        $timezone = PortalTime::timezone($session->user);
        $start = $args->moment('start', $timezone, true) ?? throw new ToolError('The argument start is required.');
        $end = $args->moment('end', $timezone, true) ?? throw new ToolError('The argument end is required.');
        $limit = (int) $args->int('limit', 200, 1, self::MAX_RESULTS);

        if ($end <= $start) {
            throw new ToolError('The end must be after the start.');
        }

        if ($start->addDays(CalendarReader::MAX_RANGE_DAYS) < $end) {
            throw new ToolError('The range can be at most '.CalendarReader::MAX_RANGE_DAYS.' days.');
        }

        $list = $this->reader->between($session->user, $start, $end, $args->ints('calendar_ids'));
        $events = array_map(fn (Occurrence $occurrence): array => [
            'calendar_id' => $occurrence->calendar->id,
            'uri' => $occurrence->uri,
            'title' => (string) $occurrence->title,
            ...AgentOutput::span($occurrence->start, $occurrence->end, $occurrence->allDay, $timezone),
            'recurring' => $occurrence->recurring,
            'writable' => ! $occurrence->readOnly,
        ], array_slice($list->occurrences, 0, $limit));

        return ['timezone' => $timezone, 'events' => $events, 'truncated' => $list->truncated || count($list->occurrences) > $limit];
    }

    /**
     * @return array<string, mixed>
     */
    private function search(AgentSession $session, Args $args): array
    {
        $query = trim($args->requiredString('query', 200));
        $limit = (int) $args->int('limit', 25, 1, 100);

        if (mb_strlen($query) < 2) {
            throw new ToolError('The query needs at least 2 characters.');
        }

        $calendars = [];

        foreach ($this->collections->calendars($session->user) as $ref) {
            $calendars[$ref->id] = $ref;
        }

        if ($calendars === []) {
            return ['events' => []];
        }

        $timezone = PortalTime::timezone($session->user);
        $rows = ItemIndex::query()->inCollections(array_values($calendars))->ofKind(ItemIndex::EVENT)
            ->search($query)->orderByDesc('starts_at')->orderByDesc('id')->limit($limit)->get();
        $events = [];

        foreach ($rows as $row) {
            $start = null;

            if ($row->starts_at !== null) {
                // All-day dates and floating times are wall-clock values stored as if UTC.
                $start = $row->all_day || $row->floating
                    ? CarbonImmutable::parse($row->starts_at->format('Y-m-d H:i:s'), $timezone)
                    : CarbonImmutable::instance($row->starts_at)->setTimezone($timezone);
            }

            $events[] = [
                'calendar_id' => (int) $row->calendar_id,
                'uri' => (string) $row->uri,
                'title' => (string) $row->title,
                'all_day' => (bool) $row->all_day,
                'start' => $start === null ? null : ($row->all_day ? $start->format('Y-m-d') : AgentOutput::moment($start, $timezone)),
                'recurring' => (bool) $row->recurring,
            ];
        }

        return ['events' => $events];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(AgentSession $session, Args $args): array
    {
        $item = $this->items->get($session->user, $args->requiredInt('calendar_id'), $args->requiredString('uri'));

        return $this->describe($session, $item);
    }

    /**
     * @return array<string, mixed>
     */
    private function create(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $timezone = PortalTime::timezone($user);
        $ref = $this->targets->calendar($user, $args->int('calendar_id'), 'VEVENT');
        $data = $this->values($args, [
            'title' => '',
            'all_day' => false,
            'location' => '',
            'description' => '',
            'timezone' => $timezone,
            'start' => null,
            'end' => null,
            'start_date' => null,
            'end_date' => null,
        ], $timezone, PortalTime::eventMinutes($user));

        $result = $this->store->createFromForm($user, $ref->id, EventFields::create($data, $timezone));

        return $this->describe($session, $this->items->get($user, $ref->id, $result->uri));
    }

    /**
     * @return array<string, mixed>
     */
    private function update(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $timezone = PortalTime::timezone($user);
        $item = $this->items->get($user, $args->requiredInt('calendar_id'), $args->requiredString('uri'));
        $event = EventFields::event($item->calendar()) ?? throw new NotFound;
        $stored = EventFields::read($event, $timezone);
        [$start, $end] = EventFields::range($event, new DateTimeZone($timezone));
        $length = $start !== null && $end !== null ? max(0, $end->getTimestamp() - $start->getTimestamp()) : PortalTime::eventMinutes($user) * 60;
        unset($stored['color'], $stored['color_initial'], $stored['use_calendar_color'], $stored['use_calendar_color_initial'], $stored['color_custom']);

        $data = $this->values($args, $stored, $timezone, intdiv($length, 60));
        $series = new RecurringSeries($item->calendar(), 'VEVENT', new DateTimeZone($timezone));
        $change = SeriesEdit::edit(
            $series,
            RecurringSeries::ALL,
            null,
            fn (ItemEditor $editor) => EventFields::apply($editor, $data, $timezone),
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
        $item = $this->items->get($user, $args->requiredInt('calendar_id'), $args->requiredString('uri'));

        if (EventFields::event($item->calendar()) === null) {
            throw new NotFound;
        }

        $this->store->delete($user, $item->collection->id, $item->uri, $item->etag);

        return ['deleted' => true];
    }

    /**
     * The form values with the arguments given: a date for an all-day event,
     * UTC times for a timed one (as the portal's pickers hand them over). A
     * new start without an end keeps the length ($minutes).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(Args $args, array $data, string $timezone, int $minutes): array
    {
        foreach (['title' => 500, 'location' => 500, 'description' => 20000] as $name => $max) {
            if ($args->has($name)) {
                $data[$name] = (string) $args->string($name, $max);
            }
        }

        if (trim((string) $data['title']) === '') {
            throw new ToolError('The argument title is required.');
        }

        // Times without an offset are read in the zone asked for, else the user's.
        $chosen = $args->timezone('timezone');
        $zone = $chosen ?? $timezone;
        $allDay = $args->bool('all_day', $args->has('start') ? ! $args->hasTime('start') : (bool) $data['all_day']);
        $data['all_day'] = $allDay;

        if ($allDay) {
            $storedFirst = $data['start_date'] !== null ? CarbonImmutable::parse((string) $data['start_date']) : null;
            $days = $storedFirst !== null && $data['end_date'] !== null ? (int) $storedFirst->diffInDays(CarbonImmutable::parse((string) $data['end_date'])) : 0;
            $first = $args->date('start') ?? $storedFirst
                ?? ($data['start'] !== null ? CarbonImmutable::parse((string) $data['start'], 'UTC')->setTimezone($timezone)->startOfDay() : null)
                ?? throw new ToolError('The argument start is required.');
            $last = $args->date('end') ?? $first->addDays($days);

            if ($last < $first) {
                throw new ToolError('The end must not be before the start.');
            }

            $data['start_date'] = $first->format('Y-m-d');
            $data['end_date'] = $last->format('Y-m-d');

            return $data;
        }

        $start = $args->moment('start', $zone) ?? ($data['start'] !== null ? CarbonImmutable::parse((string) $data['start'], 'UTC') : null);

        if ($start === null || ($args->has('start') && ! $args->hasTime('start'))) {
            throw new ToolError('A timed event needs a start with a time, such as 2027-01-15T09:30.');
        }

        $end = $args->moment('end', $zone) ?? $start->addMinutes($minutes);

        if ($end < $start) {
            throw new ToolError('The end must not be before the start.');
        }

        $data['start'] = $start->utc()->format('Y-m-d H:i:s');
        $data['end'] = $end->utc()->format('Y-m-d H:i:s');

        if ($chosen !== null) {
            $data['timezone'] = $chosen;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(AgentSession $session, StoredItem $item): array
    {
        $timezone = PortalTime::timezone($session->user);
        $calendar = $item->calendar();
        $event = EventFields::event($calendar) ?? throw new NotFound;
        [$start, $end, $allDay] = EventFields::range($event, new DateTimeZone($timezone));
        $rule = $event->select('RRULE')[0] ?? null;

        return [
            'calendar_id' => $item->collection->id,
            'uri' => $item->uri,
            'title' => isset($event->SUMMARY) ? (string) $event->SUMMARY : '',
            ...($start !== null && $end !== null ? AgentOutput::span($start, $end, $allDay, $timezone) : ['all_day' => $allDay, 'start' => null, 'end' => null]),
            'timezone' => $allDay ? null : EventFields::zoneName($event->DTSTART ?? null),
            'location' => isset($event->LOCATION) ? (string) $event->LOCATION : '',
            'description' => isset($event->DESCRIPTION) ? (string) $event->DESCRIPTION : '',
            'recurring' => EventFields::isRecurring($calendar),
            'repeat_rule' => $rule === null ? null : (string) $rule,
            'writable' => $item->collection->isWritable(),
        ];
    }
}
