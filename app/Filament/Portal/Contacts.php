<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Portal\AttachmentForm;
use App\Portal\Contacts\ManagesAddressBooks;
use App\Portal\EmailsItems;
use App\Portal\Import\ManagesImports;
use App\Portal\PortalPage;
use App\Portal\PortalState;
use App\Portal\Sharing\ManagesShares;
use App\Services\Mail\ItemMail;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\ContactFields;
use App\Services\Portal\ContactPhoto;
use App\Services\Portal\ContactReader;
use App\Services\Portal\ContactStore;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalAddressBooks;
use App\Services\Portal\PortalLog;
use App\Services\Portal\StoredItem;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View as ContactListView;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * The Contacts app. PR 58: the sidebar of address books, owned and shared
 * with the user, each with a checkbox (kept in portal_state) and a `...`
 * menu to edit, share, leave or delete it. PR 59: the contacts of the
 * ticked address books from item_index, sorted by name and searchable. The
 * list shows the display name and email, with the photo or two initials.
 * The contact on the right is read again for the signed-in user (Decision
 * 10): its photo or initials, its details, then Edit, Delete and Export.
 * A photo uploaded here is converted by ContactPhoto (PR 80) and stored in
 * the card's own version.
 */
class Contacts extends PortalPage implements HasTable
{
    use EmailsItems;
    use InteractsWithTable;
    use ManagesAddressBooks;
    use ManagesImports;
    use ManagesShares;

    public const STATE_HIDDEN = 'contacts.hidden';

    /**
     * The item_index id of the contact open on the right. Empty until a row
     * is chosen; the first contact on the page stands in until then.
     */
    public ?string $selected = null;

    protected static ?string $slug = 'contacts';

    protected string $view = 'filament.portal.contacts.page';

    public function mount(): void
    {
        $this->watchImport();
    }

    public function getTitle(): string
    {
        return __('Contacts');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    protected function searchLabel(): string
    {
        return __('Search contacts');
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
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading(fn (): string => $this->addressBooks() === [] ? __('No address books') : __('No contacts'))
            ->content(function (): ContactListView {
                $record = $this->activeRecord();

                return view('filament.portal.contacts.list', [
                    'selected' => is_array($record) ? (string) ($record['__key'] ?? '') : '',
                ]);
            })
            ->recordActions([
                $this->editContactAction(),
                $this->emailItemAction('emailContact', ItemMail::CONTACT, 'name'),
                $this->deleteContactAction(),
            ]);
    }

    /**
     * Opens one contact from the list. A key that is not on this page is ignored.
     */
    public function selectContact(string $key): void
    {
        if (! is_array($this->getTableRecord($key))) {
            return;
        }

        $this->selected = $key;
    }

    /**
     * Two letters for a contact without a photo. "Family, Given" uses the
     * given name then the family name (Vovchenko, Yury is YV). Two or more
     * words use the first and the last. One word uses its first two letters.
     */
    public static function initials(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            return '';
        }

        if (str_contains($name, ',')) {
            $parts = explode(',', $name, 2);
            $family = trim($parts[0]);
            $given = trim($parts[1] ?? '');
            $givenLetter = self::letters($given, 1);
            $familyLetter = self::letters($family, 1);

            if ($givenLetter !== '' && $familyLetter !== '') {
                return $givenLetter.$familyLetter;
            }

            $name = $givenLetter !== '' ? $given : $family;
        }

        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return '';
        }

        if (count($words) >= 2) {
            return self::letters($words[0], 1).self::letters($words[array_key_last($words)], 1);
        }

