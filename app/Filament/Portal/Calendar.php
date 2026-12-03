<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\Calendar\CalendarGrid;
use App\Portal\Calendar\ManagesCalendars;
use App\Portal\Import\ManagesImports;
use App\Portal\PortalPage;
use App\Portal\PortalState;
use App\Portal\PortalTime;
use App\Portal\Sharing\ManagesShares;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CalendarReader;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\EventFields;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\Occurrence;
use App\Services\Portal\OccurrenceList;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\Portal\StoredItem;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The Calendar app (PR 52 and PR 53): a sidebar with the mini calendar and
 * the user's calendars, a Day, Week, Workweek or Month grid read from
 * CalendarReader, an event details panel, the event dialog, and a search
 * over the item index.
 *
 * Nothing the browser sends is trusted (Decision 10): every action looks
 * the calendar up again among the signed-in user's shown calendars, reads
 * the event through CalendarItemReader, and writes through
 * CalendarItemStore, which asks PortalCollections whether the calendar may
 * be written (a read-only share or a holiday calendar may not). The view,
 * the date and the hidden calendars are kept in portal_state. Managing the
 * calendars themselves (PR 54 and PR 55) is in ManagesCalendars and
 * ManagesShares.
 */
class Calendar extends PortalPage
{
    use ManagesCalendars;
    use ManagesImports;
    use ManagesShares;

    public const STATE_VIEW = 'calendar.view';

    public const STATE_DATE = 'calendar.date';

    public const STATE_HIDDEN = 'calendar.hidden';

    public const SEARCH_LIMIT = 20;

    public const SEARCH_MAX_PAGES = 50;

    protected static ?string $slug = 'calendar';

    protected string $view = 'filament.portal.calendar.page';

    public string $mode = CalendarGrid::WEEK;

    /**
     * The day the view is on, Y-m-d in the user's time zone.
     */
    public string $date = '';

    /**
     * The month the mini calendar shows, Y-m.
     */
    public string $miniMonth = '';

    public string $search = '';

    /**
     * How many pages of search results the list shows; "Show more" adds one.
     */
    public int $searchPages = 1;

    public function updatedSearch(): void
    {
        $this->searchPages = 1;
    }

    public function moreResults(): void
    {
        $this->searchPages = min($this->searchPages + 1, self::SEARCH_MAX_PAGES);
    }

    public function mount(): void
    {
        $state = app(PortalState::class);
        $user = $this->user();
        $mode = $state->get($user, self::STATE_VIEW);
        $this->mode = is_string($mode) && in_array($mode, CalendarGrid::VIEWS, true) ? $mode : CalendarGrid::WEEK;
        $date = $state->get($user, self::STATE_DATE);
        $this->date = (is_string($date) ? $this->parseDate($date) : null)?->format('Y-m-d') ?? PortalTime::now()->format('Y-m-d');
        // A day from the address (the Dashboard's events) opens that day.
        $day = request()->query('day');

        if (is_string($day) && ($parsed = $this->parseDate($day)) !== null) {
            $this->date = $parsed->format('Y-m-d');
            $state->put($user, self::STATE_DATE, $this->date);
        }

        $this->miniMonth = substr($this->date, 0, 7);
    }

