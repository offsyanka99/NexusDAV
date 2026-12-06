<?php

namespace App\Filament\Pages;

use App\Models\ScheduledTaskRun;
use App\Services\Backup\Backups as BackupArchives;
use App\Services\Backup\BackupTargetFailed;
use App\Services\Backup\BackupTargets;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\BackupTask;
use App\Services\WorkerStatus;
use App\Support\ScheduledTaskLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;

/**
 * The backup archives in the backups folder: download, delete and Back up
 * now (the Back up the server task, on the worker). A restore runs from the
 * container shell (nexusdav:restore-backup), as it replaces every user.
 */
class Backups extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'backups';

    public static function getNavigationLabel(): string
    {
        return __('Backups');
    }

    public function getTitle(): string
    {
        return __('Backups');
    }

    public function getSubheading(): string
    {
        return __('Archives in :folder, newest first. Keep a copy elsewhere, together with the app key (/data/app.key): without it the encrypted values of an archive cannot be read. A restore runs from the container shell; the guide shows how.', ['folder' => app(BackupArchives::class)->directory()]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backUpNow')
                ->label(__('Back up now'))
                ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                ->visible(fn (): bool => (bool) config('nexusdav.backup.enabled'))
                ->action(function (): void {
                    if (app(ScheduledTaskRunner::class)->queue(new BackupTask, ScheduledTaskRun::TRIGGER_MANUAL) === null) {
                        Notification::make()->warning()->title(__('This task is already waiting or running'))->send();

                        return;
                    }

                    Log::info('Scheduled task queued by hand', ['task' => 'backup']);

                    Notification::make()
                        ->success()
                        ->title(__('Queued'))
                        ->body(app(WorkerStatus::class)->state() === WorkerStatus::RUNNING
                            ? __('It runs when the queue worker takes it.')
                            : __('The queue worker is not running: the task runs when it starts.'))
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No backups yet'))
            ->description(fn (): string => $this->lastRun())
            ->columns([
                TextColumn::make('created')
                    ->label(__('Created'))
                    ->state(fn (array $record): string => ScheduledTaskLabels::when(CarbonImmutable::createFromTimestamp($record['created'])))
                    ->description(fn (array $record): string => $record['name']),
                TextColumn::make('bytes')
                    ->label(__('Size'))
                    ->state(fn (array $record): string => Number::fileSize($record['bytes'], 0, 1)),
            ])
            ->recordActions([
                Action::make('download')
                    ->label(__('Download'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->iconButton()
                    ->tooltip(__('Download'))
                    ->url(fn (array $record): string => route('filament.admin.backups.download', ['name' => $record['name']])),
                Action::make('delete')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->iconButton()
                    ->tooltip(__('Delete'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Delete this backup?'))
                    ->modalDescription(__('The archive is deleted from the backups folder. It cannot be restored afterwards.'))
                    ->action(function (array $record): void {
                        $name = (string) $record['name'];

                        if (app(BackupArchives::class)->delete($name)) {
                            Log::info('Backup deleted', ['admin' => Auth::user()?->username, 'archive' => $name]);
                            Notification::make()->success()->title(__('Deleted'))->send();
                        }

                        $this->flushCachedTableRecords();
                    }),
            ]);
    }

    /**
     * @return array<string, array{name: string, bytes: int, created: int}>
     */
    private function rows(): array
    {
        $rows = [];

        foreach (app(BackupArchives::class)->all() as $archive) {
            $rows[$archive['name']] = $archive;
        }

        return $rows;
    }

    private function lastRun(): string
    {
        if (! config('nexusdav.backup.enabled')) {
            return __('Backups are off; turn them on in Settings.');
        }

        $runner = app(ScheduledTaskRunner::class);
        $task = new BackupTask;
        $latest = $runner->latest($task);
        $next = $runner->next($task);

        $last = $latest === null
            ? __('Last run: :status', ['status' => ScheduledTaskLabels::status(ScheduledTaskLabels::NEVER)])
            : __('Last run: :status', ['status' => ScheduledTaskLabels::status($latest->status).' · '.ScheduledTaskLabels::details($latest)]);

        return $last.' '.($next === null
            ? __('The Back up the server task is off; set its schedule on Scheduled tasks.')
            : __('Next run: :when', ['when' => ScheduledTaskLabels::when($next)])).$this->copyLine();
    }

    private function copyLine(): string
    {
        $targets = app(BackupTargets::class);
        $kind = $targets->kind();

        if ($kind === 'off') {
            return '';
        }

        $line = ' '.__('Copy to: :target.', ['target' => $kind === 'folder' ? __('Folder') : __('URL')]);
        $copy = $targets->lastCopy();

        if ($copy === null) {
            return $line;
        }

        return $line.' '.($copy['reason'] === null
            ? __('Last copy: :when.', ['when' => ScheduledTaskLabels::when($copy['at'])])
            : __('Last copy failed: :reason.', ['reason' => BackupTargetFailed::label($copy['reason'])]));
    }
}
