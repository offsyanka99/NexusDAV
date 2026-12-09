<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\DavUsage;
use App\Services\FileQuota;
use App\Services\FilesVolume;
use App\Services\FileUsage;
use App\Services\Portal\ChunkedUploads;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FilePreview;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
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
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Livewire\Attributes\Url;
use Symfony\Component\Mime\MimeTypes;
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
 * each with the same rules; a refused one stays checked. View (PR 104 and
 * 105) shows an image, a PDF, a video or a text file in a dialog and never
 * writes it.
 */
class Files extends PortalPage implements HasTable
{
    use InteractsWithTable;

    /**
     * Entries the delete confirmation counts before it says "more than".
     */
    public const COUNT_LIMIT = 1000;

    /**
     * The first Storage count on a page load stops after this.
     */
    public const FIRST_COUNT_SECONDS = 2.0;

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
     * The checked entries' paths (PR 102), from the browser.
     *
     * @var array<mixed>
     */
    public array $checked = [];

    /**
     * @var array{text: string, entries: list<FileEntry>, complete: bool}|null
     */
    private ?array $found = null;

    /**
     * The selected file's preview for this request, by its path.
     *
     * @var array{path: string, preview: array{entry: FileEntry, kind: string, type: string, tooLarge: bool}|null}|null
     */
    private ?array $previewed = null;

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

    /**
     * One checked entry shows its details; none closes them.
     */
    public function updatedChecked(): void
    {
        $paths = array_values(array_unique(array_filter($this->checked, static fn (mixed $path): bool => is_string($path) && $path !== '')));
        $this->checked = $paths;

        if (count($paths) <= 1) {
            $this->selected = $paths[0] ?? null;
        }
    }

