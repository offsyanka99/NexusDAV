<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\Calendar\EditsSeries;
use App\Portal\Calendar\RepeatForm;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalTasks;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use App\Services\Portal\TaskFields;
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
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\HtmlString;
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * The Tasks app (PR 56): the tasks of every calendar the user sees that
 * holds tasks, from item_index, with subtasks under their parent. Tasks are
 * created, edited, completed and deleted through CalendarItemStore; every
 * action reads the task again for the signed-in user (Decision 10). A
 * recurring task is edited and deleted for one occurrence, the following
 * ones or all (PR 78), and completed in a task app.
 */
class Tasks extends PortalPage implements HasTable
{
    use EditsSeries;
    use InteractsWithTable;

    protected static ?string $slug = 'tasks';

    public function getTitle(): string
    {
        return __('Tasks');
    }

    protected function searchLabel(): string
    {
        return __('Search tasks');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters, ?string $search, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($filters ?? [], $search, (int) $page, (int) $recordsPerPage))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading(fn (): string => $this->lists() === [] ? __('No task lists') : __('No tasks'))
            ->emptyStateDescription(fn (): ?string => $this->lists() === [] ? __('Create a calendar that holds tasks in Calendar, or let a task app create one.') : null)
            ->columns([
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->formatStateUsing(fn (string $state, array $record): HtmlString => new HtmlString(
                        ($record['depth'] > 0 ? '<span aria-hidden="true" style="display:inline-block;width:'.(($record['depth'] - 1) * 1.25 + 0.25).'rem"></span><span aria-hidden="true" class="text-gray-400">↳ </span>' : '')
                        .'<span class="'.($record['done'] ? 'line-through text-gray-500' : '').'">'.e($state).'</span>'
                        .($record['recurring'] ? ' <span class="text-xs text-gray-500">('.e(__('Recurring')).')</span>' : ''),
                    ))
                    ->wrap(),
                TextColumn::make('due')
                    ->label(__('Due'))
                    ->state(fn (array $record): ?string => $record['due'] === null ? null : ($record['dueHasTime'] ? PortalTime::dateTime($record['due']) : PortalTime::date($record['due'])))
                    ->placeholder('—')
                    ->color(fn (array $record): ?string => $record['overdue'] ? 'danger' : null)
                    ->icon(fn (array $record): ?string => $record['overdue'] ? 'heroicon-m-exclamation-circle' : null)
                    ->tooltip(fn (array $record): ?string => $record['overdue'] ? __('Overdue') : null),
                TextColumn::make('percent')
                    ->label(__('Complete'))
                    ->state(fn (array $record): ?string => $record['percent'] === null ? null : $record['percent'].' %')
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'COMPLETED' => __('Completed'),
                        'IN-PROCESS' => __('In progress'),
                        'CANCELLED' => __('Cancelled'),
                        default => __('Open'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'COMPLETED' => 'success',
                        'IN-PROCESS' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('list')
                    ->label(__('List'))
                    ->state(fn (array $record): string => $record['calendar']->name),
            ])
            ->filters([
                SelectFilter::make('list')
                    ->label(__('List'))
                    ->options(fn (): array => $this->listOptions($this->lists())),
                Filter::make('completed')
                    ->label(__('Show completed'))
                    ->toggle(),
            ])
            ->headerActions([
                $this->createTaskAction(),
                Action::make('trash')->label(__('Trash'))->icon('heroicon-o-trash')->color('gray')->url(fn (): string => TasksTrash::getUrl()),
            ])
            ->recordActions([
                $this->toggleCompleteAction(),
                $this->addSubtaskAction(),
                $this->editTaskAction(),
                $this->deleteTaskAction(),
            ]);
    }

    public function createTaskAction(): Action
    {
        return Action::make('createTask')
            ->label(__('New task'))
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->writableLists() !== [])
            ->modalHeading(__('New task'))
            ->modalSubmitActionLabel(__('Create'))
            ->fillForm(fn (): array => [...RepeatRule::read(null, PortalTime::timezone($this->user())), 'recurring' => false, 'list' => $this->writableLists()[0]->id ?? null, 'has_time' => false])
            ->schema(fn (): array => [...$this->taskSchema(true), ...RepeatForm::fields()])
            ->action(function (array $data): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);

