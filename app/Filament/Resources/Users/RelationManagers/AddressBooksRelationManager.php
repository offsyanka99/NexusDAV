<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\Users\CollectionShareAction;
use App\Models\AddressBook;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\UserService;
use App\Support\PanelErrorTranslator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Livewire\Attributes\On;

class AddressBooksRelationManager extends RelationManager
{
    use OwnedCollections;

    protected static string $relationship = 'addressBooks';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Address books');
    }

    #[On('collection-shares-changed')]
    public function refreshShares(): void {}

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                $this->wrappedColumn('uri', __('URI')),
                $this->wrappedColumn('displayname', __('Name')),
                TextColumn::make('cards_count')
                    ->label(__('Contacts'))
                    ->counts('cards'),
                CollectionShareAction::column(),
                $this->davPathColumn('addressbooks'),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('Add address book'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->modalSubmitActionLabel(__('Save'))
                    ->schema([
                        $this->uriField(false),
                        $this->displayNameField(),
                        $this->descriptionField(),
                    ])
                    ->action(function (array $data): void {
                        try {
                            app(CollectionService::class)->createAddressBook(
                                $this->owner(),
                                (string) ($data['uri'] ?? ''),
                                (string) ($data['display_name'] ?? ''),
                                isset($data['description']) ? (string) $data['description'] : null,
                            );
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()
                                ->danger()
                                ->title(__('Could not create the address book'))
                                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                                ->send();

                            throw new Halt;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('Address book created'))
                            ->send();
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label(__('Edit'))
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->modalSubmitActionLabel(__('Save'))
                        ->fillForm(fn (AddressBook $record): array => [
                            'uri' => (string) $record->uri,
                            'display_name' => (string) $record->displayname,
                            'description' => (string) ($record->description ?? ''),
                        ])
                        ->schema([
                            $this->uriField(true),
                            $this->displayNameField(),
                            $this->descriptionField(),
                        ])
                        ->action(function (AddressBook $record, array $data): void {
                            try {
                                app(CollectionService::class)->updateAddressBook(
                                    $this->owner(),
                                    $record,
                                    (string) ($data['display_name'] ?? ''),
                                    isset($data['description']) ? (string) $data['description'] : null,
                                );
                            } catch (InvalidArgumentException $exception) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('Could not save the address book'))
                                    ->body(PanelErrorTranslator::translate($exception->getMessage()))
                                    ->send();

                                throw new Halt;
                            }

                            Notification::make()
                                ->success()
                                ->title(__('Address book saved'))
                                ->send();
                        }),
                    CollectionShareAction::make(),
                    CollectionShareAction::list(),
                    Action::make('delete')
                        ->label(__('Delete'))
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription(__('The address book, its contacts, and its shares will be deleted.'))
                        ->action(function (AddressBook $record): void {
                            app(CollectionService::class)->deleteAddressBook($this->owner(), $record);

                            Notification::make()
                                ->success()
                                ->title(__('Address book deleted'))
                                ->send();
                        }),
                ])->iconButton(),
            ]);
    }

    private function uriField(bool $editing): TextInput
    {
        return $this->collectionUriField(
            $editing,
            UserService::DEFAULT_ADDRESS_BOOK_URI,
            fn (User $owner): string => app(CollectionService::class)->suggestedAddressBookUri($owner),
            fn (User $owner, string $uri): bool => app(CollectionService::class)->addressBookUriTaken($owner, $uri),
        );
    }
}
