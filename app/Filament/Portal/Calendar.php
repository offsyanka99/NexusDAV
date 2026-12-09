<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\Calendar\CalendarGrid;
use App\Portal\Calendar\ManagesCalendars;
use App\Portal\Calendar\RepeatForm;
use App\Portal\Import\ManagesImports;
use App\Portal\PortalPage;
use App\Portal\PortalState;
use App\Portal\PortalTime;
use App\Portal\Sharing\ManagesShares;
use App\Services\Dav\CollectionService;
use App\Services\Mail\Invitations;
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
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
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
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Sabre\VObject\Component as VComponent;
use Sabre\VObject\Component\VCalendar;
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

    /**
     * Minutes a drag or an arrow key moves an event by.
     */
    public const MOVE_STEP = 15;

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

    protected function searchLabel(): string
    {
        return __('Search events');
    }

    protected function searchProperty(): string
    {
        return 'search';
    }

    protected function searchResultsView(): string
    {
        return 'filament.portal.calendar.search-results';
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
        $this->watchImport();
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
            ->fillForm(function (array $arguments = []): array {
                // A double-click on a cell opens the dialog at that day or time slot.
                $allDay = filter_var($arguments['all_day'] ?? false, FILTER_VALIDATE_BOOLEAN);

                $date = $arguments['date'] ?? null;
                $day = is_string($date) ? $this->parseDate($date) : null;

                if ($day !== null) {
                    $start = $day;

                    if (! $allDay) {
                        $minutes = max(0, min(23 * 60, (int) filter_var($arguments['minutes'] ?? 0, FILTER_VALIDATE_INT)));
                        // Wall-clock time, so a DST change earlier that day does not shift it.
                        $start = $start->setTime(intdiv($minutes, 60), $minutes % 60);
                    }
                } else {
                    $allDay = false;
                    // The next full hour on the day shown, within the working day.
                    $start = $this->grid()->date->setTime(max(8, min(20, PortalTime::now()->hour + 1)), 0);
                }

                return [
                    ...RepeatForm::values(new RecurringSeries(new VCalendar, 'VEVENT', new DateTimeZone(PortalTime::timezone($this->user()))), null, PortalTime::timezone($this->user())),
                    'calendar' => $this->writableCalendars()[0]->id ?? null,
                    'all_day' => $allDay,
                    'start' => $start->utc()->format('Y-m-d H:i:s'),
                    'end' => $start->addMinutes(PortalTime::eventMinutes($this->user()))->utc()->format('Y-m-d H:i:s'),
                    'start_date' => $start->format('Y-m-d'),
                    'end_date' => $start->format('Y-m-d'),
                    'use_calendar_color' => true,
                    'use_calendar_color_initial' => true,
                    'color' => '',
                    'color_initial' => '',
                ];
            })
            ->schema(fn (): array => $this->eventSchema())
            ->action(function (array $data): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);

                try {
                    $calendar = EventFields::create($data, $timezone);
                    $event = EventFields::event($calendar);

                    if ($event !== null) {
                        RepeatRule::apply($event, $data, $timezone);
                    }

                    app(CalendarItemStore::class)->createFromForm($user, (int) $data['calendar'], $calendar);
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
                    $item = $this->item($arguments);
                    $series = $this->series($item);
                    $key = $this->occurrenceKey($series, $arguments);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                $timezone = PortalTime::timezone($this->user());
                $event = $key !== null ? $series->instance($key) : EventFields::event($item->calendar());

                return [
                    ...($event === null ? [] : $this->eventValues($event, $timezone, $item->collection->color)),
                    ...RepeatForm::values($series, $key, $timezone),
                    'calendar' => $item->collection->id,
                    'etag' => $item->etag,
                ];
            })
            ->schema(fn (array $arguments): array => $this->eventSchema(is_numeric($arguments['calendar'] ?? null) ? (int) $arguments['calendar'] : null))
            ->action(function (array $data, array $arguments): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);
                $moved = false;

                try {
                    $item = $this->item($arguments);
                    $series = $this->series($item);
                    $change = SeriesEdit::edit(
                        $series,
                        (string) ($data['scope'] ?? RecurringSeries::ALL),
                        $this->occurrenceKey($series, $arguments),
                        fn (ItemEditor $editor) => EventFields::apply($editor, $data, $timezone),
                        fn (VComponent $event, ?array $shown): bool => RepeatRule::apply($event, $data, $timezone, $shown),
                    );
                    $store = app(CalendarItemStore::class);
                    $target = is_numeric($data['calendar'] ?? null) ? (int) $data['calendar'] : $item->collection->id;
                    $etag = (string) ($data['etag'] ?? '');

                    if ($target !== $item->collection->id && ! $change['whole']) {
                        throw new InvalidItem('Only the whole series moves to another calendar.');
                    }

                    if ($change['next'] !== null) {
                        $store->split($user, $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
                    } elseif ($target === $item->collection->id) {
                        $store->update($user, $item->collection->id, $item->uri, $change['data'], $etag);
                    } else {
                        $store->move($user, $item->collection->id, $target, [['uri' => $item->uri, 'etag' => $etag, 'data' => $change['data']]]);
                        $moved = true;
                    }
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                PortalLog::info($moved ? 'Portal event moved' : 'Portal event changed', ['username' => $user->username]);
                $this->saved($moved ? __('Event moved') : __('Event saved'), $change['dropped']);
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
            ->fillForm(function (array $arguments): array {
                try {
                    $series = $this->series($this->item($arguments));

                    return RepeatForm::values($series, $this->occurrenceKey($series, $arguments), PortalTime::timezone($this->user()));
                } catch (Throwable) {
                    return [];
                }
            })
            ->schema(fn (array $arguments): array => $this->isSeries($arguments) ? [
                Hidden::make('series'),
                Hidden::make('recurring'),
                Hidden::make('occurrence'),
                RepeatForm::scope()->label(__('Delete')),
            ] : [])
            ->action(function (array $data, array $arguments): void {
                $user = $this->user();
                $etag = is_string($arguments['etag'] ?? null) ? $arguments['etag'] : '';

                try {
                    $item = $this->item($arguments);
                    $series = $this->series($item);
                    $left = SeriesEdit::delete($series, (string) ($data['scope'] ?? RecurringSeries::ALL), $this->occurrenceKey($series, $arguments));

                    if ($left === null) {
                        app(CalendarItemStore::class)->delete($user, $item->collection->id, $item->uri, $etag);
                    } else {
                        app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $left, $etag);
                    }
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                PortalLog::info('Portal event deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Event deleted'))->send();
                $this->warnUnsentInvitations();
            });
    }

    /**
     * A drop, a resize or a move with the keys in the grid (PR 79): the
     * occurrence moves by whole days and minutes, or only its end moves.
     * A single event is saved at once; an occurrence of a series first asks
     * which occurrences the change is for.
     */
    public function moveEventAction(): Action
    {
        return Action::make('moveEvent')
            ->modalHeading(__('Move event'))
            ->modalSubmitActionLabel(__('Save'))
            ->modalWidth(Width::Medium)
            ->modalHidden(fn (array $arguments): bool => ! $this->isSeries($arguments))
            ->fillForm(function (array $arguments): array {
                try {
                    $series = $this->series($this->item($arguments));

                    return RepeatForm::values($series, $this->occurrenceKey($series, $arguments), PortalTime::timezone($this->user()));
                } catch (Throwable) {
                    return [];
                }
            })
            ->schema(fn (array $arguments): array => $this->isSeries($arguments) ? [
                Hidden::make('series'),
                Hidden::make('recurring'),
                Hidden::make('occurrence'),
                RepeatForm::scope(),
            ] : [])
            ->action(function (array $data, array $arguments): void {
                $user = $this->user();

                try {
                    $moved = $this->moveBy($arguments, (string) ($data['scope'] ?? RecurringSeries::ALL));
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                if ($moved) {
                    PortalLog::info('Portal event changed', ['username' => $user->username]);
                    Notification::make()->success()->title(__('Event saved'))->send();
                    $this->warnUnsentInvitations();
                }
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
     * The color an event is painted with: its own COLOR when that is a hex
     * color, and the calendar's color otherwise.
     */
    public static function paint(Occurrence $occurrence): string
    {
        return self::eventColor($occurrence->color, $occurrence->calendar->color);
    }

    public static function eventColor(?string $color, ?string $calendarColor): string
    {
        $color = is_string($color) ? trim($color) : '';

        if (preg_match('/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $color) === 1) {
            return self::color($color);
        }

        return self::color($calendarColor);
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
     * What the grid sends back to moveEvent for an occurrence it moved.
     *
     * @return array<string, mixed>
     */
    public static function moveArguments(Occurrence $occurrence): array
    {
        return [
            'calendar' => $occurrence->calendar->id,
            'uri' => $occurrence->uri,
            'recurrence' => $occurrence->recurrenceId,
            'etag' => $occurrence->etag,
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
            'tooMany' => $list->tooMany,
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
     * @return array{title: string, calendar: ?CollectionRef, when: string, location: string, description: string, recurring: bool, color: string, item: ?StoredItem, error: ?string}
     */
    private function details(array $arguments): array
    {
        $empty = ['title' => __('Event'), 'calendar' => null, 'when' => '', 'location' => '', 'description' => '', 'recurring' => false, 'color' => self::color(null), 'item' => null, 'error' => null];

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
            'color' => self::eventColor(EventFields::rawColor($event), $item->collection->color),
            'item' => $item,
            'error' => null,
        ];
    }

    /**
     * Edit and Delete for an event the user may write, a single one or an
     * occurrence of a series; nothing for a read-only share or a holiday
     * calendar.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<Action>
     */
    private function detailsActions(array $arguments): array
    {
        $details = $this->details($arguments);
        $item = $details['item'];

        if ($item === null || ! $item->collection->isWritable()) {
            return [];
        }

        $target = ['calendar' => $item->collection->id, 'uri' => $item->uri, 'etag' => $item->etag];

        if ($details['recurring'] && is_string($arguments['recurrence'] ?? null)) {
            $target['recurrence'] = $arguments['recurrence'];
        }

        return [
            $this->editEventAction()->arguments($target)->cancelParentActions()->cancelParentActionsOnClose(),
            $this->deleteEventAction()->arguments($target)->cancelParentActions()->cancelParentActionsOnClose(),
        ];
    }

    /**
     * @return list<Component>
     */
    private function eventSchema(?int $current = null): array
    {
        $calendars = [];

        // The writable calendars, and on edit the event's own, so a refusal
        // of its calendar comes from the store.
        foreach ($this->calendars() as $ref) {
            if ($ref->isWritable() || $ref->id === $current) {
                $calendars[$ref->id] = $ref->name;
            }
        }

        $timed = fn (Get $get): bool => ! $get('all_day');
        $allDay = fn (Get $get): bool => (bool) $get('all_day');

        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            Toggle::make('all_day')->label(__('All day'))->live(),
            DateTimePicker::make('start')->label(__('Starts'))->seconds(false)->required($timed)->visible($timed)
                ->live()
                ->afterStateUpdated(fn (DateTimePicker $component, mixed $old, mixed $state, Get $get, Set $set) => $set('end', EventFields::followStart($old, $state, $get('end'), PortalTime::eventMinutes($this->user()) * 60, $component->getFormat()))),
            DateTimePicker::make('end')->label(__('Ends'))->seconds(false)->required($timed)->visible($timed)->afterOrEqual('start'),
            DatePicker::make('start_date')->label(__('Starts'))->required($allDay)->visible($allDay)
                ->live()
                ->afterStateUpdated(fn (DatePicker $component, mixed $old, mixed $state, Get $get, Set $set) => $set('end_date', EventFields::followStart($old, $state, $get('end_date'), 0, $component->getFormat()))),
            DatePicker::make('end_date')->label(__('Ends'))->required($allDay)->visible($allDay)->afterOrEqual('start_date'),
            TextInput::make('location')->label(__('Location'))->maxLength(255),
            Textarea::make('description')->label(__('Description'))->rows(4)->maxLength(10000),
            Toggle::make('use_calendar_color')->label(__('Use the calendar color'))->live()->default(true),
            ColorPicker::make('color')->label(__('Color'))->regex(CollectionService::COLOR_PATTERN)
                ->visible(fn (Get $get): bool => ! $get('use_calendar_color'))
                ->required(fn (Get $get): bool => ! $get('use_calendar_color')),
            Hidden::make('color_initial')->default(''),
            Hidden::make('use_calendar_color_initial')->default(true),
            Hidden::make('occurrence'),
            RepeatForm::scope(),
            ...RepeatForm::fields(),
            // Another calendar here moves the event there (PR 77); a series moves whole.
            Select::make('calendar')->label(__('Calendar'))->options($calendars)->required()->selectablePlaceholder(false)
                ->disabled(fn (Get $get): bool => (bool) $get('recurring') && $get('scope') !== RecurringSeries::ALL),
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
     * The occurrence moved by the days and minutes of the grid, or its end
     * moved by `end` minutes (at least MOVE_STEP minutes long), and saved
     * against the ETag the grid read. Wall-clock days, so a move across
     * the change to summer time keeps the time of day. Returns false when
     * nothing changes.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function moveBy(array $arguments, string $scope): bool
    {
        $item = $this->item($arguments);
        $series = $this->series($item);
        $key = $this->occurrenceKey($series, $arguments);
        $event = $key !== null ? $series->instance($key) : EventFields::event($item->calendar());

        if ($event === null) {
            throw new NotFound;
        }

        $timezone = PortalTime::timezone($this->user());
        $number = static fn (string $name, int $limit): int => max(-$limit, min($limit, is_numeric($arguments[$name] ?? null) ? (int) $arguments[$name] : 0));
        $days = $number('days', 3660);
        $minutes = $number('minutes', 1440);
        $endMinutes = $number('end', 1440);
        $values = $this->eventValues($event, $timezone, $item->collection->color);
        [$start, $end] = EventFields::range($event, new DateTimeZone($timezone));

        if ($start === null || $end === null) {
            throw new NotFound;
        }

        if ($values['all_day']) {
            if ($days === 0) {
                return false;
            }

            $values['start_date'] = $start->addDays($days)->format('Y-m-d');
            $values['end_date'] = $end->subDay()->max($start)->addDays($days)->format('Y-m-d');
        } else {
            if ($days === 0 && $minutes === 0 && $endMinutes === 0) {
                return false;
            }

            $newStart = $start->addDays($days)->addMinutes($minutes);
            $newEnd = $end->addDays($days)->addMinutes($minutes + $endMinutes)->max($newStart->addMinutes($endMinutes !== 0 ? self::MOVE_STEP : 0));
            $values['start'] = $newStart->utc()->format('Y-m-d H:i:s');
            $values['end'] = $newEnd->utc()->format('Y-m-d H:i:s');
        }

        $change = SeriesEdit::edit(
            $series,
            $scope,
            $key,
            fn (ItemEditor $editor) => EventFields::apply($editor, $values, $timezone),
            static fn (): bool => false,
        );
        $store = app(CalendarItemStore::class);
        $etag = is_string($arguments['etag'] ?? null) ? $arguments['etag'] : '';

        if ($change['next'] !== null) {
            $store->split($this->user(), $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
        } else {
            $store->update($this->user(), $item->collection->id, $item->uri, $change['data'], $etag);
        }

        return true;
    }

    /**
     * The form's values for an event. A COLOR the picker cannot show still
     * fills the picker, with the calendar color, so an unchanged save leaves
     * that value.
     *
     * @return array<string, mixed>
     */
    private function eventValues(VComponent $event, string $timezone, ?string $calendarColor): array
    {
        $values = EventFields::read($event, $timezone);

        if ($values['color_custom']) {
            $paint = self::color($calendarColor);
            $values['color'] = $paint;
            $values['color_initial'] = $paint;
        }

        unset($values['color_custom']);

        return $values;
    }

    /**
     * The event's object as a series, read in the user's zone.
     */
    private function series(StoredItem $item): RecurringSeries
    {
        return new RecurringSeries($item->calendar(), 'VEVENT', new DateTimeZone(PortalTime::timezone($this->user())));
    }

    /**
     * The occurrence the event was opened on, for a series; null for a
     * single event or a series opened from search.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function occurrenceKey(RecurringSeries $series, array $arguments): ?string
    {
        $key = $arguments['recurrence'] ?? null;

        return is_string($key) && $key !== '' && $series->isRecurring() ? $key : null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function isSeries(array $arguments): bool
    {
        try {
            return $this->series($this->item($arguments))->isRecurring();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The saved message, with how many changed occurrences a new repeat
     * rule removed.
     */
    private function saved(string $title, int $dropped): void
    {
        Notification::make()->success()->title($title)
            ->body($dropped > 0 ? trans_choice(':count changed occurrence was removed.|:count changed occurrences were removed.', $dropped, ['count' => $dropped]) : null)
            ->send();
        $this->warnUnsentInvitations();
    }

    /**
     * After a save that would have mailed external attendees (PR 98).
     */
    private function warnUnsentInvitations(): void
    {
        if (app(Invitations::class)->takeUnsent() > 0) {
            Notification::make()->warning()->title(__('Invitations were not sent: outbound email is off.'))->send();
        }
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
    public function searchResults(): Collection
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
