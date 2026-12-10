<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\Files\ChecksFiles;
use App\Portal\Files\FileDisplay;
use App\Portal\Files\PlacesFiles;
use App\Portal\Files\PreviewsFiles;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\FilesVolume;
use App\Services\FileUsage;
use App\Services\Portal\ChunkedUploads;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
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
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Livewire\Attributes\Url;
use Throwable;

/**
 * The Files app (PR 60): the user's file home as on WebDAV, through
 * FileStore, which applies the WebDAV rules, locks and push. The folder in
 * the address and the selected entry come from the browser and are looked
 * up again for the signed-in user on every use (Decision 10).
 *
 * Uploads are sent in chunks by the page's uploader to FileUploadController
 * (PR 61), up to Maximum upload size; downloads are streamed by
 * FileDownloadController. Move and copy (PR 81) use the same store as a
 * WebDAV client: Move to…, Copy to…, and a drag onto the folder tree.
 * Several checked entries (PR 102) are moved, copied or deleted one by one,
 * each with the same rules; a refused one stays checked (ChecksFiles). View
 * (PR 104 and 105) shows an image, a PDF, a video or a text file in a
 * dialog and never writes it (PreviewsFiles). Move to… and Copy to… are in
 * PlacesFiles.
 */
class Files extends PortalPage implements HasTable
{
    use ChecksFiles;
    use InteractsWithTable;
    use PlacesFiles;
    use PreviewsFiles;

    /**
     * Entries the delete confirmation counts before it says "more than".
     */
    public const COUNT_LIMIT = 1000;

    /**
     * A search stops at this many matches, or after SEARCH_SECONDS.
     */
    public const SEARCH_LIMIT = 500;

    public const SEARCH_SECONDS = 3.0;

    /**
     * Refused entries a selection's notification names; more are counted.
     */
    public const REFUSALS_SHOWN = 10;

    protected static ?string $slug = 'files';

    protected string $view = 'filament.portal.files.page';

    #[Url]
    public string $folder = '';

    public ?string $selected = null;

    /**
     * The files volume is not mounted (M34): the page says so instead.
     */
    public bool $unavailable = false;

    /**
     * @var array{text: string, entries: list<FileEntry>, complete: bool}|null
     */
    private ?array $found = null;