        return self::letters($words[0], 2);
    }

    private static function letters(string $word, int $count): string
    {
        $found = preg_match_all('/\p{L}/u', $word, $matches);

        if ($count < 1 || $word === '' || $found === false || $found < 1) {
            return '';
        }

        return mb_strtoupper(implode('', array_slice($matches[0], 0, $count)));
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
                    $card = ContactFields::create($this->withPhoto($data));
                    AttachmentForm::apply($user, ItemEditor::forCard($card), $data);
                    app(ContactStore::class)->createFromForm($user, (int) $data['book'], $card);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal contact created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Contact created'))->send();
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

                $card = $item->card();

                return [
                    ...ContactFields::read($card),
                    ...AttachmentForm::values($card),
                    'etag' => $item->etag,
                    'has_photo' => isset($card->PHOTO),
                    'photo_url' => isset($card->PHOTO) ? self::photoUrl($item->collection->id, $item->uri) : null,
                ];
            })
            ->schema(fn (array $record): array => [...$this->contactSchema(false, AttachmentForm::downloadUrl(AttachmentForm::CONTACT, (int) $record['book']->id, (string) $record['uri'])), Hidden::make('etag')])
            ->action(function (array $data, array $record): void {
                $user = $this->user();

                try {
                    $item = $this->item($record);
                    $editor = ItemEditor::forCard($item->card());
                    ContactFields::apply($editor, $this->withPhoto($data));
                    AttachmentForm::apply($user, $editor, $data);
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

                $key = (string) ($record['__key'] ?? $record['id'] ?? '');

                if ($key !== '' && $this->selected === $key) {
                    $this->selected = null;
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
        $record = $this->activeRecord();
        $detail = null;

        if (is_array($record)) {
            try {
                $detail = $this->detail($record);
            } catch (PortalException|\UnexpectedValueException) {
                $detail = null;
            }
        }

        return [
            'owned' => array_values(array_filter($books, static fn (CollectionRef $ref): bool => $ref->isOwner())),
            'shared' => array_values(array_filter($books, static fn (CollectionRef $ref): bool => ! $ref->isOwner())),
            'menus' => array_combine(array_map(static fn (CollectionRef $ref): int => $ref->id, $books), array_map(fn (CollectionRef $ref): array => $this->addressBookMenu($ref), $books)),
            'hidden' => $this->hiddenIds(),
            'detail' => $detail,
            'listEmpty' => $record === null,
            'emptyDetail' => $books === [] ? __('No address books') : __('No contacts'),
            'duplicatesUrl' => $books === [] ? null : ContactsDuplicates::getUrl(),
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

        $indexes = $query->orderByRaw('CASE WHEN sort_name IS NULL THEN 1 ELSE 0 END')->orderBy('sort_name')->orderBy('id')->forPage($page, $perPage)->get();
        /** @var list<array{0: int, 1: string}> $pairs */
        $pairs = array_values($indexes->map(static fn (ItemIndex $index): array => [(int) $index->addressbook_id, (string) $index->uri])->all());
        $withPhoto = $this->withPhotos($pairs);

        foreach ($indexes as $index) {
            $bookId = (int) $index->addressbook_id;
            $uri = (string) $index->uri;
            $named = filled($index->title);
            $rows[(string) $index->id] = [
                'id' => (int) $index->id,
                'book' => $books[$bookId],
                'uri' => $uri,
                'name' => $named ? (string) $index->title : __('(No name)'),
                'avatar_name' => $named ? (string) $index->title : '',
                'organization' => $index->organization,
                'email' => $index->email,
                'phone' => $index->phone,
                'photo_url' => isset($withPhoto[$bookId."\0".$uri]) ? self::photoUrl($bookId, $uri) : null,
            ];
        }

        return new LengthAwarePaginator($rows, $total, $perPage, $page);
    }

    /**
     * Address books and URIs on this page whose card has a PHOTO property.
     * The card body stays in the database; a picture that is not an image
     * answers 404 and the list shows the initials.
     *
     * @param  list<array{0: int, 1: string}>  $pairs
     * @return array<string, true>
     */
    private function withPhotos(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }

        $wheres = [];
        $bindings = [];

        foreach ($pairs as [$bookId, $uri]) {
            $wheres[] = '(addressbookid = ? and uri = ?)';
            $bindings[] = $bookId;
            $bindings[] = $uri;
        }

        $markers = ["'PHOTO:'", "'PHOTO;'", "'photo:'", "'photo;'"];
        $markerSql = DB::connection()->getDriverName() === 'pgsql'
            ? implode(' or ', array_map(static fn (string $marker): string => "position($marker::bytea in carddata) > 0", $markers))
            : implode(' or ', array_map(static fn (string $marker): string => "instr(carddata, $marker) > 0", $markers));

        $found = [];

        foreach (DB::table('cards')->whereRaw('('.implode(' or ', $wheres).')', $bindings)->whereRaw('('.$markerSql.')')->get(['addressbookid', 'uri']) as $row) {
            $found[(int) $row->addressbookid."\0".(string) $row->uri] = true;
        }

        return $found;
    }

    /**
     * The small JPEG for a contact the signed-in user can see.
     */
    public static function photoUrl(int $addressBookId, string $uri): string
    {
        return route('filament.portal.contacts.photo', ['addressbook' => $addressBookId, 'uri' => $uri]);
    }

    /**
     * The stored card of one contact, as a download.
     */
    public static function cardUrl(int $addressBookId, string $uri): string
    {
        return route('filament.portal.contacts.card', ['addressbook' => $addressBookId, 'uri' => $uri]);
    }

    /**
     * The contact open on the right: the chosen row when it is on this page,
     * otherwise the first row.
     *
     * @return array<string, mixed>|null
     */
    private function activeRecord(): ?array
    {
        $records = $this->getTableRecords();

        if (! $records instanceof LengthAwarePaginator) {
            return null;
        }

        $items = $records->getCollection();
        $chosen = $this->selected !== null ? $items->get($this->selected) : null;

        if (! is_array($chosen)) {
            $chosen = $items->first();
        }

        return is_array($chosen) ? $chosen : null;
    }

    /**
     * The right-hand pane, read again for the signed-in user.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function detail(array $record): array
    {
        $item = $this->item($record);
        $card = $item->card();

        return [
            'contact' => ContactFields::read($card),
            'attachments' => AttachmentForm::values($card)['attachments'],
            'download' => AttachmentForm::downloadUrl(AttachmentForm::CONTACT, $item->collection->id, $item->uri),
            'photoUrl' => isset($card->PHOTO) ? self::photoUrl($item->collection->id, $item->uri) : null,
            'book' => $item->collection,
            'recordKey' => (string) ($record['__key'] ?? $record['id']),
            'exportUrl' => self::cardUrl($item->collection->id, $item->uri),
            'writable' => $item->collection->isWritable(),
            'mail' => app(ItemMail::class)->enabled(),
            'listName' => (string) ($record['name'] ?? ''),
        ];
    }

    private function avatarName(Get $get): string
    {
        $name = trim((string) ($get('given') ?? '').' '.(string) ($get('family') ?? ''));

        return $name !== '' ? $name : trim((string) ($get('display') ?? ''));
    }

    /**
     * The photo just uploaded, else the stored picture (hidden once Remove
     * photo is chosen).
     */
    private function shownPhoto(Get $get): ?string
    {
        $uploaded = $get('photo_new');

        foreach (is_array($uploaded) ? $uploaded : [$uploaded] as $file) {
            if ($file instanceof TemporaryUploadedFile && $file->isPreviewable()) {
                return $file->temporaryUrl();
            }
        }

        if (filter_var($get('remove_photo') ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $url = $get('photo_url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @return list<Component>
     */
    private function contactSchema(bool $creating, ?string $download = null): array
    {
        $types = fn (array $keys): array => array_intersect_key([
            'home' => __('Home'),
            'work' => __('Work'),
            'cell' => __('Mobile'),
            'fax' => __('Fax'),
            'other' => __('Other'),
        ], array_flip($keys));

        return [
            Hidden::make('photo_url')->dehydrated(false),
            Hidden::make('has_photo')->dehydrated(false),
            Hidden::make('photo_new'),
            Flex::make([
                View::make('filament.portal.contacts.avatar')
                    ->viewData(fn (Get $get): array => [
                        'name' => $this->avatarName($get),
                        'photoUrl' => $this->shownPhoto($get),
                        'size' => 'pair',
                    ])
                    ->grow(false),
                Grid::make(1)
                    ->schema([
                        FileUpload::make('photo')
                            ->label(__('Photo'))
                            ->hiddenLabel()
                            ->placeholder(fn (Get $get): string => $get('has_photo') ? __('Change photo') : __('Add photo'))
                            ->storeFiles(false)
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $files = array_values(array_filter(is_array($state) ? $state : [$state]));

                                if ($files !== []) {
                                    $set('photo_new', $files[0]);
                                    $set('photo', null);
                                }
                            })
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                            ->maxSize((int) (ContactPhoto::MAX_BYTES / 1024))
                            ->panelLayout('compact')
                            // FilePond ignores state changes made during an upload, so the finished file is dropped here; the server already moved it to photo_new.
                            ->extraAlpineAttributes(['x-init' => "\$el.addEventListener('FilePond:processfile', (event) => { if (! event.detail.error) setTimeout(() => event.detail.pond.removeFile(event.detail.file.id, { revert: false })) })"])
                            ->extraFieldWrapperAttributes(['class' => 'nexusdav-contact-photo']),
                        ViewField::make('remove_photo')
                            ->hiddenLabel()
                            ->default(false)
                            ->live()
                            ->visible(fn (Get $get): bool => ! $creating && (bool) $get('has_photo'))
                            ->view('filament.portal.contacts.remove-photo'),
                    ])
                    ->extraAttributes(['class' => 'nexusdav-photo-controls']),
            ])->extraAttributes(['class' => 'nexusdav-photo-pair']),
            Placeholder::make('photo_hint')
                ->label(__('Photo'))
                ->hiddenLabel()
                ->content(__('The photo will be resized to fit 512 by 512 and saved as a JPEG.')),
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
            ...AttachmentForm::fields($download),
            // Moving a contact to another address book is done in a contacts app.
            Select::make('book')->label(__('Address book'))->options(fn (): array => $this->bookOptions())
                ->required()->selectablePlaceholder(false)->visible($creating),
        ];
    }

    /**
     * Turns an uploaded photo into JPEG bytes for ContactFields. No upload
     * leaves the stored photo alone. An upload wins over Remove photo.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withPhoto(array $data): array
    {
        $jpeg = $this->uploadedPhoto($data['photo_new'] ?? $data['photo'] ?? null);

        if ($jpeg !== null) {
            $data['photo_jpeg'] = $jpeg;
            unset($data['remove_photo']);
        }

        return $data;
    }

    private function uploadedPhoto(mixed $file): ?string
    {
        if ($file instanceof UploadedFile) {
            $path = $file->getRealPath();
            $bytes = is_string($path) ? file_get_contents($path) : false;

            if (! is_string($bytes)) {
                throw new InvalidItem('The photo is not a valid image.');
            }

            return ContactPhoto::prepare($bytes);
        }

        if (is_array($file)) {
            foreach ($file as $one) {
                $jpeg = $this->uploadedPhoto($one);

                if ($jpeg !== null) {
                    return $jpeg;
                }
            }
        }

        return null;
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
}
