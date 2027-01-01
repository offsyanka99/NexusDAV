<?php

namespace App\Portal\Calendar;

use App\Portal\AttachmentForm;
use App\Portal\PortalTime;
use App\Services\Dav\CollectionService;
use App\Services\Mail\Invitations;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\EventFields;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\Occurrence;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Filament\Actions\Action;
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
use Sabre\VObject\Component as VComponent;
use Sabre\VObject\Component\VCalendar;
use Throwable;

/**
 * The event details panel and the New, Edit and Delete event dialogs of the
 * Calendar page. Every action reads the event again through
 * CalendarItemReader and writes through CalendarItemStore.
 */
trait ManagesEvents
{
    /**
     * @return list<CollectionRef>
     */
    abstract private function calendars(): array;

    /**
     * @return list<CollectionRef>
     */
    abstract private function writableCalendars(): array;

    /**
     * @return list<int>
     */
    abstract private function visibleIds(): array;

    abstract private function parseDate(string $value): ?CarbonImmutable;

    abstract private function grid(): CalendarGrid;

    abstract private function show(?CarbonImmutable $day): void;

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
                    'timezone' => PortalTime::timezone($this->user()),
                ];
            })
            ->schema(fn (): array => $this->eventSchema())
            ->action(function (array $data): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);

                try {
                    $calendar = EventFields::create($data, $timezone);
                    AttachmentForm::apply($user, ItemEditor::forCalendar($calendar), $data);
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
                    ...($event === null ? [] : [...$this->eventValues($event, $timezone, $item->collection->color), ...AttachmentForm::values($event)]),
                    ...RepeatForm::values($series, $key, $timezone),
                    'calendar' => $item->collection->id,
                    'etag' => $item->etag,
                ];
            })
            ->schema(fn (array $arguments): array => $this->eventSchema(
                is_numeric($arguments['calendar'] ?? null) ? (int) $arguments['calendar'] : null,
                is_numeric($arguments['calendar'] ?? null) && is_string($arguments['uri'] ?? null) ? AttachmentForm::downloadUrl(AttachmentForm::CALENDAR, (int) $arguments['calendar'], $arguments['uri']) : null,
            ))
            ->action(function (array $data, array $arguments): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);
                $moved = false;

                try {
                    $item = $this->item($arguments);
                    $series = $this->series($item);
                    $apply = AttachmentForm::withFields($user, EventFields::apply(...));
                    $change = SeriesEdit::edit(
                        $series,
                        (string) ($data['scope'] ?? RecurringSeries::ALL),
                        $this->occurrenceKey($series, $arguments),
                        fn (ItemEditor $editor) => $apply($editor, $data, $timezone),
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
     * What the details panel shows, read again for the signed-in user.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{title: string, calendar: ?CollectionRef, when: string, location: string, description: string, recurring: bool, color: string, item: ?StoredItem, error: ?string, zone: ?string, attachments: array<string, array<string, mixed>>, download: ?string}
     */
    private function details(array $arguments): array
    {
        $empty = ['title' => __('Event'), 'calendar' => null, 'when' => '', 'location' => '', 'description' => '', 'recurring' => false, 'color' => EventColors::color(null), 'item' => null, 'error' => null, 'zone' => null, 'attachments' => [], 'download' => null];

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
        $eventZone = $allDay ? null : EventFields::zoneName($event->DTSTART ?? null);
        $zoneNote = null;

        if ($eventZone !== null && $start !== null && $end !== null && $eventZone !== $zone->getName()) {
            $there = new DateTimeZone($eventZone);
            $zoneNote = __('Time zone: :zone (:start – :end there)', [
                'zone' => $eventZone,
                'start' => PortalTime::time($start->setTimezone($there)),
                'end' => PortalTime::time($end->setTimezone($there)),
            ]);
        }

        return [
            'title' => $summary !== '' ? $summary : __('(No title)'),
            'calendar' => $item->collection,
            'when' => $start === null ? '' : $this->when($start, $end ?? $start, $allDay),
            'location' => isset($event->LOCATION) ? (string) $event->LOCATION : '',
            'description' => isset($event->DESCRIPTION) ? (string) $event->DESCRIPTION : '',
            'recurring' => $recurring,
            'color' => EventColors::eventColor(EventFields::rawColor($event), $item->collection->color),
            'item' => $item,
            'error' => null,
            'zone' => $zoneNote,
            'attachments' => AttachmentForm::values($event)['attachments'],
            'download' => AttachmentForm::downloadUrl(AttachmentForm::CALENDAR, $item->collection->id, $item->uri),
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
    private function eventSchema(?int $current = null, ?string $download = null): array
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
            Select::make('timezone')->label(__('Time zone'))->visible($timed)
                ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                ->searchable()
                ->placeholder(__('Floating time'))
                ->selectablePlaceholder(false)
                ->helperText(fn (): string => __('The times above are in your time zone (:zone). The event is kept in this zone, so it stays at the same clock time there when daylight saving time changes.', ['zone' => PortalTime::timezone($this->user())])),
            TextInput::make('location')->label(__('Location'))->maxLength(255),
            Textarea::make('description')->label(__('Description'))->rows(4)->maxLength(10000),
            ...AttachmentForm::fields($download),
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
            $paint = EventColors::color($calendarColor);
            $values['color'] = $paint;
            $values['color_initial'] = $paint;
        }

        unset($values['color_custom']);

        return $values;
    }

    /**
     * The event's object as a series, read in the user's zone. Not from
     * EditsSeries: that trait carries the Tasks and Notes dialogs with it.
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
     * The saved message, followed by the unsent-invitations warning.
     */
    private function saved(string $title, int $dropped): void
    {
        $this->savedNotification($title, $dropped);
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
}