    public function getTitle(): string
    {
        return __('Calendar');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function setView(string $mode): void
    {
        if (! in_array($mode, CalendarGrid::VIEWS, true)) {
            return;
        }

        $this->mode = $mode;
        $this->remember();
    }

    public function previous(): void
    {
        $this->moveTo($this->grid()->shift(-1));
    }

    public function next(): void
    {
        $this->moveTo($this->grid()->shift(1));
    }

    public function today(): void
    {
        $this->moveTo(PortalTime::now());
    }

    public function goToDate(string $date, ?string $mode = null): void
    {
        $day = $this->parseDate($date);

        if ($day === null) {
            return;
        }

        if ($mode !== null && in_array($mode, CalendarGrid::VIEWS, true)) {
            $this->mode = $mode;
        }

        $this->moveTo($day);
    }

    public function shiftMiniMonth(int $direction): void
    {
        $this->miniMonth = $this->miniMonthDate()->addMonthsNoOverflow($direction > 0 ? 1 : -1)->format('Y-m');
    }

    public function toggleCalendar(int $calendarId): void
    {
        $ids = array_map(static fn (CollectionRef $ref): int => $ref->id, $this->calendars());

        if (! in_array($calendarId, $ids, true)) {
            return;
        }

        $hidden = $this->hiddenIds();
        $hidden = in_array($calendarId, $hidden, true)
            ? array_values(array_diff($hidden, [$calendarId]))
            : [...$hidden, $calendarId];

        // Ids of calendars that are gone are dropped, so the list stays small.
        app(PortalState::class)->put($this->user(), self::STATE_HIDDEN, array_values(array_intersect($hidden, $ids)));
    }

    /**
     * Opens a search result: the view moves to its date and its details open.
     */
    public function openResult(int $id): void
    {
        $row = $this->searchQuery()?->whereKey($id)->first();

        if (! $row instanceof ItemIndex || $row->calendar_id === null) {
            return;
        }

        $start = $this->indexedStart($row);

        if ($start !== null) {
            $this->moveTo($start);
        }

        $this->search = '';
        $this->mountAction('viewEvent', ['calendar' => $row->calendar_id, 'uri' => $row->uri]);
    }

    public function viewEventAction(): Action
    {
        return Action::make('viewEvent')
            ->modalHeading(fn (array $arguments): string => $this->details($arguments)['title'])
            ->modalContent(fn (array $arguments) => view('filament.portal.calendar.details', ['details' => $this->details($arguments)]))
            ->modalWidth(Width::Large)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (array $arguments): array => $this->detailsActions($arguments));
    }

