<?php

namespace App\Portal\Files;

use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalLog;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Throwable;

/**
 * Move to… and Copy to… of the Files page (PR 81), through the same store
 * as a WebDAV client.
 */
trait PlacesFiles
{
    abstract public function selectedEntry(): ?FileEntry;

    abstract private static function parent(string $path): string;

    public function moveToAction(): Action
    {
        return $this->placeAction('moveTo', false);
    }

    public function copyToAction(): Action
    {
        return $this->placeAction('copyTo', true);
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
}
