<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\Calendar\EditsSeries;
use App\Portal\Calendar\ListsItems;
use App\Portal\Calendar\RepeatForm;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\NoteFields;
use App\Services\Portal\NoteMarkdown;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalNotes;
use App\Services\Portal\PortalTasks;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use App\Services\Portal\SubtaskList;
use App\Services\Portal\TreeWrite;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * The Notes app (PR 57): the notes (VJOURNAL) of every calendar the user
 * sees that holds notes, from item_index. Notes are created, edited and
 * deleted through CalendarItemStore; every action reads the note again for
 * the signed-in user (Decision 10). New note and Edit list one level of
 * subtasks and save them with the note through saveTree. A recurring note
 * is edited and deleted for one occurrence, the following ones or all
 * (PR 78); a note the user may not change opens read only.
 */
class Notes extends PortalPage implements HasTable
{
    use EditsSeries;
    use InteractsWithTable;
    use ListsItems;

    protected static ?string $slug = 'notes';

    /**
     * Whether the table leaves notes out; set while its records load.
     */
    private bool $capped = false;

    public function getTitle(): string
    {
        return __('Notes');
    }

    protected function searchLabel(): string
    {
        return __('Search notes');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function getFooter(): ?ViewContract
    {
        return view('filament.portal.notes.markdown');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters, ?string $search, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($filters ?? [], $search, (int) $page, (int) $recordsPerPage))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->description(fn (): ?string => $this->capped ? __('Only the first :count notes are shown.', ['count' => Number::format(PortalNotes::MAX_ITEMS)]) : null)
            ->emptyStateHeading(fn (): string => $this->lists() === [] ? __('No notebooks') : __('No notes'))
            ->emptyStateDescription(fn (): ?string => $this->lists() === [] ? __('Create a calendar that holds notes in Calendar, or let a notes app create one.') : null)
            ->recordAction(fn (array $record): string => $this->editable($record) ? 'editNote' : 'viewNote')
            ->columns([
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->formatStateUsing(fn (string $state, array $record): HtmlString => new HtmlString(
                        e($state).($record['recurring'] ? ' <span class="text-xs text-gray-500">('.e(__('Recurring')).')</span>' : ''),
                    ))
                    ->wrap(),
                TextColumn::make('date')
                    ->label(__('Date'))
                    ->state(fn (array $record): ?string => $record['date'] === null ? null : PortalTime::date($record['date']))
                    ->placeholder('—'),
                TextColumn::make('calendar')
                    ->label(__('Calendar'))
                    ->state(fn (array $record): string => $record['calendar']->name),
            ])
            ->filters([
                SelectFilter::make('list')
                    ->label(__('Calendar'))
                    ->options(fn (): array => $this->listOptions($this->lists())),
            ])
            ->headerActions([
                $this->createNoteAction(),
                Action::make('trash')->label(__('Trash'))->icon('heroicon-o-trash')->color('gray')->url(fn (): string => NotesTrash::getUrl()),
            ])
            ->recordActions([
                $this->viewNoteAction(),
                $this->editNoteAction(),
                $this->deleteNoteAction(),
            ]);
    }

    public function createNoteAction(): Action
    {
        return Action::make('createNote')
            ->label(__('New note'))
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->writableLists() !== [])
            ->modalHeading(__('New note'))
            ->modalSubmitActionLabel(__('Create'))
            ->modalWidth(Width::FiveExtraLarge)
            ->fillForm(function (): array {
                $list = $this->writableLists()[0]->id ?? null;

                return [
                    ...RepeatRule::read(null, PortalTime::timezone($this->user())),
                    'recurring' => false,
                    'list' => $list,
                    'subtasks' => [],
                    'subtask_snapshot' => [],
                    'subtasks_capped' => false,
                    'subtasks_writable' => $this->listTakesTasks(is_int($list) ? $list : null),
                ];
            })
            ->schema(fn (): array => [...$this->noteSchema(true, creating: true), ...RepeatForm::fields()])
            ->action(function (array $data): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);

