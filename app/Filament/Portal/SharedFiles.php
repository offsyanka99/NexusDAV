<?php

namespace App\Filament\Portal;

use App\Models\FileShare;
use App\Models\User;
use App\Portal\Files\FileDisplay;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\Dav\SharingService;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileShares;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalLog;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Number;
use Livewire\Attributes\Url;
use Throwable;

/**
 * Shared with me, in the Files app: the files and folders other users
 * shared with the signed-in user (FileShares). The share and the folder in
 * the address come from the browser and are resolved again through
 * FileShares on every use, so a share that is not the user's is not found
 * and a path cannot leave the share. In a folder shared read and write the
 * user uploads, makes folders, renames and deletes inside it; those are the
 * owner's files, in the owner's quota and Trash. No path in the owner's
 * home is shown, only paths inside the share.
 */
class SharedFiles extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'files/shared';

    protected string $view = 'filament.portal.files.shared';

    /**
     * The share open, by id; "" for the list of shares.
     */
    #[Url]
    public string $share = '';

    /**
     * The folder open inside the share.
     */
    #[Url]
    public string $folder = '';

    /**
     * The files volume is not mounted (M34): the page says so instead.
     */
    public bool $unavailable = false;

    public static function canAccess(): bool
    {
        return parent::canAccess() && FileShares::enabled();
    }

    public function getTitle(): string
    {
        return __('Shared with me');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    #[Unexposed]
    public function getView(): string
    {
        return $this->unavailable ? 'filament.portal.files.unavailable' : parent::getView();
    }

    public function mount(): void
    {
        if (! app(FilesVolume::class)->available()) {
            $this->unavailable = true;

            return;
        }

        if (! $this->isFolder('')) {
            $this->share = '';
            $this->folder = '';
        } elseif (! $this->isFolder($this->folder)) {
            $this->folder = '';
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($sortColumn, $sortDirection, (int) $page, (int) $recordsPerPage))
            ->paginated([50, 100, 250])
            ->defaultPaginationPageOption(50)
            ->defaultSort('name')
            ->emptyStateHeading(fn (): string => $this->shareId() === null ? __('Nothing is shared with you') : __('This folder is empty'))
            ->emptyStateDescription(fn (): ?string => $this->shareId() === null ? __('Files and folders other people share with you are shown here.') : null)
            ->emptyStateIcon('heroicon-o-users')
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->sortable()
                    ->icon(fn (array $record): string => FileDisplay::icon($record['folder'], $record['type']))
                    ->iconColor(fn (array $record): string => $record['folder'] ? 'primary' : 'gray')
                    ->url(fn (array $record): ?string => $record['folder'] ? static::getUrl(array_filter(['share' => $record['share'], 'folder' => $record['path']], static fn (mixed $value): bool => $value !== '')) : null)
                    ->description(fn (array $record): ?string => $record['owner'] === null ? null : __('Shared by :name', ['name' => $record['owner']]))
                    ->wrap(),
                TextColumn::make('access')
                    ->label(__('Access'))
                    ->state(fn (array $record): ?string => self::accessText($record['access']))
                    ->hidden(fn (): bool => $this->shareId() !== null),
                TextColumn::make('modified')
                    ->label(__('Modified'))
                    ->sortable()
                    ->state(fn (array $record): string => PortalTime::dateTime(CarbonImmutable::createFromTimestamp($record['modified']))),
                TextColumn::make('size')
                    ->label(__('Size'))
                    ->sortable()
                    ->alignEnd()
                    ->state(fn (array $record): ?string => $record['size'] === null ? null : Number::fileSize($record['size'], 0, 1))
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('download')
                    ->label(__('Download'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->url(fn (array $record): string => route('filament.portal.files.download', array_filter(['share' => $record['share'], 'path' => $record['path']], static fn (mixed $value): bool => $value !== ''))),
                Action::make('renameShared')
                    ->label(__('Rename'))
                    ->icon('heroicon-o-pencil-square')
                    ->color('gray')
                    ->visible(fn (array $record): bool => $record['writable'])
                    ->modalHeading(fn (array $record): string => __('Rename ":name"', ['name' => $record['name']]))
                    ->modalSubmitActionLabel(__('Rename'))
                    ->fillForm(fn (array $record): array => ['name' => $record['name']])
                    ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->autofocus()])
                    ->action(function (array $record, array $data): void {
                        try {
                            $space = $this->space((string) $record['path'], true);
                            app(FileStore::class)->rename($space['owner'], $space['path'], (string) $data['name']);
                        } catch (Throwable $exception) {
                            $this->notifyFailure($exception);

                            throw new Halt;
                        }

                        PortalLog::info('Portal shared file renamed', ['username' => $this->user()->username]);
                        Notification::make()->success()->title(__('Renamed'))->send();
                    }),
                Action::make('deleteShared')
                    ->label(__('Delete'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['writable'])
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => __('Delete ":name"?', ['name' => $record['name']]))
                    ->modalDescription(__('It goes to the Trash of the person who shared the folder.'))
                    ->modalSubmitActionLabel(__('Delete'))
                    ->action(function (array $record): void {
                        try {
                            $space = $this->space((string) $record['path'], true);
                            app(FileStore::class)->delete($space['owner'], $space['path']);
                        } catch (Throwable $exception) {
                            $this->notifyFailure($exception);

                            return;
                        }

                        PortalLog::info('Portal shared file deleted', ['username' => $this->user()->username]);
                        Notification::make()->success()->title(__('Deleted'))->send();
                    }),
                Action::make('leaveShared')
                    ->label(__('Leave'))
                    ->icon('heroicon-o-arrow-right-start-on-rectangle')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['owner'] !== null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => __('Leave ":name"?', ['name' => $record['name']]))
                    ->modalDescription(__('It is removed from Shared with me. The owner keeps it and can share it with you again.'))
                    ->modalSubmitActionLabel(__('Leave'))
                    ->action(function (array $record): void {
                        $user = $this->user();

                        try {
                            app(FileShares::class)->leave($user, (int) $record['share']);
                        } catch (Throwable $exception) {
                            $this->notifyFailure($exception);

                            return;
                        }

                        PortalLog::info('Portal file share left', ['username' => $user->username]);
                        Notification::make()->success()->title(__('You left the share'))->send();
                    }),
            ]);
    }

    /**
     * Upload file, Upload folder and New folder, in a folder shared read
     * and write.
     */
    public function newMenu(): ActionGroup
    {
        return ActionGroup::make([
            Action::make('uploadFile')
                ->label(__('Upload file'))
                ->icon('heroicon-o-arrow-up-tray')
                ->alpineClickHandler('$dispatch(\'nexusdav-choose-files\'); close()'),
            Action::make('uploadFolder')
                ->label(__('Upload folder'))
                ->icon('heroicon-o-folder')
                ->alpineClickHandler('$dispatch(\'nexusdav-choose-folder\'); close()'),
            $this->newFolderAction(),
        ])
            ->label(__('New'))
            ->icon('heroicon-m-chevron-down')
            ->iconPosition(IconPosition::After)
            ->color('primary')
            ->button()
            ->dropdownPlacement('bottom-end')
            ->livewire($this);
    }

    public function newFolderAction(): Action
    {
        return Action::make('newFolder')
            ->label(__('New folder'))
            ->icon('heroicon-o-folder-plus')
            ->color('gray')
            ->modalHeading(__('New folder'))
            ->modalSubmitActionLabel(__('Create'))
            ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->autofocus()])
            ->action(function (array $data): void {
                try {
                    $space = $this->space($this->folder, true);
                    app(FileStore::class)->createFolder($space['owner'], $space['path'], (string) $data['name']);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal shared folder created', ['username' => $this->user()->username]);
                Notification::make()->success()->title(__('Folder created'))->send();
            });
    }

    /**
     * Called by the uploader when its queue is done, as on Files.
     */
    public function uploadsFinished(int $uploaded, int $failed): void
    {
        if ($uploaded <= 0) {
            return;
        }

        Notification::make()
            ->title(trans_choice(':count file uploaded|:count files uploaded', $uploaded, ['count' => $uploaded]))
            ->body($failed > 0 ? trans_choice(':count file was not uploaded.|:count files were not uploaded.', $failed, ['count' => $failed]) : null)
            ->status($failed > 0 ? 'warning' : 'success')
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if ($this->unavailable) {
            return [];
        }

        $shareId = $this->shareId();
        $space = null;

        if ($shareId !== null) {
            try {
                $space = $this->space('');
            } catch (PortalException) {
                $space = null;
            }
        }

        $writable = $space !== null && $space['share']->access === SharingService::READ_WRITE;

        return [
            'filesUrl' => Files::getUrl(),
            'breadcrumbs' => $this->breadcrumbs($space === null ? null : basename($space['root'])),
            'owner' => $space === null ? null : $space['owner']->display_name,
            'access' => $space === null ? null : self::accessText($space['share']->access),
            'writable' => $writable,
            'uploader' => $writable ? FileDisplay::uploader($this->user(), (int) $shareId) : null,
        ];
    }

    /**
     * The share in the address, or null for the list of shares.
     */
    private function shareId(): ?int
    {
        $id = filter_var($this->share, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /**
     * The owner and the owner's path of $path inside the open share.
     *
     * @return array{owner: User, path: string, root: string, share: FileShare}
     */
    private function space(string $path, bool $write = false): array
    {
        return app(FileShares::class)->resolve($this->user(), $this->shareId() ?? 0, $path, $write);
    }

    private function isFolder(string $path): bool
    {
        if ($this->shareId() === null) {
            return false;
        }

        try {
            $space = $this->space($path);

            return app(FileStore::class)->entryAt($space['owner'], $space['path'])->folder;
        } catch (PortalException) {
            return false;
        }
    }

    private static function accessText(?int $access): ?string
    {
        return match ($access) {
            null => null,
            SharingService::READ_WRITE => __('Read and write'),
            default => __('Read only'),
        };
    }

    private function records(?string $sortColumn, ?string $sortDirection, int $page, int $perPage): LengthAwarePaginator
    {
        $rows = $this->shareId() === null ? $this->shareRows() : $this->folderRows();
        $column = in_array($sortColumn, ['name', 'modified', 'size'], true) ? $sortColumn : 'name';
        $direction = $sortDirection === 'desc' ? -1 : 1;

        // Folders stay first in either direction.
        usort($rows, static fn (array $a, array $b): int => ($b['folder'] <=> $a['folder'])
            ?: $direction * ((match ($column) {
                'modified' => $a['modified'] <=> $b['modified'],
                'size' => ($a['size'] ?? 0) <=> ($b['size'] ?? 0),
                default => 0,
            }) ?: strnatcasecmp($a['name'], $b['name'])));

        $keyed = [];

        foreach (array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage) as $row) {
            $keyed[$row['key']] = $row;
        }

        return new LengthAwarePaginator($keyed, count($rows), $perPage, max(1, $page));
    }

    /**
     * The shares the user received.
     *
     * @return list<array<string, mixed>>
     */
    private function shareRows(): array
    {
        $rows = [];

        foreach (app(FileShares::class)->received($this->user()) as $item) {
            $id = (int) $item['share']->getKey();
            $rows[] = [
                ...self::row($item['entry'], $id, ''),
                'key' => 'share-'.$id,
                'owner' => $item['owner']->display_name,
                'access' => $item['share']->access,
            ];
        }

        return $rows;
    }

    /**
     * The entries of the folder open inside the share.
     *
     * @return list<array<string, mixed>>
     */
    private function folderRows(): array
    {
        try {
            $space = $this->space($this->folder);
            $entries = app(FileStore::class)->list($space['owner'], $space['path']);
        } catch (PortalException) {
            return [];
        }

        $writable = $space['share']->access === SharingService::READ_WRITE;
        $rows = [];

        foreach ($entries as $entry) {
            $path = FileShares::inside($space['root'], $entry->path);
            $rows[] = [...self::row($entry, (int) $this->shareId(), $path), 'writable' => $writable];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(FileEntry $entry, int $share, string $path): array
    {
        return [
            'key' => $path,
            'share' => $share,
            'path' => $path,
            'name' => $entry->name,
            'folder' => $entry->folder,
            'size' => $entry->size,
            'modified' => $entry->modified,
            'type' => $entry->folder ? null : FileDisplay::type($entry->name),
            'owner' => null,
            'access' => null,
            'writable' => false,
        ];
    }

    /**
     * Shared with me > the share > each folder inside it.
     *
     * @return list<array{name: string, url: string}>
     */
    private function breadcrumbs(?string $name): array
    {
        $crumbs = [['name' => (string) __('Shared with me'), 'url' => static::getUrl()]];
        $shareId = $this->shareId();

        if ($shareId === null || $name === null) {
            return $crumbs;
        }

        $crumbs[] = ['name' => $name, 'url' => static::getUrl(['share' => $shareId])];
        $path = '';

        foreach ($this->folder === '' ? [] : explode('/', $this->folder) as $segment) {
            $path = $path === '' ? $segment : $path.'/'.$segment;
            $crumbs[] = ['name' => $segment, 'url' => static::getUrl(['share' => $shareId, 'folder' => $path])];
        }

        return $crumbs;
    }
}
