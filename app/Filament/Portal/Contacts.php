<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\Contacts\ManagesAddressBooks;
use App\Portal\Import\ManagesImports;
use App\Portal\PortalPage;
use App\Portal\PortalState;
use App\Portal\Sharing\ManagesShares;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\ContactFields;
use App\Services\Portal\ContactReader;
use App\Services\Portal\ContactStore;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalAddressBooks;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\Portal\StoredItem;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;

/**
 * The Contacts app. PR 58: the sidebar of address books, owned and shared
 * with the user, each with a checkbox (kept in portal_state) and a `...`
 * menu to edit, share, leave or delete it. PR 59: the contacts of the
 * ticked address books from item_index, sorted by name and searchable; a
 * contact is viewed, created, edited and deleted through ContactReader and
 * ContactStore, read again for the signed-in user on every action
 * (Decision 10).
 */
class Contacts extends PortalPage implements HasTable
{
    use InteractsWithTable;
    use ManagesAddressBooks;
    use ManagesImports;
    use ManagesShares;

    public const STATE_HIDDEN = 'contacts.hidden';

    protected static ?string $slug = 'contacts';

    protected string $view = 'filament.portal.contacts.page';

    public function getTitle(): string
    {
        return __('Contacts');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function toggleAddressBook(int $addressBookId): void
    {
        $ids = array_map(static fn (CollectionRef $ref): int => $ref->id, $this->addressBooks());

        if (! in_array($addressBookId, $ids, true)) {
            return;
        }

        $hidden = $this->hiddenIds();
        $hidden = in_array($addressBookId, $hidden, true)
            ? array_values(array_diff($hidden, [$addressBookId]))
            : [...$hidden, $addressBookId];

        // Ids of address books that are gone are dropped, so the list stays small.
        app(PortalState::class)->put($this->user(), self::STATE_HIDDEN, array_values(array_intersect($hidden, $ids)));
        $this->resetPage($this->getTablePaginationPageName());
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($search, (int) $page, (int) $recordsPerPage))
            ->searchable()
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading(fn (): string => $this->addressBooks() === [] ? __('No address books') : __('No contacts'))
            ->recordAction('viewContact')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight('medium')->wrap(),
                TextColumn::make('email')->label(__('Email'))->placeholder('—'),
                TextColumn::make('phone')->label(__('Phone'))->placeholder('—'),
                TextColumn::make('organization')->label(__('Organization'))->placeholder('—'),
                TextColumn::make('book')->label(__('Address book'))->state(fn (array $record): string => $record['book']->name)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                $this->viewContactAction(),
                $this->editContactAction(),
                $this->deleteContactAction(),
            ]);
    }

    public function createContactAction(): Action
    {
        return Action::make('createContact')
            ->label(__('New contact'))
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => $this->writableBooks() !== [])
            ->modalHeading(__('New contact'))
            ->modalSubmitActionLabel(__('Create'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (): array => ['book' => $this->defaultBook(), 'emails' => [['value' => '', 'type' => 'home']], 'phones' => [['value' => '', 'type' => 'cell']], 'addresses' => []])
            ->schema(fn (): array => $this->contactSchema(true))
            ->action(function (array $data): void {
                $user = $this->user();

                try {
                    app(ContactStore::class)->createFromForm($user, (int) $data['book'], ContactFields::create($data));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal contact created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Contact created'))->send();
            });
    }

    public function viewContactAction(): Action
    {
        return Action::make('viewContact')
            ->label(__('Open'))
            ->icon('heroicon-o-eye')
            // A click on the row opens it; no icon is drawn.
            ->extraAttributes(['class' => 'hidden'])
            ->modalHeading(fn (array $record): string => $record['name'])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(function (array $record): array {
                try {
                    $item = $this->item($record);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                $card = $item->card();

                return [View::make('filament.portal.contacts.details')->viewData([
                    'contact' => ContactFields::read($card),
                    'photo' => ContactFields::photo($card),
                    'book' => $item->collection,
                ])];
            });
    }

    public function editContactAction(): Action
    {
        return Action::make('editContact')
            ->label(__('Edit'))
            ->icon('heroicon-o-pencil-square')
            ->iconButton()
            ->visible(fn (array $record): bool => $record['book']->isWritable())
            ->modalHeading(__('Edit contact'))
            ->modalSubmitActionLabel(__('Save'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(function (array $record): array {
                try {
                    $item = $this->item($record);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                return [...ContactFields::read($item->card()), 'etag' => $item->etag];
            })
            ->schema(fn (): array => [...$this->contactSchema(false), Hidden::make('etag')])
            ->action(function (array $data, array $record): void {
                $user = $this->user();

                try {
                    $item = $this->item($record);
                    $editor = ItemEditor::forCard($item->card());
                    ContactFields::apply($editor, $data);
                    $editor->touch();
                    app(ContactStore::class)->update($user, $item->collection->id, $item->uri, $editor->serialize(), (string) ($data['etag'] ?? ''));
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal contact changed', ['username' => $user->username]);
                Notification::make()->success()->title(__('Contact saved'))->send();
            });
    }

    public function deleteContactAction(): Action
    {
        return Action::make('deleteContact')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->iconButton()
            ->visible(fn (array $record): bool => $record['book']->isWritable())
            ->requiresConfirmation()
            ->modalHeading(fn (array $record): string => __('Delete ":name"?', ['name' => $record['name']]))
            ->modalDescription(__('The contact is deleted on every device.'))
            ->action(function (array $record): void {
                $user = $this->user();

                try {
                    $item = $this->item($record);
                    app(ContactStore::class)->delete($user, $item->collection->id, $item->uri, $item->etag);
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    return;
                }

                PortalLog::info('Portal contact deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Contact deleted'))->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $books = $this->addressBooks();

        return [
            'owned' => array_values(array_filter($books, static fn (CollectionRef $ref): bool => $ref->isOwner())),
            'shared' => array_values(array_filter($books, static fn (CollectionRef $ref): bool => ! $ref->isOwner())),
            'menus' => array_combine(array_map(static fn (CollectionRef $ref): int => $ref->id, $books), array_map(fn (CollectionRef $ref): array => $this->addressBookMenu($ref), $books)),
            'hidden' => $this->hiddenIds(),
        ];
    }

    /**
     * The contacts of the ticked address books, a page at a time from
     * item_index, by name (contacts without one last).
     */
    private function records(?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $books = [];

        foreach ($this->visibleBooks() as $ref) {
            $books[$ref->id] = $ref;
        }

        $page = max(1, $page);

        if ($books === []) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $query = ItemIndex::query()->inCollections(array_values($books))->ofKind(ItemIndex::CONTACT);

        if ($search !== null && trim($search) !== '') {
            $query->search($search);
        }

        $total = (clone $query)->count();
        $rows = [];

        foreach ($query->orderByRaw('CASE WHEN sort_name IS NULL THEN 1 ELSE 0 END')->orderBy('sort_name')->orderBy('id')->forPage($page, $perPage)->get() as $index) {
            $rows[(string) $index->id] = [
                'id' => (int) $index->id,
                'book' => $books[(int) $index->addressbook_id],
                'uri' => (string) $index->uri,
                'name' => filled($index->title) ? (string) $index->title : __('(No name)'),
                'organization' => $index->organization,
                'email' => $index->email,
                'phone' => $index->phone,
            ];
        }

        return new LengthAwarePaginator($rows, $total, $perPage, $page);
    }

    /**
     * @return list<Component>
     */
    private function contactSchema(bool $creating): array
    {
        $types = fn (array $keys): array => array_intersect_key([
            'home' => __('Home'),
            'work' => __('Work'),
            'cell' => __('Mobile'),
            'fax' => __('Fax'),
            'other' => __('Other'),
        ], array_flip($keys));

        return [
            Grid::make(2)->schema([
                TextInput::make('given')->label(__('First name'))->maxLength(255)->autofocus(),
                TextInput::make('family')->label(__('Last name'))->maxLength(255),
                TextInput::make('display')->label(__('Display name'))->maxLength(255)
                    ->helperText(__('Empty: made from the name, or the organisation.')),
                DatePicker::make('birthday')->label(__('Birthday'))
                    ->helperText(fn (Get $get): ?string => filled($get('birthday_text')) && blank($get('birthday')) ? __('Stored without a year (:value). Choose a date to replace it.', ['value' => $get('birthday_text')]) : null),
                TextInput::make('organization')->label(__('Organization'))->maxLength(255),
                TextInput::make('title')->label(__('Job title'))->maxLength(255),
            ]),
            Hidden::make('birthday_text')->dehydrated(false),
            Repeater::make('emails')->label(__('Emails'))
                ->schema([
                    Hidden::make('index'),
                    TextInput::make('value')->label(__('Email'))->email()->maxLength(255),
                    Select::make('type')->label(__('Type'))->options($types(ContactFields::EMAIL_TYPES))->selectablePlaceholder(false)->default('home'),
                ])
                ->columns(2)->defaultItems(0)->reorderable(false)->addActionLabel(__('Add email')),
            Repeater::make('phones')->label(__('Phones'))
                ->schema([
                    Hidden::make('index'),
                    TextInput::make('value')->label(__('Phone'))->tel()->maxLength(64),
                    Select::make('type')->label(__('Type'))->options($types(ContactFields::PHONE_TYPES))->selectablePlaceholder(false)->default('cell'),
                ])
                ->columns(2)->defaultItems(0)->reorderable(false)->addActionLabel(__('Add phone')),
            Repeater::make('addresses')->label(__('Addresses'))
                ->schema([
                    Hidden::make('index'),
                    Select::make('type')->label(__('Type'))->options($types(ContactFields::ADDRESS_TYPES))->selectablePlaceholder(false)->default('home'),
                    Textarea::make('street')->label(__('Street'))->rows(2)->maxLength(500),
                    TextInput::make('city')->label(__('City'))->maxLength(255),
                    TextInput::make('region')->label(__('State or region'))->maxLength(255),
                    TextInput::make('postal_code')->label(__('Postal code'))->maxLength(64),
                    TextInput::make('country')->label(__('Country'))->maxLength(255),
                ])
                ->columns(2)->defaultItems(0)->reorderable(false)->addActionLabel(__('Add address')),
            Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000),
            // Moving a contact to another address book is done in a contacts app.
            Select::make('book')->label(__('Address book'))->options(fn (): array => $this->bookOptions())
                ->required()->selectablePlaceholder(false)->visible($creating),
        ];
    }

    /**
     * The contact of a table row, read again for the signed-in user.
     *
     * @param  array<string, mixed>  $record
     */
    private function item(array $record): StoredItem
    {
        return app(ContactReader::class)->get($this->user(), (int) $record['book']->id, (string) $record['uri']);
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
     * @return array<int, string>
     */
    private function bookOptions(): array
    {
        $options = [];

        foreach ($this->writableBooks() as $ref) {
            $options[$ref->id] = $ref->name;
        }

        return $options;
    }

    /**
     * The first ticked address book the user may write to, else the first
     * one they may write to.
     */
    private function defaultBook(): ?int
    {
        $hidden = $this->hiddenIds();

        foreach ($this->writableBooks() as $ref) {
            if (! in_array($ref->id, $hidden, true)) {
                return $ref->id;
            }
        }

        return $this->writableBooks()[0]->id ?? null;
    }

    /**
     * @return list<CollectionRef>
     */
    private function addressBooks(): array
    {
        return app(PortalAddressBooks::class)->all($this->user());
    }

    /**
     * @return list<CollectionRef>
     */
    private function visibleBooks(): array
    {
        $hidden = $this->hiddenIds();

        return array_values(array_filter($this->addressBooks(), static fn (CollectionRef $ref): bool => ! in_array($ref->id, $hidden, true)));
    }

    /**
     * @return list<CollectionRef>
     */
    private function writableBooks(): array
    {
        return array_values(array_filter($this->addressBooks(), static fn (CollectionRef $ref): bool => $ref->isWritable()));
    }

    /**
     * @return list<int>
     */
    private function hiddenIds(): array
    {
        $hidden = app(PortalState::class)->get($this->user(), self::STATE_HIDDEN, []);

        return is_array($hidden) ? array_values(array_map('intval', array_filter($hidden, 'is_numeric'))) : [];
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
