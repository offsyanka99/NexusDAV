<?php

namespace App\Portal\Contacts;

use App\Models\User;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\PortalAddressBooks;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalSharing;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Exceptions\Halt;
use Throwable;

/**
 * The address book actions of the Contacts page (PR 58): New address book
 * and the `...` menu of each address book (Edit, Share, Leave, Delete).
 * Every action takes the address book's id as an argument and
 * PortalAddressBooks looks it up again for the signed-in user.
 */
trait ManagesAddressBooks
{
    public function newAddressBookAction(): Action
    {
        return Action::make('newAddressBook')
            ->label(__('New address book'))
            ->icon('heroicon-o-plus')
            ->link()
            ->modalHeading(__('New address book'))
            ->modalSubmitActionLabel(__('Create'))
            ->schema(fn (): array => $this->addressBookSchema())
            ->action(function (array $data): void {
                $user = $this->addressBookUser();

                try {
                    app(PortalAddressBooks::class)->create($user, (string) $data['name'], $this->addressBookText($data['description'] ?? null));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal address book created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Address book created'))->send();
            });
    }

    public function editAddressBookAction(): Action
    {
        return Action::make('editAddressBook')
            ->label(fn (array $arguments): string => $this->addressBookRef($arguments)?->isOwner() === false ? __('Rename') : __('Edit details'))
            ->icon('heroicon-o-pencil-square')
            ->modalHeading(fn (array $arguments): string => $this->addressBookRef($arguments)->name ?? __('Address book'))
            ->modalDescription(fn (array $arguments): ?string => $this->addressBookRef($arguments)?->isOwner() === false ? __('Only you see this name and description.') : null)
            ->modalSubmitActionLabel(__('Save'))
            ->fillForm(function (array $arguments): array {
                $ref = $this->addressBookRef($arguments);

                return $ref === null ? [] : ['name' => $ref->name, 'description' => $ref->description];
            })
            ->schema(fn (): array => $this->addressBookSchema())
            ->action(function (array $data, array $arguments): void {
                $user = $this->addressBookUser();

                try {
                    app(PortalAddressBooks::class)->update($user, (int) ($arguments['addressBook'] ?? 0), (string) $data['name'], $this->addressBookText($data['description'] ?? null));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal address book changed', ['username' => $user->username]);
                Notification::make()->success()->title(__('Address book saved'))->send();
            });
    }

    public function deleteAddressBookAction(): Action
    {
        return Action::make('deleteAddressBook')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('Delete ":name"?', ['name' => $this->addressBookRef($arguments)->name ?? '']))
            ->modalDescription(fn (array $arguments): string => $this->addressBookDeletionText($arguments))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments): void {
                $user = $this->addressBookUser();

                try {
                    app(PortalAddressBooks::class)->delete($user, (int) ($arguments['addressBook'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                PortalLog::info('Portal address book deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Address book deleted'))->send();
            });
    }

    /**
     * The `...` menu of an address book in the sidebar: what the user may do
     * with it.
     *
     * @return list<array{action: ?string, arguments: array<string, mixed>, label: string, icon: string, danger: bool, url?: string}>
     */
    public function addressBookMenu(CollectionRef $ref): array
    {
        $book = ['addressBook' => $ref->id];
        $export = ['action' => null, 'url' => route('filament.portal.contacts.export', ['id' => $ref->id]), 'arguments' => [], 'label' => __('Export VCF'), 'icon' => 'heroicon-m-arrow-down-tray', 'danger' => false];
        $collection = ['type' => CollectionRef::ADDRESS_BOOK, 'id' => $ref->id];

        if (! $ref->isOwner()) {
            $items = [['action' => 'editAddressBook', 'arguments' => $book, 'label' => __('Rename'), 'icon' => 'heroicon-m-pencil-square', 'danger' => false], $export];

            if (($import = $this->importMenuItem($ref)) !== null) {
                $items[] = $import;
            }

            if (PortalSharing::enabled()) {
                $items[] = ['action' => 'leaveCollection', 'arguments' => $collection, 'label' => __('Leave'), 'icon' => 'heroicon-m-arrow-right-start-on-rectangle', 'danger' => true];
            }

            return $items;
        }

        $items = [['action' => 'editAddressBook', 'arguments' => $book, 'label' => __('Edit details'), 'icon' => 'heroicon-m-pencil-square', 'danger' => false], $export];

        if (($import = $this->importMenuItem($ref)) !== null) {
            $items[] = $import;
        }

        if (PortalSharing::enabled()) {
            $items[] = ['action' => 'shareCollection', 'arguments' => $collection, 'label' => __('Share'), 'icon' => 'heroicon-m-share', 'danger' => false];
        }

        $items[] = ['action' => 'deleteAddressBook', 'arguments' => $book, 'label' => __('Delete'), 'icon' => 'heroicon-m-trash', 'danger' => true];

        return $items;
    }

    /**
     * @return list<Component>
     */
    private function addressBookSchema(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->autofocus(),
            Textarea::make('description')->label(__('Description'))->rows(2)->maxLength(1000),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function addressBookDeletionText(array $arguments): string
    {
        try {
            $summary = app(PortalAddressBooks::class)->summary($this->addressBookUser(), (int) ($arguments['addressBook'] ?? 0));
        } catch (Throwable) {
            return '';
        }

        $text = trans_choice('It is deleted on every device, with :count contact.|It is deleted on every device, with :count contacts.', $summary['contacts'], ['count' => $summary['contacts']]);

        if ($summary['sharees'] > 0) {
            $text .= ' '.trans_choice('The :count person it is shared with loses it too.|The :count people it is shared with lose it too.', $summary['sharees'], ['count' => $summary['sharees']]);
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function addressBookRef(array $arguments): ?CollectionRef
    {
        try {
            return app(PortalCollections::class)->find($this->addressBookUser(), CollectionRef::ADDRESS_BOOK, (int) ($arguments['addressBook'] ?? 0));
        } catch (Throwable) {
            return null;
        }
    }

    private function addressBookText(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function addressBookUser(): User
    {
        return $this->user();
    }
}
