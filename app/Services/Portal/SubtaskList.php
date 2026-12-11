<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Number;
use Sabre\VObject\Component as VComponent;
use Sabre\VObject\Component\VCalendar;
use Throwable;

/**
 * The Subtasks block of a task (PR 150): one level of
 * direct children, and the difference between the form and what was loaded.
 * Saving the difference is CalendarItemStore::saveTree.
 */
final class SubtaskList
{
    public const MAX_ROWS = 100;

    /**
     * Due at a time, then twice that gap, then Due against the date, on one line.
     * $tune adds the row rules used inside a subtask.
     *
     * @param  (callable(Field): void)|null  $tune
     */
    public static function dueLine(?callable $tune = null): Flex
    {
        $fields = [
            Toggle::make('has_time')->label(__('Due at a time'))->live()->grow(false),
            DatePicker::make('due_date')->label(__('Due'))->inlineLabel()
                ->extraFieldWrapperAttributes(['class' => 'nexusdav-due-field'])
                ->visible(fn (Get $get): bool => ! $get('has_time')),
            DateTimePicker::make('due')->label(__('Due'))->seconds(false)->inlineLabel()
                ->extraFieldWrapperAttributes(['class' => 'nexusdav-due-field'])
                ->visible(fn (Get $get): bool => (bool) $get('has_time')),
        ];

        if ($tune !== null) {
            foreach ($fields as $field) {
                $tune($field);
            }
        }

        return Flex::make($fields)->verticallyAlignCenter();
    }

