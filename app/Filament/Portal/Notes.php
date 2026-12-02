<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\NoteFields;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalNotes;
use App\Services\Portal\StoredItem;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The Notes app (PR 57): the notes (VJOURNAL) of every calendar the user
 * sees that holds notes, from item_index. Notes are created, edited and
 * deleted through CalendarItemStore; every action reads the note again for
 * the signed-in user (Decision 10). A note the user may not change, or a
 * recurring one, opens read only.
 */
class Notes extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'notes';

    public function getTitle(): string
    {
        return __('Notes');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters, ?string $search, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($filters ?? [], $search, (int) $page, (int) $recordsPerPage))
            ->searchable()
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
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
            ->headerActions([$this->createNoteAction()])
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
            ->fillForm(fn (): array => ['list' => $this->writableLists()[0]->id ?? null])
            ->schema(fn (): array => $this->noteSchema(true))
            ->action(function (array $data): void {
                $user = $this->user();

                try {
                    app(CalendarItemStore::class)->createFromForm($user, (int) $data['list'], NoteFields::create($data, PortalTime::timezone($user)));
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
            ->modalDescription(fn (array $record): string => $record['recurring'] ? __('Recurring notes are changed in a notes app.') : __('Read only'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->fillForm(function (array $record): array {
                try {
                    $note = NoteFields::note($this->item($record)->calendar());
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                return $note === null ? [] : NoteFields::read($note, PortalTime::timezone($this->user()));
            })
            ->schema(fn (): array => $this->noteSchema(false))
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
            ->fillForm(function (array $record): array {
                try {
                    $item = $this->editableItem($record);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                $note = NoteFields::note($item->calendar());

                return [
                    ...($note === null ? [] : NoteFields::read($note, PortalTime::timezone($this->user()))),
                    'etag' => $item->etag,
                ];
            })
            ->schema(fn (): array => [...$this->noteSchema(false), Hidden::make('etag')])
            ->action(function (array $data, array $record): void {
                $user = $this->user();

                try {
                    $item = $this->editableItem($record);
                    $editor = ItemEditor::forCalendar($item->calendar());
                    NoteFields::apply($editor, $data, PortalTime::timezone($user));
                    $editor->touch();
                    app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $editor->serialize(), (string) ($data['etag'] ?? ''));
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal note changed', ['username' => $user->username]);
                Notification::make()->success()->title(__('Note saved'))->send();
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
            ->modalDescription(__('The note is deleted on every device.'))
            ->action(function (array $record): void {
                $user = $this->user();

                try {
                    $item = $this->editableItem($record);
                    app(CalendarItemStore::class)->delete($user, $item->collection->id, $item->uri, $item->etag);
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
        $list = $filters['list']['value'] ?? null;
        $rows = app(PortalNotes::class)->rows($this->user(), is_numeric($list) ? (int) $list : null, $search);
        $keyed = [];

        foreach (array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage) as $row) {
            $keyed[(string) $row['id']] = $row;
        }

        return new LengthAwarePaginator($keyed, count($rows), $perPage, max(1, $page));
    }

    /**
     * @return list<Component>
     */
    private function noteSchema(bool $withList): array
    {
        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            Textarea::make('text')->label(__('Text'))->rows(10)->maxLength(100000),
            // Empty: a note; with a date: a journal entry, as jtx Board tells them apart.
            DatePicker::make('date')->label(__('Date'))->helperText(__('Without a date it is a note, with a date a journal entry.')),
            // Moving a note between calendars is done in a notes app.
            Select::make('list')->label(__('Calendar'))->options(fn (): array => $this->listOptions($this->writableLists()))
                ->required()->selectablePlaceholder(false)->visible($withList),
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
     * @param  array<string, mixed>  $record
     */
    private function editable(array $record): bool
    {
        return $record['calendar']->isWritable() && ! $record['recurring'];
    }

    /**
     * The note of a table row, read again for the signed-in user.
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

        if (NoteFields::isRecurring($item->calendar())) {
            throw new InvalidItem('Recurring notes are changed in a notes app.');
        }

        return $item;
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
        return app(PortalNotes::class)->lists($this->user());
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
