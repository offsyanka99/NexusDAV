<?php

namespace App\Filament\Widgets\Diagnostics;

use App\Services\FailedJobs;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The jobs the queue worker gave up on, with Retry and Delete. Shown on
 * Diagnostics only.
 */
class FailedJobsTable extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Failed jobs'))
            ->description(__('Jobs the queue worker gave up on, newest first. Retry puts a job back on the queue; values in the error are hidden.'))
            ->records(fn (): array => app(FailedJobs::class)->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('time')->label(__('Time'))->dateTime(),
                TextColumn::make('job')->label(__('Job'))->placeholder('—'),
                TextColumn::make('queue')->label(__('Queue')),
                TextColumn::make('error')->label(__('Error'))->wrap()->placeholder('—'),
            ])
            ->headerActions([
                Action::make('retryAll')
                    ->label(__('Retry all'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (): bool => app(FailedJobs::class)->any())
                    ->action(function (): void {
                        app(FailedJobs::class)->retryAll();
                        Notification::make()->success()->title(__('The jobs are back on the queue'))->send();
                    }),
                Action::make('deleteAll')
                    ->label(__('Delete all'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('The failed jobs are not run.'))
                    ->visible(fn (): bool => app(FailedJobs::class)->any())
                    ->action(function (): void {
                        app(FailedJobs::class)->deleteAll();
                        Notification::make()->success()->title(__('Failed jobs deleted'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label(__('Retry'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->action(function (array $record): void {
                        if (app(FailedJobs::class)->retry((string) $record['uuid'])) {
                            Notification::make()->success()->title(__('The job is back on the queue'))->send();
                        }
                    }),
                Action::make('delete')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('The job is not run.'))
                    ->action(function (array $record): void {
                        if (app(FailedJobs::class)->delete((string) $record['uuid'])) {
                            Notification::make()->success()->title(__('Failed job deleted'))->send();
                        }
                    }),
            ])
            ->emptyStateHeading(__('No failed jobs'));
    }
}