    public function getTitle(): string
    {
        return __('Files');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    protected function searchLabel(): ?string
    {
        return $this->unavailable ? null : __('Search files');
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

        try {
            if (! app(FileStore::class)->entryAt($this->user(), $this->folder)->folder) {
                $this->folder = '';
            }
        } catch (NotFound) {
            $this->folder = '';
        }
    }

    public function selectEntry(string $path): void
    {
        $this->selected = $path;
        $this->checked = [];
    }

    public function clearSelection(): void
    {
        $this->selected = null;
        $this->checked = [];
    }

    /**
     * A double-click on a row: a folder opens, a file View can show opens in
     * View, any other file is only selected.
     */
    public function openEntry(string $path): void
    {
        $this->selectEntry($path);
        $entry = $this->selectedEntry();

        if ($entry?->folder) {
            $this->redirect(static::getUrl(['folder' => $entry->path]));
        } elseif (($this->preview()['tooLarge'] ?? true) === false) {
            $this->mountAction('preview');
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($search, $sortColumn, $sortDirection, (int) $page, (int) $recordsPerPage))
            ->paginated([50, 100, 250])
            ->defaultPaginationPageOption(50)
            ->defaultSort('name')
            ->description(fn (): ?string => ($this->found($this->getTableSearch())['complete'] ?? true) ? null : __('Not every match is shown. Type more of the name.'))
            ->emptyStateHeading(fn (): string => $this->getTableSearch() === null ? __('This folder is empty') : __('No files found'))
            ->emptyStateDescription(fn (): ?string => $this->getTableSearch() === null ? __('Upload files or create a folder.') : null)
            ->recordAction('selectEntry')
            ->recordClasses(fn (array $record): ?string => $record['path'] === $this->selected ? 'bg-primary-50 dark:bg-primary-500/10' : null)
            ->columns([
                ViewColumn::make('check')
                    ->label(fn (): HtmlString => new HtmlString(view('filament.portal.files.check-all', ['total' => count($this->folderPaths())])->render()))
                    ->view('filament.portal.files.check')
                    ->disabledClick()
                    ->width('1%')
                    ->hidden(fn (): bool => $this->getTableSearch() !== null),
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->sortable()
                    ->icon(fn (array $record): string => FileDisplay::icon($record['folder'], $record['type']))
                    ->iconColor(fn (array $record): string => $record['folder'] ? 'primary' : 'gray')
                    ->url(fn (array $record): ?string => $record['folder'] ? static::getUrl(['folder' => $record['path']]) : null)
                    ->description(fn (array $record): ?string => $record['location'])
                    ->extraCellAttributes(fn (array $record): array => ['data-file-path' => $record['path']])
                    ->wrap(),
                TextColumn::make('modified')
                    ->label(__('Modified'))
                    ->sortable()
                    ->extraCellAttributes(fn (array $record): array => ['data-file-path' => $record['path']])
                    ->state(fn (array $record): string => PortalTime::dateTime(CarbonImmutable::createFromTimestamp($record['modified']))),
                TextColumn::make('size')
                    ->label(__('Size'))
                    ->sortable()
                    ->alignEnd()
                    ->extraCellAttributes(fn (array $record): array => ['data-file-path' => $record['path']])
                    ->state(fn (array $record): ?string => $record['size'] === null ? null : Number::fileSize($record['size'], 0, 1))
                    ->placeholder('—'),
            ]);
    }

    /**
     * Called by the uploader when its queue is done: the list shows the new
     * files and the user sees how many arrived. A failure is shown in the
     * uploader with its Retry, so a queue with none arrived says nothing.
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
     * The sidebar control. Upload file and Upload folder open the page's
     * hidden inputs; New folder is the modal below.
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
            ->extraAttributes(['class' => 'w-full'])
            ->extraDropdownAttributes(['class' => 'w-full'])
            ->dropdownPlacement('bottom-start')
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
                $user = $this->user();

                try {
                    $entry = app(FileStore::class)->createFolder($user, $this->folder, (string) $data['name']);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                $this->selected = $entry->path;
                PortalLog::info('Portal folder created', ['username' => $user->username]);
                Notification::make()->success()->title(__('Folder created'))->send();
            });
    }

    /**
     * Move to…, Copy to…, Rename and Delete of the selected entry, under ⋯.
     */
    public function moreActions(): ActionGroup
    {
        return ActionGroup::make([
            $this->moveToAction(),
            $this->copyToAction(),
            $this->renameAction(),
            $this->deleteAction(),
        ])
            ->label(__('More actions'))
            ->hiddenLabel()
            ->tooltip(__('More actions'))
            ->icon('heroicon-m-ellipsis-horizontal')
            ->color('gray')
            ->size('sm')
            ->button()
            ->dropdownPlacement('bottom-end')
            ->livewire($this);
    }

    public function renameAction(): Action
    {
        return Action::make('rename')
            ->label(__('Rename'))
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->size('sm')
            ->modalHeading(fn (): string => __('Rename ":name"', ['name' => $this->selectedEntry()->name ?? '']))
            ->modalSubmitActionLabel(__('Rename'))
            ->fillForm(fn (): array => ['name' => $this->selectedEntry()->name ?? ''])
            ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->autofocus()])
            ->action(function (array $data): void {
                $user = $this->user();

                try {
                    $entry = app(FileStore::class)->rename($user, (string) $this->selected, (string) $data['name']);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                $this->selected = $entry->path;
                PortalLog::info('Portal file renamed', ['username' => $user->username]);
                Notification::make()->success()->title(__('Renamed'))->send();
            });
    }