                try {
                    $calendar = NoteFields::create($data, $timezone);
                    $note = NoteFields::note($calendar);

                    if ($note !== null) {
                        RepeatRule::apply($note, $data, $timezone);
                    }

                    $list = (int) $data['list'];
                    $diff = SubtaskList::diff($user, $list, null, $data['subtasks'] ?? [], $data['subtask_snapshot'] ?? [], $timezone, $this->listTakesTasks($list));
                    app(CalendarItemStore::class)->saveTree($user, $list, new TreeWrite(null, $calendar, $diff['updates'], $diff['creates'], $diff['deletes'], $diff['loaded']));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal note created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Note created'))->send();
            });
    }

    public function viewNoteAction(): Action
    {
        return Action::make('viewNote')
            ->label(__('Open'))
            ->icon('heroicon-o-eye')
            ->iconButton()
            ->visible(fn (array $record): bool => ! $this->editable($record))
            ->modalHeading(fn (array $record): string => $record['title'])
            ->modalDescription(__('Read only'))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->fillForm(function (array $record): array {
                try {
                    $item = $this->item($record);
                    $note = NoteFields::note($item->calendar());
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                if ($note === null) {
                    return [];
                }

                $timezone = PortalTime::timezone($this->user());
                $uid = isset($note->UID) ? (string) $note->UID : '';

                return [
                    ...NoteFields::read($note, $timezone),
                    ...SubtaskList::fill($this->user(), $item->collection->id, $uid, $timezone),
                ];
            })
            ->schema(fn (): array => $this->noteSchema(false, editable: false))
            ->disabledSchema();
    }

    public function editNoteAction(): Action
    {
        return Action::make('editNote')
            ->label(__('Edit'))
            ->icon('heroicon-o-pencil-square')
            ->iconButton()
            ->visible(fn (array $record): bool => $this->editable($record))
            ->modalHeading(__('Edit note'))
            ->modalSubmitActionLabel(__('Save'))
            ->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (array $record): array => $this->seriesFormValues($record, function (StoredItem $item): array {
                $note = NoteFields::note($item->calendar());
                $uid = $note !== null && isset($note->UID) ? (string) $note->UID : '';

                return [
                    ...SubtaskList::fill($this->user(), $item->collection->id, $uid, PortalTime::timezone($this->user())),
                    'subtasks_writable' => $item->collection->takes('VTODO'),
                ];
            }))
            ->schema(fn (array $record): array => [
                ...$this->noteSchema(true),
                $this->occurrenceField($record),
                RepeatForm::scope(),
                ...RepeatForm::fields(),
                Hidden::make('etag'),
            ])
            ->action(function (array $data, array $record): void {
                try {
                    $item = $this->item($record);
                    $recurring = NoteFields::isRecurring($item->calendar());
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                // This occurrence and This and the following leave the form
                // scope as it is, so the subtask list is not submitted.
                // Recurrence comes from the stored item, not the hidden field.
                if ($recurring && (string) ($data['scope'] ?? RecurringSeries::ALL) !== RecurringSeries::ALL) {
                    $this->saveSeriesEdit(
                        $record,
                        $data,
                        NoteFields::apply(...),
                        function (StoredItem $item, int $target, string $etag, string $data): void {
                            app(CalendarItemStore::class)->move($this->user(), $item->collection->id, $target, [['uri' => $item->uri, 'etag' => $etag, 'data' => $data]]);
                        },
                        __('Note saved'),
                        __('Note moved'),
                        'note',
                    );

                    return;
                }

                $this->saveNoteWithSubtasks($record, $data);
            });
    }

    public function deleteNoteAction(): Action
    {
        return Action::make('deleteNote')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->iconButton()
            ->visible(fn (array $record): bool => $this->editable($record))
            ->requiresConfirmation()
            ->modalHeading(fn (array $record): string => __('Delete ":name"?', ['name' => $record['title']]))
            ->modalDescription(function (array $record): string {
                $count = $this->subtaskCount($record);

                if (($record['recurring'] ?? false) && $count > 0) {
                    return __('Subtasks are deleted only with all occurrences.');
                }

                return $count === 0
                    ? __('The note is deleted on every device.')
                    : trans_choice('The note and its :count subtask are deleted on every device.|The note and its :count subtasks are deleted on every device.', $count, ['count' => $count]);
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
                if (! ($record['recurring'] ?? false)) {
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
                        'The note and its :count subtask are deleted on every device.|The note and its :count subtasks are deleted on every device.',
                    );
                }

                return $fields;
            })
            ->action(function (array $data, array $record): void {
                $user = $this->user();

                try {
                    $item = $this->item($record);
                    $series = $this->series($item);
                    $left = SeriesEdit::delete($series, (string) ($data['scope'] ?? RecurringSeries::ALL), $this->chosenKey($series, $data));

                    if ($left !== null) {
                        app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $left, $item->etag);
                    } else {
                        $this->deleteNote($user, $item);
                    }
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                PortalLog::info('Portal note deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Note deleted'))->send();
            });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function records(array $filters, ?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $list = is_numeric($filters['list']['value'] ?? null) ? (int) $filters['list']['value'] : null;
        $notes = app(PortalNotes::class);
        $this->capped = $notes->capped($this->user(), $list, $search);

        return $this->page($notes->rows($this->user(), $list, $search), $page, $perPage);
    }

    /**
     * Preview of the text being edited, over the note's dialog. It reads and writes nothing.
     */
    private function previewTextAction(): Action
    {
        return Action::make('previewText')
            ->label(__('Preview'))
            ->icon('heroicon-m-eye')
            ->color('gray')
            ->modalHeading(fn (Get $get): string => filled($get('../title')) ? (string) $get('../title') : __('Preview'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalContent(fn (Get $get): ViewContract => view('filament.portal.notes.preview', [
                'html' => app(NoteMarkdown::class)->toHtml((string) $get('../text')),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    /**
     * @return list<Component>
     */
    private function noteSchema(bool $withList, bool $editable = true, bool $creating = false): array
    {
        $list = Select::make('list')->label(__('Calendar'))->options(fn (): array => $this->listOptions($this->writableLists()))
            ->required()->selectablePlaceholder(false)->visible($withList);

        // On create, the chosen calendar decides whether new rows can be saved.
        // On edit, the source calendar decides that, and a list change must
        // not drop the rows from the form.
        if ($creating) {
            $list->live()->afterStateUpdated(function (mixed $state, Set $set): void {
                $set('subtasks_writable', $this->listTakesTasks(is_numeric($state) ? (int) $state : null));
            });
        }

        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            $editable
                ? Textarea::make('text')->label(__('Text'))->rows(12)->maxLength(NoteMarkdown::MAX_LENGTH)
                    ->extraFieldWrapperAttributes(['x-data' => 'nexusdavNoteMarkdown()'])
                    ->aboveContent(Flex::make([View::make('filament.portal.notes.toolbar')->grow(false), $this->previewTextAction()])->verticalAlignment(VerticalAlignment::Center)->alignBetween()->grow())
                : ViewField::make('text')->label(__('Text'))->view('filament.portal.notes.rendered'),
            ...SubtaskList::fields($editable),
            // Empty: a note; with a date: a journal entry, as jtx Board tells them apart.
            DatePicker::make('date')->label(__('Date'))->helperText(__('Without a date it is a note, with a date a journal entry.')),
            // Another calendar on edit moves the note there (PR 77).
            $list,
        ];
    }

    /**
     * Saves the note and the subtasks shown with it, or nothing. An unchanged
     * note is written as stored, so editing only a subtask leaves the journal
     * byte for byte. One occurrence and this-and-the-following never reach here.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     */
    private function saveNoteWithSubtasks(array $record, array $data): void
    {
        $user = $this->user();
        $timezone = PortalTime::timezone($user);
        $moved = false;
        $dropped = 0;

        try {
            $item = $this->item($record);
            $note = NoteFields::note($item->calendar());
            $uid = $note !== null && isset($note->UID) ? (string) $note->UID : '';
            $store = app(CalendarItemStore::class);
            $target = is_numeric($data['list'] ?? null) ? (int) $data['list'] : $item->collection->id;
            $etag = (string) ($data['etag'] ?? '');

            if ($this->noteUnchanged($item, $data, $timezone)) {
                $parentData = $item->data;
            } else {
                $series = $this->series($item);
                $change = SeriesEdit::edit(
                    $series,
                    (string) ($data['scope'] ?? RecurringSeries::ALL),
                    $this->chosenKey($series, $data),
                    fn (ItemEditor $editor) => NoteFields::apply($editor, $data, $timezone),
                    fn (VComponent $component, ?array $shown): bool => RepeatRule::apply($component, $data, $timezone, $shown),
                );

                if ($target !== $item->collection->id && ! $change['whole']) {
                    throw new InvalidItem('Only the whole series moves to another calendar.');
                }

                if ($change['next'] !== null) {
                    $store->split($user, $item->collection->id, $item->uri, $etag, $change['data'], $change['next']);
                    PortalLog::info('Portal note changed', ['username' => $user->username]);
                    $this->savedNotification(__('Note saved'), $change['dropped']);

                    return;
                }

                $parentData = $change['data'];
                $dropped = $change['dropped'];
            }

            $diff = SubtaskList::diff(
                $user,
                $item->collection->id,
                $uid !== '' ? $uid : null,
                $data['subtasks'] ?? [],
                $data['subtask_snapshot'] ?? [],
                $timezone,
                $item->collection->takes('VTODO'),
            );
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

        PortalLog::info($moved ? 'Portal note moved' : 'Portal note changed', ['username' => $user->username]);
        $this->savedNotification($moved ? __('Note moved') : __('Note saved'), $dropped);
    }

    /**
     * The whole note, and its subtasks deepest first. A note with none keeps
     * the single delete. The tasks switch does not stop this.
     */
    private function deleteNote(User $user, StoredItem $item): void
    {
        $note = NoteFields::note($item->calendar());
        $uid = $note !== null && isset($note->UID) ? (string) $note->UID : '';
        $uris = $uid === '' ? [] : app(PortalTasks::class)->descendants($item->collection->id, $uid);
        $store = app(CalendarItemStore::class);

        if ($uris === []) {
            $store->delete($user, $item->collection->id, $item->uri, $item->etag);

            return;
        }

        $reader = app(CalendarItemReader::class);
        $items = [];

        foreach ($uris as $uri) {
            $child = $reader->get($user, $item->collection->id, $uri);
            $items[] = ['uri' => $child->uri, 'etag' => $child->etag];
        }

        $items[] = ['uri' => $item->uri, 'etag' => $item->etag];
        $store->deleteMany($user, $item->collection->id, $items);
    }

    /**
     * Whether the form leaves the note's title, text, date and repeat rule
     * as stored. A missing repeat field was not on screen, so it did not change.
     *
     * @param  array<string, mixed>  $data
     */
    private function noteUnchanged(StoredItem $item, array $data, string $timezone): bool
    {
        $note = NoteFields::note($item->calendar());

        if ($note === null) {
            return false;
        }

        $stored = NoteFields::read($note, $timezone);

        if (trim((string) ($data['title'] ?? '')) !== $stored['title']) {
            return false;
        }

        if (rtrim((string) ($data['text'] ?? '')) !== rtrim($stored['text'])) {
            return false;
        }

        if ($this->formDate($data['date'] ?? null) !== $stored['date']) {
            return false;
        }

        foreach (RepeatRule::read($note, $timezone) as $key => $value) {
            if (! array_key_exists($key, $data) || $this->sameRule($data[$key], $value)) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function formDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->format('Y-m-d');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->format('Y-m-d');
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
    private function subtaskCount(array $record): int
    {
        $uid = $record['uid'] ?? null;

        return is_string($uid) && $uid !== ''
            ? count(app(PortalTasks::class)->descendants((int) $record['calendar']->id, $uid))
            : 0;
    }

    private function listTakesTasks(?int $id): bool
    {
        if ($id === null) {
            return false;
        }

        foreach ($this->writableLists() as $list) {
            if ($list->id === $id) {
                return $list->takes('VTODO');
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function editable(array $record): bool
    {
        return $record['calendar']->isWritable();
    }

    protected function seriesComponent(): string
    {
        return 'VJOURNAL';
    }

    protected function itemValues(RecurringSeries $series, ?string $key): array
    {
        $note = $key !== null ? $series->instance($key) : NoteFields::note($series->calendar);

        return $note === null ? [] : NoteFields::read($note, PortalTime::timezone($this->user()));
    }

    /**
     * @return list<CollectionRef>
     */
    private function lists(): array
    {
        return app(PortalNotes::class)->lists($this->user());
    }
}
