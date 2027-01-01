<?php

namespace App\Filament\Portal;

use App\Portal\AttachmentForm;
use App\Portal\Calendar\EditsSeries;
use App\Portal\Calendar\ListsItems;
use App\Portal\Calendar\RepeatForm;
use App\Portal\EmailsItems;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\Mail\ItemMail;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalTasks;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use App\Services\Portal\SubtaskList;
use App\Services\Portal\TaskFields;
use App\Services\Portal\TreeWrite;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * The Tasks app (PR 56): the tasks of every calendar the user sees that
 * holds tasks, from item_index, with subtasks under their parent. Tasks are
 * created, edited, completed and deleted through CalendarItemStore; every
 * action reads the task again for the signed-in user (Decision 10). New
 * task and Edit list one level of subtasks and save them with the parent
 * through saveTree. A
 * recurring task is edited and deleted for one occurrence, the following
 * ones or all (PR 78), and completed in a task app.
 */
class Tasks extends PortalPage implements HasTable
{
    use EditsSeries;
    use EmailsItems;
    use InteractsWithTable;
    use ListsItems;

    protected static ?string $slug = 'tasks';

    /**
     * Whether the table leaves tasks out; set while its records load.
     */
    private bool $capped = false;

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
            ->description(fn (): ?string => $this->capped ? __('Only the first :count tasks are shown.', ['count' => Number::format(PortalTasks::MAX_ITEMS)]) : null)
            ->emptyStateHeading(fn (): string => $this->lists() === [] ? __('No task lists') : __('No tasks'))
            ->emptyStateDescription(fn (): ?string => $this->lists() === [] ? __('Create a calendar that holds tasks in Calendar, or let a task app create one.') : null)
            ->recordAction(fn (array $record): string => $record['calendar']->isWritable() ? 'editTask' : 'viewTask')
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
                $this->viewTaskAction(),
                $this->editTaskAction(),
                $this->emailItemAction('emailTask', ItemMail::TASK, 'title'),
                $this->deleteTaskAction(),
            ]);
    }

    /**
     * A task of a list the user may not change opens read only.
     */
    public function viewTaskAction(): Action
    {
        return Action::make('viewTask')
            ->label(__('Open'))
            ->icon('heroicon-o-eye')
            ->iconButton()
            ->visible(fn (array $record): bool => ! $record['calendar']->isWritable())
            ->modalHeading(fn (array $record): string => $record['title'])
            ->modalDescription(__('Read only'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->fillForm(function (array $record): array {
                try {
                    $task = TaskFields::task($this->item($record)->calendar());
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                return $task === null ? [] : [...TaskFields::read($task, PortalTime::timezone($this->user())), ...AttachmentForm::values($task)];
            })
            ->schema(fn (array $record): array => $this->taskSchema(false, download: $this->downloadUrl($record), editable: false))
            ->disabledSchema();
    }

    public function createTaskAction(): Action
    {
        return Action::make('createTask')
            ->label(__('New task'))
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->writableLists() !== [])
            ->modalHeading(__('New task'))
            ->modalSubmitActionLabel(__('Create'))
            ->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (): array => [
                ...RepeatRule::read(null, PortalTime::timezone($this->user())),
                'recurring' => false,
                'list' => $this->writableLists()[0]->id ?? null,
                'has_time' => false,
                'subtasks' => [],
                'subtask_snapshot' => [],
                'subtasks_capped' => false,
            ])
            ->schema(fn (): array => [...$this->taskSchema(true, withSubtasks: true), ...RepeatForm::fields()])
            ->action(function (array $data): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);

                try {
                    $calendar = TaskFields::create($data, $timezone);
                    AttachmentForm::apply($user, ItemEditor::forCalendar($calendar), $data);
                    $task = TaskFields::task($calendar);

                    if ($task !== null) {
                        RepeatRule::apply($task, $data, $timezone);
                    }

                    $list = (int) $data['list'];
                    $diff = SubtaskList::diff($user, $list, null, $data['subtasks'] ?? [], $data['subtask_snapshot'] ?? [], $timezone);
                    app(CalendarItemStore::class)->saveTree($user, $list, new TreeWrite(null, $calendar, $diff['updates'], $diff['creates'], $diff['deletes'], $diff['loaded']));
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
                    $calendar = TaskFields::create($data, PortalTime::timezone($user), $uid);
                    AttachmentForm::apply($user, ItemEditor::forCalendar($calendar), $data);
                    app(CalendarItemStore::class)->createFromForm($user, (int) $record['calendar']->id, $calendar);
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
            ->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (array $record): array => $this->seriesFormValues($record, function (StoredItem $item): array {
                $task = TaskFields::task($item->calendar());
                $uid = $task !== null && isset($task->UID) ? (string) $task->UID : '';

                return [
                    'subtask' => app(PortalTasks::class)->hasParent($item->collection->id, $item->uri),
                    ...SubtaskList::fill($this->user(), $item->collection->id, $uid, PortalTime::timezone($this->user())),
                ];
            }))
            ->schema(fn (array $record): array => [
                ...$this->taskSchema(true, editing: true, withSubtasks: true, download: $this->downloadUrl($record)),
                $this->occurrenceField($record),
                RepeatForm::scope(),
                ...RepeatForm::fields(),
                Hidden::make('subtask'),
                Hidden::make('etag'),
            ])
            ->action(function (array $data, array $record): void {
                try {
                    $item = $this->item($record);
                    $recurring = TaskFields::isRecurring($item->calendar());
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                // This occurrence and This and the following leave the form
                // scope as it is, so the subtask list is not submitted.
                // Recurrence comes from the stored item, not the hidden field.
                if ($recurring && (string) ($data['scope'] ?? RecurringSeries::ALL) !== RecurringSeries::ALL) {
                    $this->saveSeriesEdit($record, $data, AttachmentForm::withFields($this->user(), TaskFields::apply(...)), $this->move(...), __('Task saved'), __('Task moved'), 'task');

                    return;
                }

                $this->saveTaskWithSubtasks($record, $data);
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
                $count = $this->subtaskCount($record);

                if ($record['recurring'] && $count > 0) {
                    return __('Subtasks are deleted only with all occurrences.');
                }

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
            ->schema(function (array $record): array {
                if (! $record['recurring']) {
                    return [];
                }

                $fields = [
                    Hidden::make('series'),
                    Hidden::make('recurring'),
                    $this->occurrenceField($record, refill: false),
                    RepeatForm::scope()->label(__('Delete')),
                ];
                $count = $this->subtaskCount($record);

                if ($count > 0) {
                    $fields[] = SubtaskList::recurringDeleteNotice(
                        fn (): RecurringSeries => $this->series($this->item($record)),
                        $count,
                        'The task and its :count subtask are deleted on every device.|The task and its :count subtasks are deleted on every device.',
                    );
                }

                return $fields;
            })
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
        $list = is_numeric($filters['list']['value'] ?? null) ? (int) $filters['list']['value'] : null;
        $completed = (bool) ($filters['completed']['isActive'] ?? false);
        $tasks = app(PortalTasks::class);
        $this->capped = $tasks->capped($this->user(), $list, $completed, $search);

        return $this->page($tasks->rows($this->user(), $list, $completed, $search), $page, $perPage);
    }

    /**
     * @return list<Component>
     */
    private function taskSchema(bool $withList, bool $editing = false, bool $withSubtasks = false, ?string $download = null, bool $editable = true): array
    {
        $subtask = fn (Get $get): bool => $editing && (bool) $get('subtask');

        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            SubtaskList::dueLine(),
            Textarea::make('description')->label(__('Description'))->rows(4)->maxLength(10000),
            ...AttachmentForm::fields($download, $editable),
            ...($withSubtasks ? SubtaskList::fields() : []),
            // A new subtask goes to its parent's list. Another list on edit
            // moves the task with its subtasks (PR 77); a subtask moves with its parent.
            Select::make('list')->label(__('List'))->options(fn (): array => $this->listOptions($this->writableLists()))
                ->required(fn (Get $get): bool => ! $subtask($get))->selectablePlaceholder(false)->visible($withList)
                ->disabled($subtask)
                ->helperText(fn (Get $get): ?string => $subtask($get) ? __('A subtask moves with its parent task.') : null),
        ];
    }

    /**
     * Saves the task and the subtasks shown with it, or nothing. A subtask
     * still cannot move to another list on its own.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     */
    private function saveTaskWithSubtasks(array $record, array $data): void
    {
        $user = $this->user();
        $timezone = PortalTime::timezone($user);
        $dropped = 0;
        $moved = false;

        try {
            $item = $this->item($record);
            $task = TaskFields::task($item->calendar());
            $uid = $task !== null && isset($task->UID) ? (string) $task->UID : '';
            $store = app(CalendarItemStore::class);
            $target = is_numeric($data['list'] ?? null) ? (int) $data['list'] : $item->collection->id;
            $etag = (string) ($data['etag'] ?? '');

            if ($this->taskUnchanged($item, $data, $timezone)) {
                $parentData = $item->data;
            } else {
                $series = $this->series($item);
                $apply = AttachmentForm::withFields($user, TaskFields::apply(...));
                $change = SeriesEdit::edit(
                    $series,
                    (string) ($data['scope'] ?? RecurringSeries::ALL),
                    $this->chosenKey($series, $data),
                    fn (ItemEditor $editor) => $apply($editor, $data, $timezone),
                    fn (VComponent $component, ?array $shown): bool => RepeatRule::apply($component, $data, $timezone, $shown),
                );

                if ($target !== $item->collection->id && ! $change['whole']) {
                    throw new InvalidItem('Only the whole series moves to another calendar.');
                }

                if ($change['next'] !== null) {
                    $store->split($user, $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
                    PortalLog::info('Portal task changed', ['username' => $user->username]);
                    $this->savedNotification(__('Task saved'), $change['dropped']);

                    return;
                }

                $parentData = $change['data'];
                $dropped = $change['dropped'];
            }

            $refusal = app(PortalTasks::class)->moveRefusal($item->collection->id, $item->uri);

            if ($target !== $item->collection->id && $refusal !== null) {
                throw new InvalidItem($refusal);
            }

            $diff = SubtaskList::diff($user, $item->collection->id, $uid !== '' ? $uid : null, $data['subtasks'] ?? [], $data['subtask_snapshot'] ?? [], $timezone);
            $moved = $target !== $item->collection->id;
            $store->saveTree($user, $item->collection->id, new TreeWrite(
                ['uri' => $item->uri, 'etag' => $etag, 'data' => $parentData],
                null,
                $diff['updates'],
                $diff['creates'],
                $diff['deletes'],
                $diff['loaded'],
                $moved ? $target : null,
            ));
        } catch (Throwable $exception) {
            $this->refusal($exception);

            throw new Halt;
        }

        PortalLog::info($moved ? 'Portal task moved' : 'Portal task changed', ['username' => $user->username]);
        $this->savedNotification($moved ? __('Task moved') : __('Task saved'), $dropped);
    }

    /**
     * Whether the form leaves the task's title, due date, description,
     * repeat rule and list as stored. A missing repeat field was not on
     * screen, so it did not change. Ticking a subtask then leaves this
     * task's bytes as they were.
     *
     * @param  array<string, mixed>  $data
     */
    private function taskUnchanged(StoredItem $item, array $data, string $timezone): bool
    {
        $task = TaskFields::task($item->calendar());

        if ($task === null) {
            return false;
        }

        $stored = TaskFields::read($task, $timezone);

        if (trim((string) ($data['title'] ?? '')) !== trim($stored['title'])) {
            return false;
        }

        if (trim((string) ($data['description'] ?? '')) !== trim($stored['description'])) {
            return false;
        }

        if (! SubtaskList::sameDue($stored, $data)) {
            return false;
        }

        if (AttachmentForm::changes($data)) {
            return false;
        }

        if (array_key_exists('list', $data) && is_numeric($data['list']) && (int) $data['list'] !== $item->collection->id) {
            return false;
        }

        foreach (RepeatRule::read($task, $timezone) as $key => $value) {
            if (! array_key_exists($key, $data) || $this->sameRule($data[$key], $value)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function subtaskCount(array $record): int
    {
        $uid = $record['uid'] ?? null;

        return is_string($uid) && $uid !== ''
            ? count(app(PortalTasks::class)->descendants((int) $record['calendar']->id, $uid))
            : 0;
    }

    private function sameRule(mixed $form, mixed $stored): bool
    {
        if (is_array($stored)) {
            return is_array($form) && $form == $stored;
        }

        if (is_int($stored)) {
            return is_numeric($form) && (int) $form === $stored;
        }

        if (is_string($stored)) {
            return (string) $form === $stored;
        }

        return $form === $stored;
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

        return $task === null ? [] : [...TaskFields::read($task, PortalTime::timezone($this->user())), ...AttachmentForm::values($task)];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function downloadUrl(array $record): string
    {
        return AttachmentForm::downloadUrl(AttachmentForm::CALENDAR, (int) $record['calendar']->id, (string) $record['uri']);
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

        $refusal = $tasks->moveRefusal($item->collection->id, $item->uri);

        if ($refusal !== null) {
            throw new InvalidItem($refusal);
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

    /**
     * @return list<CollectionRef>
     */
    private function lists(): array
    {
        return app(PortalTasks::class)->lists($this->user());
    }
}
