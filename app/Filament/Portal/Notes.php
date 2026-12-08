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
use App\Services\Portal\ItemEditor;
use App\Services\Portal\NoteFields;
use App\Services\Portal\NoteMarkdown;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalNotes;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use App\Services\Portal\SeriesEdit;
use App\Services\Portal\StoredItem;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * The Notes app (PR 57): the notes (VJOURNAL) of every calendar the user
 * sees that holds notes, from item_index. Notes are created, edited and
 * deleted through CalendarItemStore; every action reads the note again for
 * the signed-in user (Decision 10). A recurring note is edited and deleted
 * for one occurrence, the following ones or all (PR 78); a note the user
 * may not change opens read only.
 */
class Notes extends PortalPage implements HasTable
{
    use EditsSeries;
    use InteractsWithTable;

    protected static ?string $slug = 'notes';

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
            ->fillForm(fn (): array => [...RepeatRule::read(null, PortalTime::timezone($this->user())), 'recurring' => false, 'list' => $this->writableLists()[0]->id ?? null])
            ->schema(fn (): array => [...$this->noteSchema(true), ...RepeatForm::fields()])
            ->action(function (array $data): void {
                $user = $this->user();
                $timezone = PortalTime::timezone($user);

                try {
                    $calendar = NoteFields::create($data, $timezone);
                    $note = NoteFields::note($calendar);

                    if ($note !== null) {
                        RepeatRule::apply($note, $data, $timezone);
                    }

                    app(CalendarItemStore::class)->createFromForm($user, (int) $data['list'], $calendar);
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
                    'etag' => $item->etag,
                ];
            })
            ->schema(fn (array $record): array => [
                ...$this->noteSchema(true),
                $this->occurrenceField($record),
                RepeatForm::scope(),
                ...RepeatForm::fields(),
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
                        fn (ItemEditor $editor) => NoteFields::apply($editor, $data, $timezone),
                        fn (VComponent $note, ?array $shown): bool => RepeatRule::apply($note, $data, $timezone, $shown),
                    );
                    $store = app(CalendarItemStore::class);
                    $target = is_numeric($data['list'] ?? null) ? (int) $data['list'] : $item->collection->id;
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

                PortalLog::info($moved ? 'Portal note moved' : 'Portal note changed', ['username' => $user->username]);
                $this->savedNotification($moved ? __('Note moved') : __('Note saved'), $change['dropped']);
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

                try {
                    $item = $this->item($record);
                    $series = $this->series($item);
                    $left = SeriesEdit::delete($series, (string) ($data['scope'] ?? RecurringSeries::ALL), $this->chosenKey($series, $data));

                    if ($left === null) {
                        app(CalendarItemStore::class)->delete($user, $item->collection->id, $item->uri, $item->etag);
                    } else {
                        app(CalendarItemStore::class)->update($user, $item->collection->id, $item->uri, $left, $item->etag);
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
        $list = $filters['list']['value'] ?? null;
        $rows = app(PortalNotes::class)->rows($this->user(), is_numeric($list) ? (int) $list : null, $search);
        $keyed = [];

        foreach (array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage) as $row) {
            $keyed[(string) $row['id']] = $row;
        }

        return new LengthAwarePaginator($keyed, count($rows), $perPage, max(1, $page));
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
    private function noteSchema(bool $withList, bool $editable = true): array
    {
        return [
            TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->autofocus(),
            $editable
                ? Textarea::make('text')->label(__('Text'))->rows(12)->maxLength(NoteMarkdown::MAX_LENGTH)
                    ->extraFieldWrapperAttributes(['x-data' => 'nexusdavNoteMarkdown()'])
                    ->aboveContent(Flex::make([View::make('filament.portal.notes.toolbar')->grow(false), $this->previewTextAction()])->verticalAlignment(VerticalAlignment::Center)->alignBetween()->grow())
                : ViewField::make('text')->label(__('Text'))->view('filament.portal.notes.rendered'),
            // Empty: a note; with a date: a journal entry, as jtx Board tells them apart.
            DatePicker::make('date')->label(__('Date'))->helperText(__('Without a date it is a note, with a date a journal entry.')),
            // Another calendar on edit moves the note there (PR 77).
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
        return $record['calendar']->isWritable();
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

    protected function seriesComponent(): string
    {
        return 'VJOURNAL';
    }

    protected function itemValues(RecurringSeries $series, ?string $key): array
    {
        $note = $key !== null ? $series->instance($key) : NoteFields::note($series->calendar);

        return $note === null ? [] : NoteFields::read($note, PortalTime::timezone($this->user()));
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
