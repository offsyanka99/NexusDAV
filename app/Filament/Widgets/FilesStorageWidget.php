<?php

namespace App\Filament\Widgets;

use App\Services\FilesVolume;
use App\Services\FileUsage;
use App\Services\ServerHealth;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Throwable;

/**
 * How much space the users' files take. Shown only while Files is on, like
 * the other cards of a service that is off. A page load never walks the
 * files: the total comes from the last count, which an admin starts with
 * Refresh (queued for the worker when it runs, PR 75) or the weekly
 * scheduled task makes (see FileUsage), and the free space is read from
 * the volume.
 */
class FilesStorageWidget extends SchemaWidget implements HasActions
{
    use InteractsWithActions;

    protected static ?int $sort = 4;

    protected string $view = 'filament.widgets.files-storage-widget';

    private ?array $snapshot = null;

    private bool $snapshotLoaded = false;

    public static function canView(): bool
    {
        return (bool) app(SettingsService::class)->get('files');
    }

    protected function heading(): string
    {
        return __('Files storage');
    }

    protected function section(Section $section): Section
    {
        return $section
            ->columns(['default' => 2, 'md' => 4])
            ->footer([$this->refreshStorageAction()]);
    }

    protected function entries(): array
    {
        $none = __('Not counted yet');

        // States are closures, read when the card renders. The card is built
        // before a Refresh runs, and must show its result afterwards.
        return [
            TextEntry::make('storage_size')
                ->label(__('Total size'))
                ->state(function () use ($none): string {
                    $last = $this->last();

                    if ($last === null) {
                        return $none;
                    }

                    $size = Number::fileSize($last['bytes'], 0, 2);

                    return $last['complete'] ? $size : __('At least :size', ['size' => $size]);
                })
                ->color(fn (): ?string => $this->last() === null ? 'gray' : null)
                ->weight(fn (): ?string => $this->last() === null ? null : 'bold'),
            TextEntry::make('storage_files')
                ->label(__('Files'))
                ->state(fn (): string => ($last = $this->last()) === null ? '—' : Number::format($last['files'])),
            TextEntry::make('storage_users')
                ->label(__('Users with files'))
                ->state(fn (): string => ($last = $this->last()) === null ? '—' : Number::format($last['users'])),
            TextEntry::make('storage_free')
                ->label(__('Free space'))
                ->state(function (): string {
                    $volume = $this->unavailable() ? null : app(FileUsage::class)->volume();

                    return $volume === null ? '—' : __(':free of :total', [
                        'free' => Number::fileSize($volume['free'], 1),
                        'total' => Number::fileSize($volume['total'], 1),
                    ]);
                }),
            TextEntry::make('storage_trash')
                ->label(__('In the trash'))
                ->columnSpanFull()
                ->size('sm')
                ->color('gray')
                ->state(fn (): string => ($last = $this->last()) === null ? '—' : trans_choice(':size in :count file|:size in :count files', (int) ($last['trash_files'] ?? 0), [
                    'size' => Number::fileSize((int) ($last['trash_bytes'] ?? 0), 0, 2),
                    'count' => Number::format((int) ($last['trash_files'] ?? 0)),
                ])),
            TextEntry::make('storage_unavailable')
                ->hiddenLabel()
                ->columnSpanFull()
                ->color('danger')
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('danger')
                ->state(__('The file storage is not available: its volume is not mounted, or holds the files of another server. Files answers 503 until it is back.'))
                ->visible(fn (): bool => $this->unavailable()),
            TextEntry::make('storage_low')
                ->hiddenLabel()
                ->columnSpanFull()
                ->color('danger')
                ->icon(Heroicon::ExclamationTriangle)
                ->iconColor('danger')
                ->state(fn (): string => __('Free space is low: uploads and imports are refused below :keep.', ['keep' => Number::fileSize($this->keepBytes(), 0)]))
                ->visible(fn (): bool => $this->spaceIsLow()),
            TextEntry::make('storage_counted')
                ->hiddenLabel()
                ->columnSpanFull()
                ->size('sm')
                ->color(fn (): string => ($last = $this->last()) !== null && ! $last['complete'] ? 'warning' : 'gray')
                ->state(function (): string {
                    $last = $this->last();

                    if ($this->isCounting()) {
                        return __('Counting… The card updates when the count is done.');
                    }

                    if ($last === null) {
                        return __('The files are counted when you click Refresh, and every week as a scheduled task. On a large library this can take a while.');
                    }

                    return $last['complete']
                        ? __('Counted :time, in :seconds seconds.', ['time' => $this->time($last['counted_at']), 'seconds' => Number::format($last['seconds'], 1)])
                        : __('Counted :time. Stopped after :seconds seconds, so the real total is higher. Count again when the server is quiet.', ['time' => $this->time($last['counted_at']), 'seconds' => Number::format($last['seconds'], 0)]);
                }),
        ];
    }