    /**
     * The repeater and the hidden values Save checks.
     *
     * @return list<Component>
     */
    public static function fields(): array
    {
        $open = fn (Get $get): bool => ! self::seriesLocked($get);

        return [
            Hidden::make('subtask_snapshot')->default([]),
            Hidden::make('subtasks_capped')->default(false)->dehydrated(false),
            // The repeater draws itself, so a helper on it never reaches the dialog.
            Placeholder::make('subtasks_series')
                ->hiddenLabel()
                ->content(__('Subtasks belong to the whole series.'))
                ->visible(fn (Get $get): bool => self::seriesLocked($get)),
            Repeater::make('subtasks')
                ->label(__('Subtasks'))
                ->defaultItems(0)
                ->addActionLabel(__('Add subtask'))
                ->reorderable($open)
                ->reorderableWithButtons($open)
                ->addable($open)
                ->deletable($open)
                ->disabled(fn (Get $get): bool => ! $open($get))
                ->dehydrated($open)
                ->schema([
                    TextInput::make('title')
                        ->label(__('Title'))
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->extraInputAttributes(fn (Get $get): array => self::flag($get('done')) ? ['class' => 'line-through'] : []),
                    self::dueLine(function (Field $field): void {
                        $field
                            ->disabled(fn (Get $get): bool => (bool) $get('recurring'))
                            ->dehydrated(fn (Get $get): bool => ! (bool) $get('recurring'));
                    }),
                    Textarea::make('description')->label(__('Description'))->rows(1)->maxLength(10000),
                    // The header icon toggles this. Save writes it. A recurring subtask leaves it as stored.
                    Hidden::make('done')
                        ->default(false)
                        ->disabled(fn (Get $get): bool => (bool) $get('recurring'))
                        ->dehydrated(fn (Get $get): bool => ! (bool) $get('recurring')),
                    Hidden::make('uid')->default(''),
                    Hidden::make('uri')->default(''),
                    Hidden::make('etag')->default(''),
                    Hidden::make('recurring')->default(false),
                    Hidden::make('descendants')->default(0),
                    Placeholder::make('deeper')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => (int) $get('descendants') > 0)
                        ->content(fn (Get $get): string => trans_choice(':count subtask|:count subtasks', (int) $get('descendants'), ['count' => (int) $get('descendants')])),
                ])
                ->extraItemActions([
                    self::markCompleteAction(),
                ])
                ->deleteAction(function (Action $action): Action {
                    return $action
                        ->requiresConfirmation()
                        ->modalHeading(function (array $arguments, Repeater $component): string {
                            $state = self::itemState($component, $arguments['item'] ?? null);
                            $name = filled($state['title'] ?? null) ? (string) $state['title'] : __('(No title)');

                            return __('Delete ":name"?', ['name' => $name]);
                        })
                        ->modalDescription(function (array $arguments, Repeater $component): string {
                            $count = (int) (self::itemState($component, $arguments['item'] ?? null)['descendants'] ?? 0);

                            return $count === 0
                                ? __('The task is deleted on every device.')
                                : trans_choice('The task and its :count subtask are deleted on every device.|The task and its :count subtasks are deleted on every device.', $count, ['count' => $count]);
                        });
                }),
            Placeholder::make('subtasks_cap')
                ->hiddenLabel()
                ->content(fn (): string => __('Only the first :count subtasks are shown.', ['count' => Number::format(self::MAX_ROWS)]))
                ->visible(fn (Get $get): bool => (bool) $get('subtasks_capped')),
        ];
    }

    /**
     * The dialog's subtask rows for this parent, at most MAX_ROWS, in the
     * order children() gives. The snapshot is what Save may delete from.
     *
     * @return array{subtasks: list<array<string, mixed>>, subtask_snapshot: list<array{uri: string, etag: string}>, subtasks_capped: bool}
     */
    public static function fill(User $user, int $calendarId, string $parentUid, string $timezone): array
    {
        $empty = ['subtasks' => [], 'subtask_snapshot' => [], 'subtasks_capped' => false];

        if ($parentUid === '') {
            return $empty;
        }

        $children = app(PortalTasks::class)->children($calendarId, $parentUid);
        $shown = array_slice($children, 0, self::MAX_ROWS);
        $stored = app(CalendarItemReader::class)->getMany($user, $calendarId, array_map(static fn (ChildRef $child): string => $child->uri, $shown));
        $rows = [];
        $snapshot = [];

        foreach ($shown as $child) {
            $item = $stored[$child->uri] ?? null;

            if ($item === null) {
                continue;
            }

            $task = TaskFields::task($item->calendar());

            if ($task === null) {
                continue;
            }

            $rows[] = [
                ...TaskFields::read($task, $timezone),
                'done' => TaskFields::done($task),
                'uid' => $child->uid,
                'uri' => $child->uri,
                'etag' => $child->etag,
                'recurring' => $child->recurring,
                'descendants' => $child->descendants,
            ];
            $snapshot[] = ['uri' => $child->uri, 'etag' => $child->etag];
        }

        return [
            'subtasks' => $rows,
            'subtask_snapshot' => $snapshot,
            'subtasks_capped' => count($children) > self::MAX_ROWS,
        ];
    }

    /**
     * What saveTree should write. A URI that was not loaded is ignored.
     *
     * @return array{updates: list<array{uri: string, etag: string, data: string}>, creates: list<VCalendar>, deletes: list<array{uri: string, etag: string}>, loaded: list<array{uri: string, etag: string}>}
     */
    public static function diff(User $user, int $calendarId, ?string $parentUid, mixed $rows, mixed $snapshot, string $timezone): array
    {
        $loaded = self::snapshot($snapshot);
        $byUri = [];

        foreach ($loaded as $item) {
            if (! isset($byUri[$item['uri']])) {
                $byUri[$item['uri']] = $item['etag'];
            }
        }

        $kept = [];
        $seen = [];

        foreach (self::rows($rows) as $row) {
            $uri = trim((string) ($row['uri'] ?? ''));
            $known = $uri !== '' && isset($byUri[$uri]);

            if ($uri !== '' && ! $known) {
                continue;
            }

            if ($known && isset($seen[$uri])) {
                continue;
            }

            $title = trim((string) ($row['title'] ?? ''));

            if ($title === '') {
                if ($known || self::otherFilled($row)) {
                    throw new InvalidItem('A subtask needs a title.');
                }

                continue;
            }

            if ($known) {
                $seen[$uri] = true;
            }

            $kept[] = ['row' => $row, 'uri' => $known ? $uri : null];
        }

        $submitted = [];
        $added = false;

        foreach ($kept as $item) {
            if ($item['uri'] === null) {
                $added = true;
            } else {
                $submitted[] = $item['uri'];
            }
        }

        $submittedSet = array_fill_keys($submitted, true);
        $openedRemaining = [];

        foreach ($loaded as $item) {
            if (isset($submittedSet[$item['uri']]) && ! in_array($item['uri'], $openedRemaining, true)) {
                $openedRemaining[] = $item['uri'];
            }
        }

        // Existing URIs keep their relative order when a new row is only
        // moved among them, so a new row that is not left at the end counts
        // as a reorder too. Otherwise it would sort by title or CREATED.
        $reordered = $submitted !== $openedRemaining || self::insertedAhead($kept);
        $anySorted = ! $reordered && $added && is_string($parentUid) && $parentUid !== '' && ItemIndex::query()
            ->where('calendar_id', $calendarId)
            ->ofKind(ItemIndex::TASK)
            ->where('parent_uid', $parentUid)
            ->where('uid', '!=', $parentUid)
            ->whereIn('uri', $submitted)
            ->whereNotNull('sort_order')
            ->exists();
        $number = $reordered || ($added && $anySorted);
        $updates = [];
        $creates = [];
        $position = 0;
        $bodies = self::storedCalendars($user, $calendarId, $submitted);

        foreach ($kept as $item) {
            $sort = $number ? $position : null;
            $position++;
            $row = $item['row'];

            if ($item['uri'] === null) {
                $creates[] = self::newChild($row, $timezone, $number, $sort);

                continue;
            }

            $data = self::childBody($user, $calendarId, $item['uri'], $row, $timezone, $number, $sort, $bodies[$item['uri']] ?? null);

            if ($data !== null) {
                $updates[] = ['uri' => $item['uri'], 'etag' => $byUri[$item['uri']], 'data' => $data];
            }
        }

        $deletes = [];

        foreach ($loaded as $item) {
            if (! isset($submittedSet[$item['uri']])) {
                $deletes[] = $item;
            }
        }

        return ['updates' => $updates, 'creates' => $creates, 'deletes' => $deletes, 'loaded' => $loaded];
    }

    /**
     * The sentence in a recurring item's delete dialog. Subtasks go only
     * when the chosen scope deletes the whole series.
     *
     * @param  callable(): RecurringSeries  $series
     */
    public static function recurringDeleteNotice(callable $series, int $count, string $choice): Placeholder
    {
        return Placeholder::make('subtask_delete')
            ->hiddenLabel()
            ->content(function (Get $get) use ($series, $count, $choice): string {
                try {
                    $deletes = self::scopeDeletesSubtasks($series(), (string) ($get('scope') ?? RecurringSeries::ALL), $get('occurrence'));
                } catch (Throwable) {
                    $deletes = true;
                }

                return $deletes
                    ? trans_choice($choice, $count, ['count' => $count])
                    : __('Subtasks belong to the whole series.');
            });
    }

    /**
     * Whether this scope removes the subtasks. A scope that is not the
     * whole series leaves them. An unusable occurrence is reported as a
     * whole delete, so the dialog does not promise they stay.
     */
    public static function scopeDeletesSubtasks(RecurringSeries $series, string $scope, mixed $occurrence): bool
    {
        if (! $series->isRecurring()) {
            return true;
        }

        $key = (is_string($occurrence) || is_int($occurrence)) && (string) $occurrence !== '' ? (string) $occurrence : null;

        try {
            return SeriesEdit::scope($series, $scope, $key) === RecurringSeries::ALL;
        } catch (InvalidItem) {
            return true;
        }
    }

    /**
     * Bodies of the rows this save may change, one read for the set.
     *
     * @param  list<string>  $uris
     * @return array<string, VCalendar>
     */
    private static function storedCalendars(User $user, int $calendarId, array $uris): array
    {
        $calendars = [];

        foreach (app(CalendarItemReader::class)->getMany($user, $calendarId, $uris) as $uri => $stored) {
            $calendars[$uri] = $stored->calendar();
        }

        return $calendars;
    }

    /**
     * Whether a new row sits ahead of an existing one. Left at the end, a
     * new row has no position of its own.
     *
     * @param  list<array{row: array<string, mixed>, uri: ?string}>  $kept
     */
    private static function insertedAhead(array $kept): bool
    {
        $sawNew = false;

        foreach ($kept as $item) {
            if ($item['uri'] === null) {
                $sawNew = true;
            } elseif ($sawNew) {
                return true;
            }
        }

        return false;
    }

    private static function seriesLocked(Get $get): bool
    {
        return (bool) $get('recurring') && (string) $get('scope') !== RecurringSeries::ALL;
    }

    /**
     * The same green check as the tasks table, in the item header before Delete.
     * Clicking it only changes this row. Save writes the task.
     */
    private static function markCompleteAction(): Action
    {
        return Action::make('toggleComplete')
            ->label(function (array $arguments, Repeater $component): string {
                $state = self::itemState($component, $arguments['item'] ?? null);
                $title = trim((string) ($state['title'] ?? ''));
                $name = $title !== '' ? $title : __('(No title)');

                return self::flag($state['done'] ?? false)
                    ? __('Reopen ":title"', ['title' => $name])
                    : __('Mark complete ":title"', ['title' => $name]);
            })
            ->icon(function (array $arguments, Repeater $component): string {
                return self::itemDone($component, $arguments['item'] ?? null)
                    ? 'heroicon-o-arrow-uturn-left'
                    : 'heroicon-o-check-circle';
            })
            ->color(function (array $arguments, Repeater $component): string {
                return self::itemDone($component, $arguments['item'] ?? null) ? 'gray' : 'success';
            })
            ->visible(fn (Repeater $component): bool => ! $component->isDisabled())
            ->disabled(function (array $arguments, Repeater $component): bool {
                return self::flag(self::itemState($component, $arguments['item'] ?? null)['recurring'] ?? false);
            })
            ->action(function (array $arguments, Repeater $component): void {
                $key = $arguments['item'] ?? null;
                $items = $component->getRawState();

                if (! is_string($key) || ! is_array($items) || ! isset($items[$key]) || ! is_array($items[$key])) {
                    return;
                }

                if (self::flag($items[$key]['recurring'] ?? false)) {
                    return;
                }

                $items[$key]['done'] = ! self::flag($items[$key]['done'] ?? false);
                $component->rawState($items);
                $component->callAfterStateUpdated();
                $component->shouldPartiallyRenderAfterActionsCalled() ? $component->partiallyRender() : null;
            });
    }

    /**
     * @return array<string, mixed>
     */
    private static function itemState(Repeater $component, mixed $key): array
    {
        if (! is_string($key) || $key === '') {
            return [];
        }

        return $component->getItemStateSnapshot($key);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $list = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $list[] = $row;
            }
        }

        return $list;
    }

    /**
     * @return list<array{uri: string, etag: string}>
     */
    private static function snapshot(mixed $snapshot): array
    {
        if (is_string($snapshot)) {
            $decoded = json_decode($snapshot, true);
            $snapshot = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($snapshot)) {
            return [];
        }

        $list = [];

        foreach ($snapshot as $row) {
            if (! is_array($row) || ! isset($row['uri'])) {
                continue;
            }

            $uri = trim((string) $row['uri']);

            if ($uri === '') {
                continue;
            }

            $list[] = ['uri' => $uri, 'etag' => (string) ($row['etag'] ?? '')];
        }

        return $list;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function otherFilled(array $row): bool
    {
        return trim((string) ($row['description'] ?? '')) !== ''
            || self::present($row['due'] ?? null)
            || self::present($row['due_date'] ?? null)
            || self::flag($row['done'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function newChild(array $row, string $timezone, bool $number, ?int $sort): VCalendar
    {
        $calendar = TaskFields::create($row, $timezone);

        if (self::flag($row['done'] ?? false)) {
            TaskFields::complete(ItemEditor::forCalendar($calendar), true);
        }

        if ($number && $sort !== null) {
            TaskFields::writeSort(ItemEditor::forCalendar($calendar), $sort);
        }

        return $calendar;
    }

    /**
     * The new body, or null when the stored child already matches the row.
     * $calendar is the body already read for this save, when there is one.
     *
     * @param  array<string, mixed>  $row
     */
    private static function childBody(User $user, int $calendarId, string $uri, array $row, string $timezone, bool $number, ?int $sort, ?VCalendar $calendar = null): ?string
    {
        $calendar ??= app(CalendarItemReader::class)->get($user, $calendarId, $uri)->calendar();
        $task = TaskFields::task($calendar);

        if ($task === null) {
            throw new NotFound;
        }

        $current = TaskFields::read($task, $timezone);
        $recurring = TaskFields::isRecurring($calendar);
        $titleChanged = trim($current['title']) !== trim((string) ($row['title'] ?? ''));
        $descriptionChanged = trim($current['description']) !== trim((string) ($row['description'] ?? ''));
        $dueChanged = ! $recurring && ! self::sameDue($current, $row);
        $done = self::flag($row['done'] ?? false);
        $doneChanged = ! $recurring && TaskFields::done($task) !== $done;
        $sortChanged = $number && TaskFields::sortOrder($task) !== $sort;

        if (! $titleChanged && ! $descriptionChanged && ! $dueChanged && ! $doneChanged && ! $sortChanged) {
            return null;
        }

        if ($recurring) {
            return self::recurringBody($calendar, $row, $timezone, $titleChanged || $descriptionChanged, $sortChanged, $sort);
        }

        $editor = ItemEditor::forCalendar($calendar);

        if ($titleChanged || $descriptionChanged || $dueChanged) {
            // A title or description edit leaves DUE and DURATION as stored.
            TaskFields::apply($editor, $row, $timezone, $dueChanged);
        }

        if ($doneChanged) {
            TaskFields::complete($editor, $done);
        }

        if ($sortChanged && $sort !== null) {
            TaskFields::writeSort($editor, $sort);
        }

        $editor->touch();

        return $editor->serialize();
    }

    /**
     * A recurring child's title and description go through the series, so
     * its overrides follow. The sort number is set on the main component
     * afterwards and does not ask for a second touch when the series edit
     * already touched it. Due and completion are not taken from the row.
     *
     * @param  array<string, mixed>  $row
     */
    private static function recurringBody(VCalendar $calendar, array $row, string $timezone, bool $textChanged, bool $sortChanged, ?int $sort): string
    {
        if ($textChanged) {
            $series = new RecurringSeries($calendar, 'VTODO', new DateTimeZone($timezone));
            SeriesEdit::edit(
                $series,
                RecurringSeries::ALL,
                null,
                function (ItemEditor $editor) use ($row): void {
                    $editor->set('SUMMARY', trim((string) ($row['title'] ?? '')));
                    $editor->set('DESCRIPTION', trim((string) ($row['description'] ?? '')));
                },
                // SeriesEdit passes the component and the shown fields. The
                // repeat rule is not part of this edit, so the answer is no.
                static fn (VComponent $component, ?array $shown): bool => false,
            );

            if ($sortChanged && $sort !== null) {
                TaskFields::writeSort(ItemEditor::forCalendar($series->calendar), $sort);
            }

            return ItemEditor::forCalendar($series->calendar)->serialize();
        }

        $editor = ItemEditor::forCalendar($calendar);

        if ($sort !== null) {
            TaskFields::writeSort($editor, $sort);
        }

        $editor->touch();

        return $editor->serialize();
    }

    /**
     * @param  array{title: string, has_time: bool, due: ?string, due_date: ?string, description: string}  $stored
     * @param  array<string, mixed>  $row
     */
    public static function sameDue(array $stored, array $row): bool
    {
        $storedTimed = (bool) $stored['has_time'];
        $rowTimed = self::flag($row['has_time'] ?? false);
        $storedValue = $storedTimed ? ($stored['due'] ?? null) : ($stored['due_date'] ?? null);
        $rowValue = $rowTimed ? ($row['due'] ?? null) : ($row['due_date'] ?? null);

        if (! self::present($storedValue) && ! self::present($rowValue)) {
            return true;
        }

        if ($storedTimed !== $rowTimed || ! self::present($storedValue) || ! self::present($rowValue)) {
            return false;
        }

        return $rowTimed
            ? self::minute($storedValue) === self::minute($rowValue)
            : self::day($storedValue) === self::day($rowValue);
    }

    private static function present(mixed $value): bool
    {
        if ($value instanceof DateTimeInterface) {
            return true;
        }

        return is_string($value) && trim($value) !== '';
    }

    private static function minute(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return substr(trim($value), 0, 16);
    }

    private static function day(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->format('Y-m-d');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return substr(trim($value), 0, 10);
    }

    private static function itemDone(Repeater $component, mixed $key): bool
    {
        return self::flag(self::itemState($component, $key)['done'] ?? false);
    }

    private static function flag(mixed $value): bool
    {
        if (is_bool($value) || is_int($value)) {
            return $value === true || $value === 1;
        }

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }
}