    public function createEventAction(): Action
    {
        return Action::make('createEvent')
            ->label(__('New event'))
            ->icon('heroicon-o-plus')
            ->modalHeading(__('New event'))
            ->modalSubmitActionLabel(__('Create'))
            ->visible(fn (): bool => $this->writableCalendars() !== [])
            ->fillForm(function (): array {
                // The next full hour on the day shown, within the working day.
                $start = $this->grid()->date->setTime(max(8, min(20, PortalTime::now()->hour + 1)), 0);

                return [
                    'calendar' => $this->writableCalendars()[0]->id ?? null,
                    'all_day' => false,
                    'start' => $start->utc()->format('Y-m-d H:i:s'),
                    'end' => $start->addHour()->utc()->format('Y-m-d H:i:s'),
                    'start_date' => $start->format('Y-m-d'),
                    'end_date' => $start->format('Y-m-d'),
                ];
            })
            ->schema(fn (): array => $this->eventSchema(true))
            ->action(function (array $data): void {
                $user = $this->user();

                try {
                    app(CalendarItemStore::class)->createFromForm($user, (int) $data['calendar'], EventFields::create($data, PortalTime::timezone($user)));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal event created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Event created'))->send();
                $this->show($this->formStart($data));
            });
    }

    public function editEventAction(): Action
    {
        return Action::make('editEvent')
            ->label(__('Edit'))
            ->icon('heroicon-o-pencil-square')
            ->modalHeading(__('Edit event'))
            ->modalSubmitActionLabel(__('Save'))
            ->fillForm(function (array $arguments): array {
                try {
                    $item = $this->editableItem($arguments);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                $event = EventFields::event($item->calendar());

                return [
                    ...($event === null ? [] : EventFields::read($event, PortalTime::timezone($this->user()))),
                    'calendar' => $item->collection->id,
                    'etag' => $item->etag,
                ];
            })
            ->schema(fn (): array => $this->eventSchema(false))
            ->action(function (array $data, array $arguments): void {
                $user = $this->user();

                try {
                    $item = $this->editableItem($arguments);
                    $editor = ItemEditor::forCalendar($item->calendar());
                    EventFields::apply($editor, $data, PortalTime::timezone($user));
                    $editor->touch();
                    app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $editor->serialize(), (string) ($data['etag'] ?? ''));
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal event changed', ['username' => $user->username]);
                Notification::make()->success()->title(__('Event saved'))->send();
                $this->show($this->formStart($data));
            });
    }

    public function deleteEventAction(): Action
    {
        return Action::make('deleteEvent')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Delete event'))
            ->modalDescription(__('The event is deleted on every device.'))
            ->action(function (array $arguments): void {
                $user = $this->user();

                try {
                    $item = $this->editableItem($arguments);
                    app(CalendarItemStore::class)->delete($user, $item->collection->id, $item->uri, is_string($arguments['etag'] ?? null) ? $arguments['etag'] : '');
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                PortalLog::info('Portal event deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Event deleted'))->send();
            });
    }

    /**
     * A calendar's color for an inline style: only #RRGGBB (or the color
     * part of #RRGGBBAA) from the stored value, else the portal's default.
     */
    public static function color(?string $color): string
    {
        return is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $color) === 1 ? substr($color, 0, 7) : '#3B82F6';
    }

    /**
     * Arguments of the details action for an occurrence in the grid.
     *
     * @return array<string, mixed>
     */
    public static function detailsArguments(Occurrence $occurrence): array
    {
        return [
            'calendar' => $occurrence->calendar->id,
            'uri' => $occurrence->uri,
            'recurrence' => $occurrence->recurrenceId,
            'start' => $occurrence->start->toIso8601String(),
            'end' => $occurrence->end->toIso8601String(),
        ];
    }

    /**
     * An index row's start in the user's zone. All-day dates and floating
     * times are stored as if they were UTC.
     */
    public function indexedStart(ItemIndex $row): ?CarbonImmutable
    {
        if ($row->starts_at === null) {
            return null;
        }

        $zone = PortalTime::timezone($this->user());

        if ($row->all_day || $row->floating) {
            return CarbonImmutable::parse($row->starts_at->format('Y-m-d H:i:s'), $zone);
        }

        return CarbonImmutable::instance($row->starts_at)->setTimezone($zone);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $grid = $this->grid();
        $list = $this->occurrences($grid);
        $calendars = $this->calendars();

        return [
            'grid' => $grid,
            'columns' => $grid->view === CalendarGrid::MONTH ? [] : $grid->columns($list->occurrences),
            'weeks' => $grid->view === CalendarGrid::MONTH ? $grid->weeks($list->occurrences) : [],
            'truncated' => $list->truncated,
            'today' => PortalTime::now()->format('Y-m-d'),
            'weekNumbers' => PortalTime::showWeekNumbers($this->user()),
            'twelveHour' => PortalTime::uses12Hour(),
            'weekdays' => CalendarGrid::weekdayNames($grid->date),
            'mini' => CalendarGrid::month($this->miniMonthDate()),
            'miniStart' => $this->miniMonthDate(),
            'menus' => array_combine(array_map(static fn (CollectionRef $ref): int => $ref->id, $calendars), array_map(fn (CollectionRef $ref): array => $this->calendarMenu($ref), $calendars)),
            'owned' => array_values(array_filter($calendars, static fn (CollectionRef $ref): bool => $ref->isOwner())),
            'shared' => array_values(array_filter($calendars, static fn (CollectionRef $ref): bool => ! $ref->isOwner())),
            'hidden' => $this->hiddenIds(),
            'results' => $this->results(),
            'views' => [
                CalendarGrid::DAY => __('Day'),
                CalendarGrid::WEEK => __('Week'),
                CalendarGrid::WORKWEEK => __('Workweek'),
                CalendarGrid::MONTH => __('Month'),
            ],
        ];
    }

    /**
     * What the details panel shows, read again for the signed-in user.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{title: string, calendar: ?CollectionRef, when: string, location: string, description: string, recurring: bool, item: ?StoredItem, error: ?string}
     */
    private function details(array $arguments): array
    {
        $empty = ['title' => __('Event'), 'calendar' => null, 'when' => '', 'location' => '', 'description' => '', 'recurring' => false, 'item' => null, 'error' => null];

        try {
            $item = $this->item($arguments);
            $calendar = $item->calendar();
        } catch (Throwable $exception) {
            if (! PortalErrors::handles($exception)) {
                throw $exception;
            }

            return [...$empty, 'error' => (string) PortalErrors::notification($exception)->getTitle()];
        }

        $recurrence = is_string($arguments['recurrence'] ?? null) ? $arguments['recurrence'] : null;
        $event = EventFields::event($calendar, $recurrence);

        if ($event === null) {
            return [...$empty, 'error' => __('This item is not an event.')];
        }

        $zone = new DateTimeZone(PortalTime::timezone($this->user()));
        [$start, $end, $allDay] = EventFields::range($event, $zone);
        $recurring = EventFields::isRecurring($calendar);

        // A recurring event shows the occurrence that was opened.
        if ($recurring && is_string($arguments['start'] ?? null) && is_string($arguments['end'] ?? null)) {
            try {
                $start = CarbonImmutable::parse($arguments['start'])->setTimezone($zone);
                $end = CarbonImmutable::parse($arguments['end'])->setTimezone($zone);
            } catch (Throwable) {
                // The stored start stays.
            }
        }

        $summary = isset($event->SUMMARY) ? trim((string) $event->SUMMARY) : '';

        return [
            'title' => $summary !== '' ? $summary : __('(No title)'),
            'calendar' => $item->collection,
            'when' => $start === null ? '' : $this->when($start, $end ?? $start, $allDay),
            'location' => isset($event->LOCATION) ? (string) $event->LOCATION : '',
            'description' => isset($event->DESCRIPTION) ? (string) $event->DESCRIPTION : '',
            'recurring' => $recurring,
            'item' => $item,
            'error' => null,
        ];
    }

    /**
     * Edit and Delete for a single event the user may write; nothing for a
     * recurring event, a read-only share or a holiday calendar.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<Action>
     */
    private function detailsActions(array $arguments): array
    {
        $details = $this->details($arguments);
        $item = $details['item'];

        if ($item === null || $details['recurring'] || ! $item->collection->isWritable()) {
            return [];
        }

        $target = ['calendar' => $item->collection->id, 'uri' => $item->uri, 'etag' => $item->etag];

        return [
            $this->editEventAction()->arguments($target)->cancelParentActions(),
            $this->deleteEventAction()->arguments($target)->cancelParentActions(),
        ];
    }

    /**
     * @return list<Component>
     */
    private function eventSchema(bool $creating): array
    {
        $calendars = [];

        foreach ($creating ? $this->writableCalendars() : $this->calendars() as $ref) {
            $calendars[$ref->id] = $ref->name;
        }

        $timed = fn (Get $get): bool => ! $get('all_day');
        $allDay = fn (Get $get): bool => (bool) $get('all_day');

        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            Toggle::make('all_day')->label(__('All day'))->live(),
            DateTimePicker::make('start')->label(__('Starts'))->seconds(false)->required($timed)->visible($timed),
            DateTimePicker::make('end')->label(__('Ends'))->seconds(false)->required($timed)->visible($timed)->afterOrEqual('start'),
            DatePicker::make('start_date')->label(__('Starts'))->required($allDay)->visible($allDay),
            DatePicker::make('end_date')->label(__('Ends'))->required($allDay)->visible($allDay)->afterOrEqual('start_date'),
            TextInput::make('location')->label(__('Location'))->maxLength(255),
            Textarea::make('description')->label(__('Description'))->rows(4)->maxLength(10000),
            // Moving an event to another calendar is done in a calendar app.
            Select::make('calendar')->label(__('Calendar'))->options($calendars)->required()->selectablePlaceholder(false)
                ->disabled(! $creating)->dehydrated($creating),
            Hidden::make('etag'),
        ];
    }

