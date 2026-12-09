<?php

namespace App\Portal\Files;

use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Number;
use Throwable;

/**
 * The checked entries of the Files page (PR 102): moved, copied or deleted
 * one by one, each with the same rules; a refused one stays checked.
 */
trait ChecksFiles
{
    /**
     * The checked entries' paths (PR 102), from the browser.
     *
     * @var array<mixed>
     */
    public array $checked = [];

    /**
     * @param  list<string>  $paths
     * @return array{0: int, 1: int, 2: bool}
     */
    abstract private function countInside(array $paths): array;

    /**
     * @param  list<FileEntry>  $entries
     * @return array<string, string>
     */
    abstract private function destinationOptions(array $entries): array;

    abstract private static function parent(string $path): string;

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
     * The delete confirmation for the checked entries: what is checked, and
     * what the checked folders hold, as deleteAction counts it.
     */
    private function checkedDeletionText(): string
    {
        $entries = $this->checkedEntries();
        $folders = array_values(array_map(static fn (FileEntry $entry): string => $entry->path, array_filter($entries, static fn (FileEntry $entry): bool => $entry->folder)));
        $text = __('These are deleted on every device: :items.', ['items' => FileDisplay::itemsText(count($entries) - count($folders), count($folders))]);

        if ($folders === []) {
            return $text;
        }

        [$insideFiles, $insideFolders, $more] = $this->countInside($folders);

        if ($more) {
            return $text.' '.__('Inside the folders: more than :count items.', ['count' => Number::format(self::COUNT_LIMIT)]);
        }

        return $insideFiles + $insideFolders === 0
            ? $text
            : $text.' '.__('Inside the folders: :items.', ['items' => FileDisplay::itemsText($insideFiles, $insideFolders)]);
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
}
