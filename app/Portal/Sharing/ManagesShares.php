<?php

namespace App\Portal\Sharing;

use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Mail\ShareMail;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\TooManySearches;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalSharing;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Filament\Support\Exceptions\Halt;
use Throwable;

/**
 * Share and Leave for a portal page that lists collections (the Calendar
 * app in PR 54, Contacts in PR 58). The page mounts `shareCollection` or
 * `leaveCollection` with the arguments `type` (CollectionRef::CALENDAR or
 * ADDRESS_BOOK) and `id`. Every call goes through PortalSharing, which
 * looks the collection up again for the signed-in user.
 */
trait ManagesShares
{
    public function shareCollectionAction(): Action
    {
        return Action::make('shareCollection')
            ->label(__('Share'))
            ->icon('heroicon-o-share')
            ->modalHeading(fn (array $arguments): string => __('Share ":name"', ['name' => $this->shareRef($arguments)->name ?? '']))
            ->modalSubmitActionLabel(__('Add'))
            ->modalCancelActionLabel(__('Close'))
            ->fillForm(fn (array $arguments): array => ['users' => [], 'access' => SharingService::READ])
            ->schema(function (array $arguments): array {
                $ref = $this->shareRef($arguments);

                if ($ref === null) {
                    return [];
                }

                return [
                    View::make('filament.portal.sharing.sharees')->viewData([
                        'ref' => $ref,
                        'sharees' => $this->shareesOf($ref),
                        'accessOptions' => $this->shareAccessOptions($ref),
                    ]),
                    Select::make('users')
                        ->label(__('Add people'))
                        ->helperText(__('Type at least two letters of a name, username or email.'))
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => $this->shareSearch($ref, $search))
                        ->getOptionLabelsUsing(fn (array $values): array => $this->shareLabels($ref, $values)),
                    Select::make('access')
                        ->label(__('Access'))
                        ->options($this->shareAccessOptions($ref))
                        ->selectablePlaceholder(false)
                        ->required(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $ref = $this->shareRef($arguments);
                $ids = array_map('intval', is_array($data['users'] ?? null) ? $data['users'] : []);

                if ($ref === null || $ids === []) {
                    return;
                }

                try {
                    $count = app(PortalSharing::class)->share($this->sharingUser(), $ref->type, $ref->id, $ids, (int) ($data['access'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal share added', ['username' => $this->sharingUser()->username, 'count' => $count]);
                Notification::make()
                    ->success()
                    ->title(__('Shared'))
                    ->body($count > 0 && ! app(ShareMail::class)->enabled() ? __('No email was sent: outbound email is off.') : null)
                    ->send();
            });
    }

    public function leaveCollectionAction(): Action
    {
        return Action::make('leaveCollection')
            ->label(__('Leave'))
            ->icon('heroicon-o-arrow-right-start-on-rectangle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('Leave ":name"?', ['name' => $this->shareRef($arguments, false)->name ?? '']))
            ->modalDescription(fn (array $arguments): string => ($arguments['type'] ?? null) === CollectionRef::ADDRESS_BOOK
                ? __('It is removed from your address books and devices. The owner keeps it and can share it with you again.')
                : __('It is removed from your calendars and devices. The owner keeps it and can share it with you again.'))
            ->modalSubmitActionLabel(__('Leave'))
            ->action(function (array $arguments): void {
                $user = $this->sharingUser();

                try {
                    app(PortalSharing::class)->leave($user, (string) ($arguments['type'] ?? ''), (int) ($arguments['id'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                PortalLog::info('Portal share left', ['username' => $user->username]);
                Notification::make()->success()->title(__('You left the share'))->send();
            });
    }

    public function setShareAccess(string $type, int $id, int $userId, int $access): void
    {
        try {
            app(PortalSharing::class)->changeAccess($this->sharingUser(), $type, $id, $userId, $access);
        } catch (Throwable $exception) {
            $this->notifyFailure($exception);

            return;
        }

        Notification::make()->success()->title(__('Access changed'))->send();
    }

    public function removeShare(string $type, int $id, int $userId): void
    {
        try {
            app(PortalSharing::class)->unshare($this->sharingUser(), $type, $id, $userId);
        } catch (Throwable $exception) {
            $this->notifyFailure($exception);

            return;
        }

        PortalLog::info('Portal share removed', ['username' => $this->sharingUser()->username]);
        Notification::make()->success()->title(__('Share removed'))->send();
    }

    /**
     * The collection named by the arguments, among the user's own (or, for
     * leaving, received) collections; null while Sharing is off.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function shareRef(array $arguments, bool $owned = true): ?CollectionRef
    {
        if (! PortalSharing::enabled()) {
            return null;
        }

        try {
            $ref = app(PortalCollections::class)->find($this->sharingUser(), (string) ($arguments['type'] ?? ''), (int) ($arguments['id'] ?? 0));
        } catch (Throwable) {
            return null;
        }

        return $ref->isOwner() === $owned ? $ref : null;
    }

    /**
     * @return list<array{user: User, access: int}>
     */
    private function shareesOf(CollectionRef $ref): array
    {
        try {
            return app(PortalSharing::class)->sharees($this->sharingUser(), $ref->type, $ref->id);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A holiday or birthday calendar is shared read only.
     *
     * @return array<int, string>
     */
    private function shareAccessOptions(CollectionRef $ref): array
    {
        $options = [SharingService::READ => __('Read only')];

        if (! $ref->holiday && ! $ref->birthday && ! $ref->external) {
            $options[SharingService::READ_WRITE] = __('Read and write');
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function shareSearch(CollectionRef $ref, string $search): array
    {
        $options = [];

        try {
            foreach (app(PortalSharing::class)->search($this->sharingUser(), $ref->type, $ref->id, $search) as $user) {
                $options[(int) $user->getKey()] = PortalSharing::label($user);
            }
        } catch (TooManySearches $exception) {
            $this->notifyFailure($exception);

            return [];
        } catch (Throwable) {
            return [];
        }

        return $options;
    }

    /**
     * Labels of users already chosen in the field: only people a search on
     * this dialog offered, so Filament refuses any other id the browser
     * sends, and an id alone never reveals an account.
     *
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function shareLabels(CollectionRef $ref, array $values): array
    {
        $labels = [];

        foreach (app(PortalSharing::class)->offered($this->sharingUser(), $ref->type, $ref->id, array_map('intval', array_filter($values, 'is_numeric'))) as $user) {
            $labels[(int) $user->getKey()] = PortalSharing::label($user);
        }

        return $labels;
    }

    private function sharingUser(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