    /**
     * Checks every entry of the open folder, or none when all are checked.
     */
    public function toggleAllChecked(): void
    {
        $paths = $this->folderPaths();
        $all = $paths !== [] && array_diff($paths, $this->checkedPaths()) === [];
        $this->checked = $all ? [] : $paths;
        $this->selected = ! $all && count($paths) === 1 ? $paths[0] : null;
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
                    ->icon(fn (array $record): string => self::icon($record['folder'], $record['type']))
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

    public function previewAction(): Action
    {
        return Action::make('preview')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->color(fn (): string => ($this->preview()['tooLarge'] ?? false) ? 'gray' : 'primary')
            ->size('sm')
            ->extraAttributes(['class' => 'flex-1'])
            ->visible(fn (): bool => $this->preview() !== null)
            ->disabled(fn (): bool => $this->preview()['tooLarge'] ?? false)
            ->tooltip(fn (): ?string => ($this->preview()['tooLarge'] ?? false) ? __('This file is too large to show here.') : null)
            ->modalHeading(fn (): string => $this->preview()['entry']->name ?? '')
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(fn (): View => $this->previewContent())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (): array => $this->preview() === null ? [] : [
                Action::make('previewDownload')
                    ->label(__('Download'))
                    ->icon('heroicon-m-arrow-down-tray')
                    ->url(route('filament.portal.files.download', ['path' => $this->preview()['entry']->path])),
            ]);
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

    public function moveToAction(): Action
    {
        return $this->placeAction('moveTo', false);
    }

    public function copyToAction(): Action
    {
        return $this->placeAction('copyTo', true);
    }

    public function moveCheckedAction(): Action
    {
        return $this->placeCheckedAction('moveChecked', false);
    }

    public function copyCheckedAction(): Action
    {
        return $this->placeCheckedAction('copyChecked', true);
    }

    public function deleteCheckedAction(): Action
    {
        return Action::make('deleteChecked')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => trans_choice('Delete :count item?|Delete :count items?', count($this->checkedPaths()), ['count' => count($this->checkedPaths())]))
            ->modalDescription(fn (): string => $this->checkedDeletionText())
            ->modalSubmitActionLabel(__('Delete'))
            ->action(fn () => $this->applyToChecked('delete'));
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
     * The selected file's kind for View, read again; null for a folder, a
     * gone file or a file View does not show.
     *
     * @return array{entry: FileEntry, kind: string, type: string, tooLarge: bool}|null
     */
    private function preview(): ?array
    {
        if ($this->previewed !== null && $this->previewed['path'] === $this->selected) {
            return $this->previewed['preview'];
        }

        $entry = $this->selectedEntry();
        $preview = $entry === null ? null : app(FilePreview::class)->of($this->user(), $entry);
        $this->previewed = [
            'path' => (string) $this->selected,
            'preview' => $entry === null || $preview === null ? null : $preview + ['entry' => $entry, 'tooLarge' => FilePreview::tooLarge($preview, (int) $entry->size)],
        ];

        return $this->previewed['preview'];
    }

    private function previewContent(): View
    {
        $preview = $this->preview();
        $text = null;

        if ($preview !== null && $preview['kind'] === FilePreview::TEXT && ! $preview['tooLarge']) {
            try {
                $text = app(FilePreview::class)->text($this->user(), $preview['entry']);
            } catch (NotFound) {
                $preview = null;
            }
        }

        return view('filament.portal.files.preview', [
            'preview' => $preview === null || $preview['tooLarge'] ? null : $preview,
            'url' => $preview === null ? null : route('filament.portal.files.preview', ['path' => $preview['entry']->path]),
            'text' => $text,
            'pdfModule' => $preview !== null && $preview['kind'] === FilePreview::PDF ? Vite::asset('resources/js/portal/pdf.js') : null,
        ]);
    }

    /**
     * The checked entries that still exist; empty while searching.
     *
     * @return list<FileEntry>
     */
    public function checkedEntries(): array
    {
        $entries = [];

        foreach ($this->checkedPaths() as $path) {
            try {
                $entries[] = app(FileStore::class)->entryAt($this->user(), $path);
            } catch (NotFound) {
                continue;
            }
        }

        return $entries;
    }

    /**
     * "2 files, 1 folder", leaving out a kind there is none of.
     */
    public static function itemsText(int $files, int $folders): string
    {
        $parts = [];

        if ($files > 0 || $folders === 0) {
            $parts[] = trans_choice(':count file|:count files', $files, ['count' => Number::format($files)]);
        }

        if ($folders > 0) {
            $parts[] = trans_choice(':count folder|:count folders', $folders, ['count' => Number::format($folders)]);
        }

        return implode(', ', $parts);
    }

    /**
     * The last count of the user's files with the changes since, and the
     * Trash. Without a count, one is queued for the worker (null:
     * "Counting…"), or made now within a short budget when no worker runs.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    public static function storage(User $user): ?array
    {
        $usage = app(FileUsage::class);
        $usage->settleUser($user);

        return $usage->currentForUser($user) ?? $usage->requestUserCount($user, self::FIRST_COUNT_SECONDS);
    }

    /**
     * How much of the user's quota the files and the Trash take, for the
     * bar; null without a quota. Any use shows at least 1%; past the quota
     * it goes over 100.
     *
     * @param  array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}  $storage
     * @return array{percent: int, text: string, color: string}|null
     */
    public static function quota(User $user, array $storage): ?array
    {
        $limit = FileQuota::limit($user);

        if ($limit === null) {
            return null;
        }

        $used = $storage['bytes'] + $storage['trash_bytes'];
        $ratio = $used / $limit;
        $percent = $used > 0 && $ratio < 0.01 ? 1 : (int) floor($ratio * 100);

        return [
            'percent' => $percent,
            'text' => __(':percent% used of :size', ['percent' => Number::format($percent), 'size' => Number::fileSize($limit, 0, 1)]),
            'color' => match (true) {
                $ratio >= 1 => 'danger',
                $ratio >= 0.9 => 'warning',
                default => 'primary',
            },
        ];
    }

    public static function icon(bool $folder, ?string $type): string
    {
        if ($folder) {
            return 'heroicon-o-folder';
        }

        return match (true) {
            $type === null => 'heroicon-o-document',
            str_starts_with($type, 'image/') => 'heroicon-o-photo',
            str_starts_with($type, 'video/') => 'heroicon-o-film',
            str_starts_with($type, 'audio/') => 'heroicon-o-musical-note',
            str_starts_with($type, 'text/'), $type === 'application/pdf' => 'heroicon-o-document-text',
            in_array($type, ['application/zip', 'application/x-7z-compressed', 'application/x-tar', 'application/gzip', 'application/x-rar-compressed'], true) => 'heroicon-o-archive-box',
            default => 'heroicon-o-document',
        };
    }

    /**
     * The type a file's name suggests; the content is not read.
     */
    public static function type(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $extension === '' ? null : (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null);
    }

    /**
     * "1.5 KB in 3 files", or "At least ..." when the count stopped early.
     *
     * @param  array{bytes: int, files: int, counted_at: int, complete: bool}  $storage
     */
    public static function storageText(array $storage): string
    {
        $replace = ['size' => Number::fileSize($storage['bytes'], 0, 1), 'count' => Number::format($storage['files'])];

        return $storage['complete']
            ? trans_choice(':size in :count file|:size in :count files', $storage['files'], $replace)
            : trans_choice('At least :size in :count file|At least :size in :count files', $storage['files'], $replace);
    }

    /**
     * "2 items in the Trash, 1.5 KB" for the Storage box and card; null when
     * the trash is empty.
     *
     * @param  array{bytes: int, files: int, items: int}  $size
     */
    public static function trashText(array $size): ?string
    {
        if ($size['items'] === 0) {
            return null;
        }

        return trans_choice(':count item in the Trash, :size|:count items in the Trash, :size', $size['items'], ['count' => Number::format($size['items']), 'size' => Number::fileSize($size['bytes'], 0, 1)]);
    }

    /**
     * The user's calendar and contact bytes for the Storage box and card, for
     * the services that are on.
     *
     * @return list<array{label: string, size: string}>
     */
    public static function davUsage(User $user): array
    {
        $settings = app(SettingsService::class);
        $bytes = app(DavUsage::class)->forUser($user);
        $lines = [];

        if ((bool) $settings->get('caldav')) {
            $lines[] = ['label' => __('Calendar data'), 'size' => Number::fileSize($bytes['calendars'], 0, 1)];
        }

        if ((bool) $settings->get('carddav')) {
            $lines[] = ['label' => __('Contact data'), 'size' => Number::fileSize($bytes['contacts'], 0, 1)];
        }

        return $lines;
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

        $storage = self::storage($this->user());

        return [
            'checkedEntries' => $checkedEntries,
            'breadcrumbs' => $this->breadcrumbs(),
            'searching' => $this->getTableSearch() !== null,
            'tree' => $this->tree(),
            'entry' => $entry,
            'entryType' => $entry === null || $entry->folder ? null : self::type($entry->name),
            'downloadUrl' => $entry === null ? null : route('filament.portal.files.download', ['path' => $entry->path]),
            'preview' => $entry === null ? null : $this->preview(),
            'previewUrl' => $entry === null ? null : route('filament.portal.files.preview', ['path' => $entry->path]),
            'storage' => $storage,
            'trash' => self::trashText(app(FileStore::class)->trashSize($this->user())),
            'trashUrl' => FilesTrash::getUrl(),
            'davUsage' => self::davUsage($this->user()),
            'quota' => $storage === null ? null : self::quota($this->user(), $storage),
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
            'type' => $entry->folder ? null : self::type($entry->name),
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

    private function placeAction(string $name, bool $copy): Action
    {
        return Action::make($name)
            ->label($copy ? __('Copy to…') : __('Move to…'))
            ->icon($copy ? 'heroicon-o-document-duplicate' : 'heroicon-o-arrow-right')
            ->color('gray')
            ->size('sm')
            ->modalHeading(fn (): string => $copy
                ? __('Copy ":name" to…', ['name' => $this->selectedEntry()->name ?? ''])
                : __('Move ":name" to…', ['name' => $this->selectedEntry()->name ?? '']))
            ->modalSubmitActionLabel($copy ? __('Copy') : __('Move'))
            ->schema([
                Select::make('folder')
                    ->label(__('Folder'))
                    ->options(fn (): array => $this->destinationOptions(array_filter([$this->selectedEntry()])))
                    ->required()
                    ->selectablePlaceholder(false)
                    ->searchable(),
            ])
            ->action(function (array $data) use ($name): void {
                $folder = (string) ($data['folder'] ?? '');
                $this->place((string) $this->selected, $folder === '/' ? '' : $folder, $name === 'copyTo');
            });
    }

    /**
     * Moves or copies the entry into a folder. The current folder follows a
     * move of the folder being viewed. A dialog stops on a refusal; a drag
     * shows it and stays on the page.
     */
    private function place(string $path, string $folder, bool $copy, bool $haltOnFailure = true): void
    {
        $user = $this->user();

        try {
            $entry = $copy
                ? app(FileStore::class)->copy($user, $path, $folder)
                : app(FileStore::class)->move($user, $path, $folder);
        } catch (Throwable $exception) {
            $this->notifyFailure($exception);

            if ($haltOnFailure) {
                throw new Halt;
            }

            return;
        }

        if (! $copy && ($this->folder === $path || str_starts_with($this->folder, $path.'/'))) {
            $this->folder = $entry->path.substr($this->folder, strlen($path));
        }

        $this->selected = $entry->path;
        PortalLog::info($copy ? 'Portal file copied' : 'Portal file moved', ['username' => $user->username]);
        Notification::make()->success()->title($copy ? __('Copied') : __('Moved'))->send();
    }

    /**
     * Folders the selected entry can move or copy into. The folder it is
     * already in is left out (a move would change nothing, and a copy would
     * take its own name). A folder is not offered itself or inside itself.
     * The home is "/" in the form, because an empty option is not a choice.
     *
     * @param  list<FileEntry>  $entries
     * @return array<string, string>
     */
    private function destinationOptions(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $parents = array_map(static fn (FileEntry $entry): string => self::parent($entry->path), $entries);
        $inside = array_map(static fn (FileEntry $entry): string => $entry->path, array_filter($entries, static fn (FileEntry $entry): bool => $entry->folder));
        $options = [];
        $this->addDestinations('', $parents, $inside, $options);

        return $options;
    }

    /**
     * @param  list<string>  $parents
     * @param  list<string>  $inside
     * @param  array<string, string>  $options
     */
    private function addDestinations(string $path, array $parents, array $inside, array &$options): void
    {
        foreach ($inside as $folder) {
            if ($path === $folder || str_starts_with($path, $folder.'/')) {
                return;
            }
        }

        if (! in_array($path, $parents, true)) {
            $home = (string) __('Files');
            $options[$path === '' ? '/' : $path] = $path === '' ? $home : $home.' / '.str_replace('/', ' / ', $path);
        }

        try {
            $folders = array_filter(
                app(FileStore::class)->list($this->user(), $path),
                static fn (FileEntry $entry): bool => $entry->folder,
            );
        } catch (PortalException) {
            return;
        }

        foreach ($folders as $folder) {
            $this->addDestinations($folder->path, $parents, $inside, $options);
        }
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

    /**
     * The delete confirmation for the checked entries: what is checked, and
     * what the checked folders hold, as deleteAction counts it.
     */
    private function checkedDeletionText(): string
    {
        $entries = $this->checkedEntries();
        $folders = array_values(array_map(static fn (FileEntry $entry): string => $entry->path, array_filter($entries, static fn (FileEntry $entry): bool => $entry->folder)));
        $text = __('These are deleted on every device: :items.', ['items' => self::itemsText(count($entries) - count($folders), count($folders))]);

        if ($folders === []) {
            return $text;
        }

        [$insideFiles, $insideFolders, $more] = $this->countInside($folders);

        if ($more) {
            return $text.' '.__('Inside the folders: more than :count items.', ['count' => Number::format(self::COUNT_LIMIT)]);
        }

        return $insideFiles + $insideFolders === 0
            ? $text
            : $text.' '.__('Inside the folders: :items.', ['items' => self::itemsText($insideFiles, $insideFolders)]);
    }

    private function placeCheckedAction(string $name, bool $copy): Action
    {
        return Action::make($name)
            ->label($copy ? __('Copy to…') : __('Move to…'))
            ->icon($copy ? 'heroicon-o-document-duplicate' : 'heroicon-o-arrow-right')
            ->color('gray')
            ->size('sm')
            ->modalHeading(fn (): string => $copy
                ? trans_choice('Copy :count item to…|Copy :count items to…', count($this->checkedPaths()), ['count' => count($this->checkedPaths())])
                : trans_choice('Move :count item to…|Move :count items to…', count($this->checkedPaths()), ['count' => count($this->checkedPaths())]))
            ->modalSubmitActionLabel($copy ? __('Copy') : __('Move'))
            ->schema([
                Select::make('folder')
                    ->label(__('Folder'))
                    ->options(fn (): array => $this->destinationOptions($this->checkedEntries()))
                    ->required()
                    ->selectablePlaceholder(false)
                    ->searchable(),
            ])
            ->action(function (array $data) use ($copy): void {
                $folder = (string) ($data['folder'] ?? '');
                $this->applyToChecked($copy ? 'copy' : 'move', $folder === '/' ? '' : $folder);
            });
    }

    /**
     * Moves, copies or deletes each checked entry through FileStore, with no
     * transaction across them: what is done stays done. A checked folder
     * takes what is checked inside it along. The refused entries stay
     * checked, and the notification names each with its reason.
     *
     * @param  'move'|'copy'|'delete'  $operation
     */
    private function applyToChecked(string $operation, string $folder = ''): void
    {
        $user = $this->user();
        $store = app(FileStore::class);
        $done = 0;
        $refused = [];

        foreach (self::outermost($this->checkedPaths()) as $path) {
            if ($operation === 'move' && self::parent($path) === $folder) {
                continue;
            }

            try {
                if ($operation === 'move') {
                    $entry = $store->move($user, $path, $folder);

                    if ($this->folder === $path || str_starts_with($this->folder, $path.'/')) {
                        $this->folder = $entry->path.substr($this->folder, strlen($path));
                    }
                } elseif ($operation === 'copy') {
                    $store->copy($user, $path, $folder);
                } else {
                    $store->delete($user, $path);
                }

                $done++;
            } catch (Throwable $exception) {
                if (! PortalErrors::handles($exception)) {
                    throw $exception;
                }

                $notification = PortalErrors::notification($exception);
                $reason = $exception instanceof InvalidItem ? (string) $notification->getBody() : (string) $notification->getTitle();
                $refused[] = ['path' => $path, 'reason' => $reason];
            }
        }

        // Every entry was already in the folder: nothing to report.
        if ($done === 0 && $refused === []) {
            return;
        }

        $this->checked = array_column($refused, 'path');
        $this->selected = count($refused) === 1 ? $refused[0]['path'] : null;

        if ($done > 0) {
            PortalLog::info(match ($operation) {
                'move' => 'Portal files moved',
                'copy' => 'Portal files copied',
                default => 'Portal files deleted',
            }, ['username' => $user->username, 'count' => $done]);
        }

        $lines = array_map(static fn (array $item): string => e(basename($item['path'])).': '.e($item['reason']), array_slice($refused, 0, self::REFUSALS_SHOWN));

        if (count($refused) > self::REFUSALS_SHOWN) {
            $lines[] = e(__('And :count more.', ['count' => Number::format(count($refused) - self::REFUSALS_SHOWN)]));
        }

        $replace = ['count' => Number::format($done)];

        Notification::make()
            ->title(match ($operation) {
                'move' => trans_choice(':count item moved|:count items moved', $done, $replace),
                'copy' => trans_choice(':count item copied|:count items copied', $done, $replace),
                default => trans_choice(':count item deleted|:count items deleted', $done, $replace),
            })
            ->body($lines === [] ? null : implode('<br>', $lines))
            ->status($refused === [] ? 'success' : ($done > 0 ? 'warning' : 'danger'))
            ->send();
    }

    /**
     * The checked paths; none while searching, where no row can be checked.
     *
     * @return list<string>
     */
    private function checkedPaths(): array
    {
        if ($this->getTableSearch() !== null) {
            return [];
        }

        return array_values(array_unique(array_filter($this->checked, static fn (mixed $path): bool => is_string($path) && $path !== '')));
    }

    /**
     * The paths of the open folder's entries.
     *
     * @return list<string>
     */
    private function folderPaths(): array
    {
        try {
            return array_map(static fn (FileEntry $entry): string => $entry->path, app(FileStore::class)->list($this->user(), $this->folder));
        } catch (PortalException) {
            return [];
        }
    }

    /**
     * The paths without any that lies inside another of them, so a folder
     * and an entry in it are one action, on the folder.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function outermost(array $paths): array
    {
        sort($paths, SORT_STRING);
        $kept = [];

        foreach ($paths as $path) {
            if (array_any($kept, static fn (string $outer): bool => $path === $outer || str_starts_with($path, $outer.'/'))) {
                continue;
            }

            $kept[] = $path;
        }

        return $kept;
    }

    private static function parent(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