    /**
     * The last count, read once per request and read again after a Refresh.
     *
     * @return array{bytes: int, files: int, users: int, counted_at: int, seconds: float, complete: bool, trash_bytes?: int, trash_files?: int}|null
     */
    private function last(): ?array
    {
        if (! $this->snapshotLoaded) {
            app(FileUsage::class)->settleScan();
            $this->snapshot = app(FileUsage::class)->last();
            $this->snapshotLoaded = true;
        }

        return $this->snapshot;
    }

    public function refreshStorageAction(): Action
    {
        return Action::make('refreshStorage')
            ->label(__('Refresh'))
            ->icon(Heroicon::ArrowPath)
            ->link()
            ->requiresConfirmation()
            ->modalHeading(__('Count the files'))
            ->modalDescription(fn (): string => app(FileUsage::class)->workerRuns()
                ? __("This walks every user's files in the background, on the queue worker. Count now?")
                : __("This walks every user's files and reads the disk. On a large library it can take up to :seconds seconds. Count now?", ['seconds' => (int) FileUsage::BUDGET_SECONDS]))
            ->modalSubmitActionLabel(__('Count now'))
            ->action(function (): void {
                if (app(FileUsage::class)->queueScan()) {
                    $this->snapshotLoaded = false;
                    Notification::make()->success()->title(__('Counting in the background'))->send();

                    return;
                }

                @set_time_limit(0);

                try {
                    $result = app(FileUsage::class)->scan();
                } catch (Throwable $exception) {
                    Log::warning('The files could not be counted', ['exception' => $exception]);

                    Notification::make()->danger()->title(__('Could not count the files'))->send();

                    return;
                }

                if ($result === null) {
                    Notification::make()->warning()->title(__('The files are already being counted'))->send();

                    return;
                }

                $this->snapshotLoaded = false;
                $size = Number::fileSize($result['bytes'], 0, 2);
                $notification = Notification::make()
                    ->title($result['complete'] ? __('Counted') : __('Counted, but not all of it'))
                    ->body($result['complete']
                        ? __(':size in :files files.', ['size' => $size, 'files' => Number::format($result['files'])])
                        : __('At least :size in :files files. The count stopped after :seconds seconds.', ['size' => $size, 'files' => Number::format($result['files']), 'seconds' => Number::format($result['seconds'], 0)]));

                $result['complete'] ? $notification->success() : $notification->warning();
                $notification->send();
            });
    }

    /**
     * Whether a queued count is on its way; one that no worker took in time
     * is made now.
     */
    public function isCounting(): bool
    {
        $this->last();

        return app(FileUsage::class)->isScanning();
    }

    private function keepBytes(): int
    {
        return ServerHealth::keepBytes();
    }

    private function spaceIsLow(): bool
    {
        return app(ServerHealth::class)->disk()['state'] === ServerHealth::LOW;
    }

    private function unavailable(): bool
    {
        return ! app(FilesVolume::class)->available();
    }

    private function time(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp)->diffForHumans();
    }
}
