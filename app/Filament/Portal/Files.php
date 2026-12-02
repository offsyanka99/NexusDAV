<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\FileUsage;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalLog;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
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
 * FileDownloadController.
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

    protected static ?string $slug = 'files';

    protected string $view = 'filament.portal.files.page';

    #[Url]
    public string $folder = '';

    public ?string $selected = null;

    public function getTitle(): string
    {
        return __('Files');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function mount(): void
    {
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
    }

    public function clearSelection(): void
    {
        $this->selected = null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($sortColumn, $sortDirection, (int) $page, (int) $recordsPerPage))
            ->paginated([50, 100, 250])
            ->defaultPaginationPageOption(100)
            ->defaultSort('name')
            ->emptyStateHeading(__('This folder is empty'))
            ->emptyStateDescription(__('Upload files or create a folder.'))
            ->recordAction('selectEntry')
            ->recordClasses(fn (array $record): ?string => $record['path'] === $this->selected ? 'bg-primary-50 dark:bg-primary-500/10' : null)
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->sortable()
                    ->icon(fn (array $record): string => self::icon($record['folder'], $record['type']))
                    ->iconColor(fn (array $record): string => $record['folder'] ? 'primary' : 'gray')
                    ->url(fn (array $record): ?string => $record['folder'] ? static::getUrl(['folder' => $record['path']]) : null)
                    ->wrap(),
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
     * The last count of the user's files. Without one, a count is queued for
     * the worker (null: "Counting…"), or made now within a short budget when
     * no worker runs.
     *
     * @return array{bytes: int, files: int, counted_at: int, complete: bool}|null
     */
    public static function storage(User $user): ?array
    {
        $usage = app(FileUsage::class);
        $usage->settleUser($user);

        return $usage->lastForUser($user) ?? $usage->requestUserCount($user, self::FIRST_COUNT_SECONDS);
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
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $entry = $this->selectedEntry();

        return [
            'breadcrumbs' => $this->breadcrumbs(),
            'tree' => $this->tree(),
            'entry' => $entry,
            'entryType' => $entry === null || $entry->folder ? null : self::type($entry->name),
            'downloadUrl' => $entry === null || $entry->folder ? null : route('filament.portal.files.download', ['path' => $entry->path]),
            'storage' => self::storage($this->user()),
            'storageCounting' => app(FileUsage::class)->isCountingUser($this->user()),
            'uploader' => [
                'start' => route('filament.portal.files.uploads.start'),
                'upload' => route('filament.portal.files.uploads.chunk', ['upload' => '__UPLOAD__']),
                'token' => csrf_token(),
                'limit' => FileStore::uploadLimit(),
                'text' => [
                    'queued' => __('Waiting'),
                    'done' => __('Uploaded'),
                    'failedShort' => __('Failed'),
                    'exists' => __('Already there'),
                    'cancelled' => __('Cancelled'),
                    'skipped' => __('Skipped'),
                    'tooLarge' => __('The file is larger than the maximum upload size of :size MB.', ['size' => intdiv(FileStore::uploadLimit(), 1048576)]),
                    'network' => __('The connection was lost. Retry to go on where it stopped.'),
                    'failed' => __('The upload failed.'),
                ],
            ],
        ];
    }

    private function records(?string $sortColumn, ?string $sortDirection, int $page, int $perPage): LengthAwarePaginator
    {
        try {
            $entries = app(FileStore::class)->list($this->user(), $this->folder);
        } catch (PortalException) {
            $entries = [];
        }

        $rows = array_map(static fn (FileEntry $entry): array => [
            'path' => $entry->path,
            'name' => $entry->name,
            'folder' => $entry->folder,
            'size' => $entry->size,
            'modified' => $entry->modified,
            'type' => $entry->folder ? null : self::type($entry->name),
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

        [$files, $folders, $more] = $this->countInside($entry);

        if ($files === 0 && $folders === 0) {
            return __('The empty folder is deleted on every device.');
        }

        return $more
            ? __('The folder and everything in it, more than :count items, is deleted on every device.', ['count' => Number::format(self::COUNT_LIMIT)])
            : __('The folder and everything in it is deleted on every device: :items.', ['items' => trans_choice(':count file|:count files', $files, ['count' => Number::format($files)]).', '.trans_choice(':count folder|:count folders', $folders, ['count' => Number::format($folders)])]);
    }

    /**
     * Files and folders inside a folder, without following links, up to
     * COUNT_LIMIT entries.
     *
     * @return array{0: int, 1: int, 2: bool}
     */
    private function countInside(FileEntry $folder): array
    {
        $files = 0;
        $folders = 0;
        $stack = [$folder->path];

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

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
