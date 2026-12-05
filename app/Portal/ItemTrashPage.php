<?php

namespace App\Portal;

use App\Models\User;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\PortalLog;
use App\Services\Portal\TrashedItems;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Throwable;

/**
 * The trash of one kind of item (PR 87): events, tasks, notes or contacts
 * deleted from the user's own calendars or address books, until the daily
 * Empty the trash task removes them. Every row is read from the signed-in
 * user's trash again on each use.
 */
abstract class ItemTrashPage extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.portal.item-trash';

    /**
     * ItemIndex::EVENT, TASK, NOTE or CONTACT.
     */
    abstract protected function kind(): string;

    /**
     * @return class-string<PortalPage>
     */
    abstract protected function backPage(): string;

    abstract protected function backLabel(): string;

    abstract protected function emptyDescription(): string;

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
            ->emptyStateDescription($this->emptyDescription())
            ->emptyStateIcon('heroicon-o-trash')
            ->columns([
                TextColumn::make('title')
                    ->label(__('Name'))
                    ->description(fn (array $record): string => $record['collection'])
                    ->wrap(),
                TextColumn::make('deleted_at')
                    ->label(__('Deleted'))
                    ->state(fn (array $record): string => PortalTime::dateTime(CarbonImmutable::parse($record['deleted_at']))),
            ])
            ->recordActions([
                Action::make('restore')
                    ->label(__('Restore'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->action(function (array $record): void {
                        $user = $this->user();

                        try {
                            app(TrashedItems::class)->restore($user, (int) $record['id']);
                        } catch (Throwable $exception) {
                            $this->notifyFailure($exception);

                            return;
                        }

                        PortalLog::info('Portal item restored', ['username' => $user->username]);
                        $this->flushCachedTableRecords();
                        Notification::make()->success()->title(__('Restored'))->send();
                    }),
                Action::make('deleteForever')
                    ->label(__('Delete for good'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => __('Delete ":name" for good?', ['name' => $record['title']]))
                    ->modalDescription(__('It cannot be restored afterwards.'))
                    ->modalSubmitActionLabel(__('Delete for good'))
                    ->action(function (array $record): void {
                        $user = $this->user();

                        try {
                            app(TrashedItems::class)->forget($user, (int) $record['id']);
                        } catch (NotFound) {
                            // Removed meanwhile, by the task or another window.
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
        return [
            'backUrl' => $this->backPage()::getUrl(),
            'backLabel' => $this->backLabel(),
            'days' => (int) config('nexusdav.trash.days'),
        ];
    }

    /**
     * @return array<int, array{id: int, title: string, collection: string, deleted_at: string}>
     */
    private function rows(): array
    {
        $rows = [];

        foreach (app(TrashedItems::class)->list($this->user(), $this->kind()) as $row) {
            $rows[$row['id']] = $row;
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