                try {
                    $calendar = TaskFields::create($data, $timezone);
                    $task = TaskFields::task($calendar);

                    if ($task !== null) {
                        RepeatRule::apply($task, $data, $timezone);
                    }

                    app(CalendarItemStore::class)->createFromForm($user, (int) $data['list'], $calendar);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal task created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Task created'))->send();
            });
    }

    public function addSubtaskAction(): Action
    {
        return Action::make('addSubtask')
            ->label(__('Add subtask'))
            ->icon('heroicon-o-plus-circle')
            ->iconButton()
            ->visible(fn (array $record): bool => $record['calendar']->isWritable() && filled($record['uid']))
            ->modalHeading(fn (array $record): string => __('New subtask of ":title"', ['title' => $record['title']]))
            ->modalSubmitActionLabel(__('Create'))
            ->fillForm(['has_time' => false])
            ->schema(fn (): array => $this->taskSchema(false))
            ->action(function (array $data, array $record): void {
                $user = $this->user();

                try {
                    $parent = TaskFields::task($this->item($record)->calendar());
                    $uid = $parent !== null && isset($parent->UID) ? (string) $parent->UID : throw new NotFound;
                    app(CalendarItemStore::class)->createFromForm($user, (int) $record['calendar']->id, TaskFields::create($data, PortalTime::timezone($user), $uid));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal task created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Subtask created'))->send();
            });
    }

    public function editTaskAction(): Action
    {
        return Action::make('editTask')
            ->label(__('Edit'))
            ->icon('heroicon-o-pencil-square')
            ->iconButton()
            ->visible(fn (array $record): bool => $record['calendar']->isWritable())
            ->modalHeading(__('Edit task'))
            ->modalSubmitActionLabel(__('Save'))
            ->fillForm(function (array $record): array {
                try {
                    $item = $this->item($record);
                    $series = $this->series($item);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                $key = $this->defaultKey($series);

                return [
                    ...$this->itemValues($series, $key),
                    ...RepeatForm::values($series, $key, PortalTime::timezone($this->user())),
                    'list' => $item->collection->id,
                    'subtask' => app(PortalTasks::class)->hasParent($item->collection->id, $item->uri),
                    'etag' => $item->etag,
                ];
            })
            ->schema(fn (array $record): array => [
                ...$this->taskSchema(true, editing: true),
                $this->occurrenceField($record),
                RepeatForm::scope(),
                ...RepeatForm::fields(),
                Hidden::make('subtask'),
                Hidden::make('etag'),
            ])
            ->action(function (array $data, array $record): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);
                $moved = false;

                try {
                    $item = $this->item($record);
                    $series = $this->series($item);
                    $change = SeriesEdit::edit(
                        $series,
                        (string) ($data['scope'] ?? RecurringSeries::ALL),
                        $this->chosenKey($series, $data),
                        fn (ItemEditor $editor) => TaskFields::apply($editor, $data, $timezone),
                        fn (VComponent $task, ?array $shown): bool => RepeatRule::apply($task, $data, $timezone, $shown),
                    );
                    $target = is_numeric($data['list'] ?? null) ? (int) $data['list'] : $item->collection->id;
                    $etag = (string) ($data['etag'] ?? '');

                    if ($target !== $item->collection->id && ! $change['whole']) {
                        throw new InvalidItem('Only the whole series moves to another calendar.');
                    }

                    if ($change['next'] !== null) {
                        app(CalendarItemStore::class)->split($user, $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
                    } elseif ($target === $item->collection->id) {
                        app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $change['data'], $etag);
                    } else {
                        $this->move($item, $target, $etag, $change['data']);
                        $moved = true;
                    }
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                PortalLog::info($moved ? 'Portal task moved' : 'Portal task changed', ['username' => $user->username]);
                $this->savedNotification($moved ? __('Task moved') : __('Task saved'), $change['dropped']);
            });
    }

    public function toggleCompleteAction(): Action
    {
        return Action::make('toggleComplete')
            ->label(fn (array $record): string => $record['done'] ? __('Reopen') : __('Mark complete'))
            ->icon(fn (array $record): string => $record['done'] ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-check-circle')
            ->color(fn (array $record): string => $record['done'] ? 'gray' : 'success')
            ->iconButton()
            ->visible(fn (array $record): bool => $record['calendar']->isWritable() && ! $record['recurring'])
            ->action(function (array $record): void {
                $user = $this->user();

                try {
                    $item = $this->editableItem($record);
                    $editor = ItemEditor::forCalendar($item->calendar());
                    TaskFields::complete($editor, ! $record['done']);
                    $editor->touch();
                    app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $editor->serialize(), $item->etag);
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                Notification::make()->success()->title($record['done'] ? __('Task reopened') : __('Task completed'))->send();
            });
    }

    public function deleteTaskAction(): Action
    {
        return Action::make('deleteTask')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->iconButton()
            ->visible(fn (array $record): bool => $record['calendar']->isWritable())
            ->requiresConfirmation()
            ->modalHeading(fn (array $record): string => __('Delete ":name"?', ['name' => $record['title']]))
            ->modalDescription(function (array $record): string {
                $count = filled($record['uid']) ? count(app(PortalTasks::class)->descendants((int) $record['calendar']->id, (string) $record['uid'])) : 0;

                return $count === 0
                    ? __('The task is deleted on every device.')
                    : trans_choice('The task and its :count subtask are deleted on every device.|The task and its :count subtasks are deleted on every device.', $count, ['count' => $count]);
            })
            ->fillForm(function (array $record): array {
                try {
                    $series = $this->series($this->item($record));
                } catch (Throwable) {
                    return [];
                }

                return RepeatForm::values($series, $this->defaultKey($series), PortalTime::timezone($this->user()));
            })
            ->schema(fn (array $record): array => $record['recurring'] ? [
                Hidden::make('series'),
                Hidden::make('recurring'),
                $this->occurrenceField($record, refill: false),
                RepeatForm::scope()->label(__('Delete')),
            ] : [])
            ->action(function (array $data, array $record): void {
                $user = $this->user();
                $store = app(CalendarItemStore::class);
                $reader = app(CalendarItemReader::class);

                try {
                    $item = $this->item($record);
                    $series = $this->series($item);
                    $left = SeriesEdit::delete($series, (string) ($data['scope'] ?? RecurringSeries::ALL), $this->chosenKey($series, $data));

                    if ($left !== null) {
                        $store->update($user, $item->collection->id, $item->uri, $left, $item->etag);
                        Notification::make()->success()->title(__('Task deleted'))->send();

                        return;
                    }

                    $task = TaskFields::task($item->calendar());
                    $uid = $task !== null && isset($task->UID) ? (string) $task->UID : null;

                    // Subtasks first, deepest first, so none is left without its parent;
                    // the whole tree goes in one step or not at all.
                    $items = [];

                    foreach ($uid === null ? [] : app(PortalTasks::class)->descendants($item->collection->id, $uid) as $uri) {
                        $child = $reader->get($user, $item->collection->id, $uri);
                        $items[] = ['uri' => $child->uri, 'etag' => $child->etag];
                    }

                    $items[] = ['uri' => $item->uri, 'etag' => $item->etag];
                    $store->deleteMany($user, $item->collection->id, $items);
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                PortalLog::info('Portal task deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Task deleted'))->send();
            });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function records(array $filters, ?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $list = $filters['list']['value'] ?? null;
        $rows = app(PortalTasks::class)->rows(
            $this->user(),
            is_numeric($list) ? (int) $list : null,
            (bool) ($filters['completed']['isActive'] ?? false),
            $search,
        );
        $keyed = [];

        foreach (array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage) as $row) {
            $keyed[(string) $row['id']] = $row;
        }

        return new LengthAwarePaginator($keyed, count($rows), $perPage, max(1, $page));
    }

    /**
     * @return list<Component>
     */
    private function taskSchema(bool $withList, bool $editing = false): array
    {
        $timed = fn (Get $get): bool => (bool) $get('has_time');
        $dated = fn (Get $get): bool => ! $get('has_time');
        $subtask = fn (Get $get): bool => $editing && (bool) $get('subtask');

        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            Toggle::make('has_time')->label(__('Due at a time'))->live(),
            DatePicker::make('due_date')->label(__('Due'))->visible($dated),
            DateTimePicker::make('due')->label(__('Due'))->seconds(false)->visible($timed),
            Textarea::make('description')->label(__('Description'))->rows(4)->maxLength(10000),
            // A new subtask goes to its parent's list. Another list on edit
            // moves the task with its subtasks (PR 77); a subtask moves with its parent.
            Select::make('list')->label(__('List'))->options(fn (): array => $this->listOptions($this->writableLists()))
                ->required(fn (Get $get): bool => ! $subtask($get))->selectablePlaceholder(false)->visible($withList)
                ->disabled($subtask)->helperText(fn (Get $get): ?string => $subtask($get) ? __('A subtask moves with its parent task.') : null),
        ];
    }

    /**
     * @param  list<CollectionRef>  $lists
     * @return array<int, string>
     */
    private function listOptions(array $lists): array
    {
        $options = [];

        foreach ($lists as $ref) {
            $options[$ref->id] = $ref->name;
        }

        return $options;
    }

    /**
     * The task of a table row, read again for the signed-in user.
     *
     * @param  array<string, mixed>  $record
     */
    private function item(array $record): StoredItem
    {
        return app(CalendarItemReader::class)->get($this->user(), (int) $record['calendar']->id, (string) $record['uri']);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function editableItem(array $record): StoredItem
    {
        $item = $this->item($record);

        if (TaskFields::isRecurring($item->calendar())) {
            throw new InvalidItem('Complete a recurring task in a task app.');
        }

        return $item;
    }

    protected function seriesComponent(): string
    {
        return 'VTODO';
    }

    protected function itemValues(RecurringSeries $series, ?string $key): array
    {
        $task = $key !== null ? $series->instance($key) : TaskFields::task($series->calendar);

        return $task === null ? [] : TaskFields::read($task, PortalTime::timezone($this->user()));
    }

    /**
     * Moves the task, with its edit, and its subtasks at every depth to
     * another list in one step. A subtask alone is refused: it would lose
     * its parent.
     */
    private function move(StoredItem $item, int $target, string $etag, string $data): void
    {
        $user = $this->user();
        $tasks = app(PortalTasks::class);

        if ($tasks->hasParent($item->collection->id, $item->uri)) {
            throw new InvalidItem('A subtask moves with its parent task.');
        }

        $task = TaskFields::task($item->calendar());
        $uid = $task !== null && isset($task->UID) ? (string) $task->UID : null;
        $items = [['uri' => $item->uri, 'etag' => $etag, 'data' => $data]];

        foreach ($uid === null ? [] : $tasks->descendants($item->collection->id, $uid) as $uri) {
            $child = app(CalendarItemReader::class)->get($user, $item->collection->id, $uri);
            $items[] = ['uri' => $child->uri, 'etag' => $child->etag];
        }

        app(CalendarItemStore::class)->move($user, $item->collection->id, $target, $items);
    }

    private function refusal(Throwable $exception): void
    {
        if (! $exception instanceof ChangedElsewhere) {
            $this->notifyFailure($exception);

            return;
        }

        PortalErrors::notification($exception)
            ->actions([Action::make('reload')->label(__('Reload'))->button()->url(static::getUrl())])
            ->persistent()
            ->send();
    }

    /**
     * @return list<CollectionRef>
     */
    private function lists(): array
    {
        return app(PortalTasks::class)->lists($this->user());
    }

    /**
     * @return list<CollectionRef>
     */
    private function writableLists(): array
    {
        return array_values(array_filter($this->lists(), static fn (CollectionRef $ref): bool => $ref->isWritable()));
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
