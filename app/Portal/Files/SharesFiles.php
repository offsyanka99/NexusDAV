<?php

namespace App\Portal\Files;

use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Mail\ShareMail;
use App\Services\Portal\Exceptions\TooManySearches;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileShares;
use App\Services\Portal\PortalLog;
use App\Services\Portal\PortalSharing;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Filament\Support\Exceptions\Halt;
use Throwable;

/**
 * Share of the Files page: the selected file or folder with other users,
 * through FileShares, which looks the entry up again in the signed-in
 * user's home on every call.
 */
trait SharesFiles
{
    abstract public function selectedEntry(): ?FileEntry;

    public function shareEntryAction(): Action
    {
        return Action::make('shareEntry')
            ->label(__('Share'))
            ->icon('heroicon-o-share')
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => FileShares::enabled())
            ->modalHeading(fn (): string => __('Share ":name"', ['name' => $this->selectedEntry()->name ?? '']))
            ->modalSubmitActionLabel(__('Add'))
            ->modalCancelActionLabel(__('Close'))
            ->fillForm(['users' => [], 'access' => SharingService::READ])
            ->schema(function (): array {
                $entry = $this->selectedEntry();

                if ($entry === null || ! FileShares::enabled()) {
                    return [];
                }

                return [
                    View::make('filament.portal.files.sharees')->viewData([
                        'sharees' => $this->fileSharees($entry),
                        'accessOptions' => self::fileAccessOptions($entry->folder),
                    ]),
                    Select::make('users')
                        ->label(__('Add people'))
                        ->helperText(__('Type at least two letters of a name, username or email.'))
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => $this->fileShareSearch($entry, $search))
                        ->getOptionLabelsUsing(fn (array $values): array => $this->fileShareLabels($entry, $values)),
                    Select::make('access')
                        ->label(__('Access'))
                        ->options(self::fileAccessOptions($entry->folder))
                        ->selectablePlaceholder(false)
                        ->required(),
                ];
            })
            ->action(function (array $data): void {
                $entry = $this->selectedEntry();
                $ids = array_map('intval', is_array($data['users'] ?? null) ? $data['users'] : []);

                if ($entry === null || $ids === []) {
                    return;
                }

                $user = $this->user();

                try {
                    $count = app(FileShares::class)->share($user, $entry->path, $ids, (int) ($data['access'] ?? 0));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal file share added', ['username' => $user->username, 'count' => $count]);
                Notification::make()
                    ->success()
                    ->title(__('Shared'))
                    ->body($count > 0 && ! app(ShareMail::class)->enabled() ? __('No email was sent: outbound email is off.') : null)
                    ->send();
            });
    }

    public function setFileShareAccess(int $userId, int $access): void
    {
        try {
            app(FileShares::class)->changeAccess($this->user(), (string) $this->selected, $userId, $access);
        } catch (Throwable $exception) {
            $this->notifyFailure($exception);

            return;
        }

        Notification::make()->success()->title(__('Access changed'))->send();
    }

    public function removeFileShare(int $userId): void
    {
        $user = $this->user();

        try {
            app(FileShares::class)->unshare($user, (string) $this->selected, $userId);
        } catch (Throwable $exception) {
            $this->notifyFailure($exception);

            return;
        }

        PortalLog::info('Portal file share removed', ['username' => $user->username]);
        Notification::make()->success()->title(__('Share removed'))->send();
    }

    /**
     * @return array<int, string>
     */
    private static function fileAccessOptions(bool $folder): array
    {
        $labels = [SharingService::READ => __('Read only'), SharingService::READ_WRITE => __('Read and write')];

        return array_intersect_key($labels, array_flip(FileShares::accessLevels($folder)));
    }

    /**
     * @return list<array{user: User, access: int}>
     */
    private function fileSharees(FileEntry $entry): array
    {
        try {
            return app(FileShares::class)->sharees($this->user(), $entry->path);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, string>
     */
    private function fileShareSearch(FileEntry $entry, string $search): array
    {
        $options = [];

        try {
            foreach (app(FileShares::class)->search($this->user(), $entry->path, $search) as $found) {
                $options[(int) $found->getKey()] = PortalSharing::label($found);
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
     * Only people a search on this dialog offered, as for a calendar.
     *
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function fileShareLabels(FileEntry $entry, array $values): array
    {
        $labels = [];

        try {
            $offered = app(FileShares::class)->offered($this->user(), $entry->path, array_map('intval', array_filter($values, 'is_numeric')));
        } catch (Throwable) {
            return [];
        }

        foreach ($offered as $found) {
            $labels[(int) $found->getKey()] = PortalSharing::label($found);
        }

        return $labels;
    }
}