    /**
     * The stored event, from one of the user's calendars shown now.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function item(array $arguments): StoredItem
    {
        $calendarId = is_numeric($arguments['calendar'] ?? null) ? (int) $arguments['calendar'] : 0;
        $uri = is_string($arguments['uri'] ?? null) ? $arguments['uri'] : '';

        if ($uri === '' || ! in_array($calendarId, $this->visibleIds(), true)) {
            throw new NotFound;
        }

        return app(CalendarItemReader::class)->get($this->user(), $calendarId, $uri);
    }

    /**
     * As item(), and refused for a recurring event (Decision 14). Write
     * access is left to the store, which asks PortalCollections.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function editableItem(array $arguments): StoredItem
    {
        $item = $this->item($arguments);

        if (EventFields::isRecurring($item->calendar())) {
            throw new InvalidItem('Recurring events are changed in a calendar app.');
        }

        return $item;
    }

    /**
     * A refusal as a notification; "changed on another device" gets a
     * Reload button and stays until closed.
     */
    private function refusal(Throwable $exception): void
    {
        if (! $exception instanceof ChangedElsewhere) {
            $this->notifyFailure($exception);

            return;
        }

        PortalErrors::notification($exception)
            ->actions([
                Action::make('reload')->label(__('Reload'))->button()->url(static::getUrl()),
            ])
            ->persistent()
            ->send();
    }

    private function occurrences(CalendarGrid $grid): OccurrenceList
    {
        $ids = $this->visibleIds();

        if ($ids === []) {
            return new OccurrenceList([], false);
        }

        return app(CalendarReader::class)->between($this->user(), $grid->start(), $grid->end(), $ids);
    }

    /**
     * @return Collection<int, ItemIndex>
     */
    private function results(): Collection
    {
        $query = $this->searchQuery();

        if ($query === null || mb_strlen(trim($this->search)) < 2) {
            return new Collection;
        }

        $pages = max(1, min($this->searchPages, self::SEARCH_MAX_PAGES));

        // One row past the shown ones tells the view whether "Show more" has anything to show.
        return $query->search($this->search)->orderByDesc('starts_at')->orderByDesc('id')->limit($pages * self::SEARCH_LIMIT + 1)->get()->toBase();
    }