    public function deleteAction(): Action
    {
        return Action::make('delete')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => __('Delete ":name"?', ['name' => $this->selectedEntry()->name ?? '']))
            ->modalDescription(fn (): string => $this->deletionText())
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (): void {
                $user = $this->user();

                try {
                    app(FileStore::class)->delete($user, (string) $this->selected);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return;
                }

                $this->selected = null;
                PortalLog::info('Portal file deleted', ['username' => $user->username]);
                Notification::make()->success()->title(__('Deleted'))->send();
            });
    }

    /**
     * A drag onto the folder tree moves the entry, or every checked entry
     * when the dragged one is checked. The path is looked up again for the
     * signed-in user (Decision 10).
     */
    public function dropEntry(string $path, string $folder): void
    {
        if (count($this->checkedPaths()) > 1 && in_array($path, $this->checkedPaths(), true)) {
            $this->applyToChecked('move', $folder);

            return;
        }

        $this->place($path, $folder, false, false);
    }

    public function refreshStorageAction(): Action
    {
        return Action::make('refreshStorage')
            ->label(__('Refresh'))
            ->icon('heroicon-o-arrow-path')
            ->link()
            ->size('sm')
            ->action(function (): void {
                @set_time_limit(0);
                app(FileUsage::class)->requestUserCount($this->user(), FileUsage::USER_BUDGET_SECONDS);
            });
    }

    /**
     * The selected entry, read again; null when nothing is selected or it
     * is gone.
     */
    public function selectedEntry(): ?FileEntry
    {
        if ($this->selected === null || $this->selected === '') {
            return null;
        }

        try {
            return app(FileStore::class)->entryAt($this->user(), $this->selected);
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if ($this->unavailable) {
            return [];
        }

        $checkedEntries = count($this->checkedPaths()) > 1 ? $this->checkedEntries() : [];
        $entry = $checkedEntries === [] ? $this->selectedEntry() : null;

        $storage = FileDisplay::storage($this->user());

        return [
            'checkedEntries' => $checkedEntries,
            'breadcrumbs' => $this->breadcrumbs(),
            'searching' => $this->getTableSearch() !== null,
            'tree' => $this->tree(),
            'entry' => $entry,
            'entryType' => $entry === null || $entry->folder ? null : FileDisplay::type($entry->name),
            'downloadUrl' => $entry === null ? null : route('filament.portal.files.download', ['path' => $entry->path]),
            'preview' => $entry === null ? null : $this->preview(),
            'previewUrl' => $entry === null ? null : route('filament.portal.files.preview', ['path' => $entry->path]),
            'storage' => $storage,
            'trash' => FileDisplay::trashText(app(FileStore::class)->trashSize($this->user())),
            'trashUrl' => FilesTrash::getUrl(),
            'davUsage' => FileDisplay::davUsage($this->user()),
            'quota' => $storage === null ? null : FileDisplay::quota($this->user(), $storage),
            'storageCounting' => app(FileUsage::class)->isCountingUser($this->user()),
            'uploader' => [
                'start' => route('filament.portal.files.uploads.start'),
                'upload' => route('filament.portal.files.uploads.chunk', ['upload' => '__UPLOAD__']),
                'token' => csrf_token(),
                'user' => (int) $this->user()->getKey(),
                'chunk' => ChunkedUploads::chunkSize(),
                'limit' => FileStore::uploadLimit(),
                'folderLimit' => FileStore::FOLDER_UPLOAD_LIMIT,
                'text' => [
                    'tooMany' => __('A folder upload takes at most :count files. Choose a smaller folder.', ['count' => Number::format(FileStore::FOLDER_UPLOAD_LIMIT)]),
                    'queued' => __('Waiting'),
                    'done' => __('Uploaded'),
                    'failedShort' => __('Failed'),
                    'summary' => __(':done of :total files uploaded'),
                    'failedCount' => __(':count failed'),
                    'exists' => __('Already there'),
                    'cancelled' => __('Cancelled'),
                    'skipped' => __('Skipped'),
                    'tooLarge' => __('The file is larger than the maximum upload size of :size MB.', ['size' => intdiv(FileStore::uploadLimit(), 1048576)]),
                    'network' => __('The connection was lost. Retry to go on where it stopped.'),
                    'failed' => __('The upload failed.'),
                    'unreadable' => __('The dropped files could not be read. Open New and choose Upload file or Upload folder.'),
                ],
            ],
        ];
    }

    private function records(?string $search, ?string $sortColumn, ?string $sortDirection, int $page, int $perPage): LengthAwarePaginator
    {
        $found = $this->found($search);

        if ($found !== null) {
            $entries = $found['entries'];
        } else {
            try {
                $entries = app(FileStore::class)->list($this->user(), $this->folder);
            } catch (PortalException) {
                $entries = [];
            }
        }

        $rows = array_map(static fn (FileEntry $entry): array => [
            'path' => $entry->path,
            'name' => $entry->name,
            'folder' => $entry->folder,
            'size' => $entry->size,
            'modified' => $entry->modified,
            'type' => $entry->folder ? null : FileDisplay::type($entry->name),
            'location' => $found === null ? null : self::location($entry->path),
        ], $entries);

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
            $keyed[$row['path']] = $row;
        }

        return new LengthAwarePaginator($keyed, count($rows), $perPage, max(1, $page));
    }

    /**
     * The search over the whole home, made once per request; null without a
     * search.
     *
     * @return array{text: string, entries: list<FileEntry>, complete: bool}|null
     */
    private function found(?string $search): ?array
    {
        if ($search === null || trim($search) === '') {
            return null;
        }

        if ($this->found === null || $this->found['text'] !== $search) {
            try {
                $result = app(FileStore::class)->search($this->user(), $search, self::SEARCH_LIMIT, self::SEARCH_SECONDS);
            } catch (PortalException) {
                $result = ['entries' => [], 'complete' => true];
            }

            $this->found = ['text' => $search, ...$result];
        }

        return $this->found;
    }

    /**
     * The folder an entry is in, as "Files / Photos / 2024".
     */
    private static function location(string $path): string
    {
        $slash = strrpos($path, '/');
        $home = (string) __('Files');

        return $slash === false ? $home : $home.' / '.str_replace('/', ' / ', substr($path, 0, $slash));
    }

    /**
     * Files > each folder of the path, with its path.
     *
     * @return list<array{name: string, path: string}>
     */
    private function breadcrumbs(): array
    {
        $crumbs = [['name' => __('Files'), 'path' => '']];
        $path = '';

        foreach ($this->folder === '' ? [] : explode('/', $this->folder) as $name) {
            $path = $path === '' ? $name : $path.'/'.$name;
            $crumbs[] = ['name' => $name, 'path' => $path];
        }

        return $crumbs;
    }

    /**
     * The folder tree: the top folders, and the folders inside each folder on
     * the way to the one shown.
     *
     * @return list<array{name: string, path: string, depth: int, open: bool, current: bool}>
     */
    private function tree(string $path = '', int $depth = 0): array
    {
        try {
            $folders = array_filter(app(FileStore::class)->list($this->user(), $path), static fn (FileEntry $entry): bool => $entry->folder);
        } catch (PortalException) {
            return [];
        }

        $nodes = [];

        foreach ($folders as $folder) {
            $open = $this->folder === $folder->path || str_starts_with($this->folder, $folder->path.'/');
            $nodes[] = ['name' => $folder->name, 'path' => $folder->path, 'depth' => $depth, 'open' => $open, 'current' => $this->folder === $folder->path];

            if ($open) {
                $nodes = [...$nodes, ...$this->tree($folder->path, $depth + 1)];
            }
        }

        return $nodes;
    }

    private function deletionText(): string
    {
        $entry = $this->selectedEntry();

        if ($entry === null) {
            return '';
        }

        if (! $entry->folder) {
            return __('The file is deleted on every device.');
        }

        [$files, $folders, $more] = $this->countInside([$entry->path]);

        if ($files === 0 && $folders === 0) {
            return __('The empty folder is deleted on every device.');
        }

        return $more
            ? __('The folder and everything in it, more than :count items, is deleted on every device.', ['count' => Number::format(self::COUNT_LIMIT)])
            : __('The folder and everything in it is deleted on every device: :items.', ['items' => trans_choice(':count file|:count files', $files, ['count' => Number::format($files)]).', '.trans_choice(':count folder|:count folders', $folders, ['count' => Number::format($folders)])]);
    }

    /**
     * Files and folders inside the folders, without following links, up to
     * COUNT_LIMIT entries in all.
     *
     * @param  list<string>  $paths
     * @return array{0: int, 1: int, 2: bool}
     */
    private function countInside(array $paths): array
    {
        $files = 0;
        $folders = 0;
        $stack = $paths;

        while ($stack !== []) {
            try {
                $entries = app(FileStore::class)->list($this->user(), (string) array_pop($stack));
            } catch (PortalException) {
                continue;
            }

            foreach ($entries as $entry) {
                if ($files + $folders >= self::COUNT_LIMIT) {
                    return [$files, $folders, true];
                }

                if ($entry->folder) {
                    $folders++;
                    $stack[] = $entry->path;
                } else {
                    $files++;
                }
            }
        }

        return [$files, $folders, false];
    }

    private static function parent(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }
}
