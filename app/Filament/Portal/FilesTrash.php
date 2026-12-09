<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\PortalPage;
use App\Portal\PortalTime;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalLog;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Number;
use Throwable;

/**
 * The Trash of the Files app (PR 86): what the user deleted, on the portal or
 * from a WebDAV client, until the daily Empty the trash task removes it. A
 * restore goes back to the folder the item was in, which is made again when
 * it is gone, under its old name or one the user chooses. Every row is read
 * from the signed-in user's own trash again on each use.
 */
class FilesTrash extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'files/trash';

    protected string $view = 'filament.portal.files.trash';

    /**
     * The files volume is not mounted (M34): the page says so instead.
     */
    public bool $unavailable = false;

    public function mount(): void
    {
        $this->unavailable = ! app(FilesVolume::class)->available();
    }

    #[Unexposed]
    public function getView(): string
    {
        return $this->unavailable ? 'filament.portal.files.unavailable' : parent::getView();
    }

    public function getTitle(): string
    {
        return __('Trash');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('The trash is empty'))
            ->emptyStateDescription(__('Deleted files and folders wait here until they are removed for good.'))
            ->emptyStateIcon('heroicon-o-trash')
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->icon(fn (array $record): string => Files::icon($record['folder'], $record['type']))
                    ->iconColor(fn (array $record): string => $record['folder'] ? 'primary' : 'gray')
                    ->description(fn (array $record): string => $record['location'])
                    ->wrap(),
                TextColumn::make('deleted')
                    ->label(__('Deleted'))
                    ->state(fn (array $record): string => PortalTime::dateTime(CarbonImmutable::createFromTimestamp($record['deleted']))),
                TextColumn::make('size')
                    ->label(__('Size'))
                    ->alignEnd()
                    ->state(fn (array $record): string => Number::fileSize($record['size'], 0, 1)),
            ])
            ->recordActions([
                Action::make('restore')
                    ->label(__('Restore'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->modalHeading(fn (array $record): string => __('Restore ":name"', ['name' => $record['name']]))
                    ->modalDescription(fn (array $record): string => __('It goes back to :folder, under this name.', ['folder' => $record['location']]))
                    ->modalSubmitActionLabel(__('Restore'))
                    ->fillForm(fn (array $record): array => ['name' => $record['name']])
                    ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->autofocus()])
                    ->action(function (array $record, array $data): void {
                        $user = $this->user();

                        try {
                            app(FileStore::class)->restore($user, (string) $record['id'], (string) $data['name']);
                        } catch (Throwable $exception) {
                            $this->notifyFailure($exception);

                            throw new Halt;
                        }

                        PortalLog::info('Portal file restored', ['username' => $user->username]);
                        $this->flushCachedTableRecords();
                        Notification::make()->success()->title(__('Restored'))->send();
                    }),
                Action::make('deleteForever')
                    ->label(__('Delete for good'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => __('Delete ":name" for good?', ['name' => $record['name']]))
                    ->modalDescription(__('It cannot be restored afterwards.'))
                    ->modalSubmitActionLabel(__('Delete for good'))
                    ->action(function (array $record): void {
                        $user = $this->user();

                        try {
                            app(FileStore::class)->deleteTrashed($user, (string) $record['id']);
                        } catch (NotFound) {
                            // Removed meanwhile, by the task or another window.
                        } catch (Throwable $exception) {
                            $this->notifyFailure($exception);

                            return;
                        }

                        PortalLog::info('Portal trash entry deleted', ['username' => $user->username]);
                        $this->flushCachedTableRecords();
                        Notification::make()->success()->title(__('Deleted for good'))->send();
                    }),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if ($this->unavailable) {
            return [];
        }

        $size = app(FileStore::class)->trashSize($this->user());

        return [
            'filesUrl' => Files::getUrl(),
            'days' => (int) config('nexusdav.trash.days'),
            'summary' => $size['items'] === 0 ? null : Files::trashText($size),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rows(): array
    {
        $rows = [];

        foreach (app(FileStore::class)->trashed($this->user()) as $item) {
            $parent = $item->parent();
            $rows[$item->id] = [
                'id' => $item->id,
                'name' => $item->name(),
                'folder' => $item->folder,
                'type' => $item->folder ? null : Files::type($item->name()),
                'location' => (string) __('Files').($parent === '' ? '' : ' / '.str_replace('/', ' / ', $parent)),
                'deleted' => $item->deletedAt,
                'size' => $item->bytes,
            ];
        }

        return $rows;
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