    /**
     * Events of the calendars shown now.
     *
     * @return Builder<ItemIndex>|null
     */
    private function searchQuery(): ?Builder
    {
        $visible = $this->visibleIds();
        $shown = array_values(array_filter($this->calendars(), static fn (CollectionRef $ref): bool => in_array($ref->id, $visible, true)));

        if ($shown === []) {
            return null;
        }

        return ItemIndex::query()->inCollections($shown)->ofKind(ItemIndex::EVENT);
    }

    private function when(CarbonImmutable $start, CarbonImmutable $end, bool $allDay): string
    {
        if ($allDay) {
            $last = $end->subDay()->max($start);

            return $last->isSameDay($start)
                ? $start->isoFormat('dddd, LL')
                : $start->isoFormat('LL').' – '.$last->isoFormat('LL');
        }

        if ($start->isSameDay($end)) {
            return $start->isoFormat('dddd, LL').', '.PortalTime::time($start).' – '.PortalTime::time($end);
        }

        return PortalTime::dateTime($start).' – '.PortalTime::dateTime($end);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function formStart(array $data): ?CarbonImmutable
    {
        if ((bool) ($data['all_day'] ?? false)) {
            return is_string($data['start_date'] ?? null) ? $this->parseDate(substr($data['start_date'], 0, 10)) : null;
        }

        try {
            return is_string($data['start'] ?? null) ? PortalTime::local(CarbonImmutable::parse($data['start'], 'UTC'))->startOfDay() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function grid(): CalendarGrid
    {
        return new CalendarGrid($this->mode, $this->parseDate($this->date) ?? PortalTime::now()->startOfDay());
    }

    /**
     * Moves the view to a saved event's day, unless the period shown holds it.
     */
    private function show(?CarbonImmutable $day): void
    {
        $grid = $this->grid();

        if ($day !== null && ($day < $grid->start() || $day >= $grid->end())) {
            $this->moveTo($day);
        }
    }

    private function moveTo(CarbonImmutable $day): void
    {
        $this->date = $day->format('Y-m-d');
        $this->miniMonth = $day->format('Y-m');
        $this->remember();
    }

    private function remember(): void
    {
        $state = app(PortalState::class);
        $state->put($this->user(), self::STATE_VIEW, $this->mode);
        $state->put($this->user(), self::STATE_DATE, $this->date);
    }

    private function parseDate(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, PortalTime::timezone($this->user()));

        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $value && $day->year >= 1900 && $day->year <= 2999 ? $day : null;
    }

    private function miniMonthDate(): CarbonImmutable
    {
        return (preg_match('/^\d{4}-\d{2}$/', $this->miniMonth) === 1 ? $this->parseDate($this->miniMonth.'-01') : null)
            ?? $this->grid()->date->startOfMonth();
    }

    /**
     * The user's calendars that hold events, owned first, then by name.
     *
     * @return list<CollectionRef>
     */
    private function calendars(): array
    {
        $calendars = array_values(array_filter(
            app(PortalCollections::class)->calendars($this->user()),
            static fn (CollectionRef $ref): bool => $ref->takes('VEVENT'),
        ));
        usort($calendars, static fn (CollectionRef $a, CollectionRef $b): int => [! $a->isOwner(), mb_strtolower($a->name)] <=> [! $b->isOwner(), mb_strtolower($b->name)]);

        return $calendars;
    }

    /**
     * @return list<CollectionRef>
     */
    private function writableCalendars(): array
    {
        return array_values(array_filter($this->calendars(), static fn (CollectionRef $ref): bool => $ref->isWritable()));
    }

    /**
     * @return list<int>
     */
    private function hiddenIds(): array
    {
        $hidden = app(PortalState::class)->get($this->user(), self::STATE_HIDDEN, []);

        return is_array($hidden) ? array_values(array_map('intval', array_filter($hidden, 'is_numeric'))) : [];
    }

    /**
     * The calendars whose checkbox is on.
     *
     * @return list<int>
     */
    private function visibleIds(): array
    {
        $hidden = $this->hiddenIds();

        return array_values(array_filter(
            array_map(static fn (CollectionRef $ref): int => $ref->id, $this->calendars()),
            static fn (int $id): bool => ! in_array($id, $hidden, true),
        ));
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
