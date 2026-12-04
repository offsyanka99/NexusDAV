<?php

namespace App\Portal\Import;

use App\Models\PortalImport;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Import\CollectionImport;
use App\Services\Portal\Import\ImportJobs;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalLog;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Number;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Sabre\DAV\Exception\InsufficientStorage;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * Import ICS and Import VCF for the Calendar and Contacts pages (PR 63).
 * The page mounts `importCollection` with the arguments `type`
 * (CollectionRef::CALENDAR or ADDRESS_BOOK) and `id`; CollectionImport
 * looks the collection up again for the signed-in user and refuses one
 * they may not write to. The result opens in its own dialog. A file over
 * the queue threshold is stored and imported by the worker (PR 83); the
 * page shows its progress and opens the result when the user is here.
 */
trait ManagesImports
{
    public function importCollectionAction(): Action
    {
        return Action::make('importCollection')
            ->label(fn (array $arguments): string => ($arguments['type'] ?? null) === CollectionRef::ADDRESS_BOOK ? __('Import VCF') : __('Import ICS'))
            ->icon('heroicon-o-arrow-up-tray')
            ->modalHeading(fn (array $arguments): string => __('Import into ":name"', ['name' => $this->importRef($arguments)->name ?? '']))
            ->modalDescription(fn (array $arguments): string => ($arguments['type'] ?? null) === CollectionRef::ADDRESS_BOOK
                ? __('A .vcf file with one or more contacts, of at most :size.', ['size' => Number::fileSize(self::importLimit())])
                : __('A .ics file with events, tasks or notes, of at most :size. Items the calendar does not hold are left out.', ['size' => Number::fileSize(self::importLimit())]))
            ->modalSubmitActionLabel(__('Import'))
            ->fillForm(['existing' => 'skip'])
            ->schema(fn (array $arguments): array => [
                FileUpload::make('file')
                    ->label(__('File'))
                    ->storeFiles(false)
                    ->maxSize((int) floor(self::importLimit() / 1024))
                    ->required(),
                Radio::make('existing')
                    ->label(__('Items already there (the same UID)'))
                    ->options(['skip' => __('Skip: keep the ones in the collection'), 'replace' => __('Replace them with the ones in the file')])
                    ->descriptions(($arguments['type'] ?? null) === CollectionRef::ADDRESS_BOOK ? [] : ['replace' => __('A recurring event is replaced with all its exceptions from the file.')])
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $user = $this->importUser();
                $ref = $this->importRef($arguments);
                $file = $data['file'] ?? null;

                if ($ref === null || ! $file instanceof TemporaryUploadedFile) {
                    return;
                }

                $bytes = (int) $file->getSize();
                $stream = null;

                try {
                    // An import grows the database on the same volume (PR 76).
                    try {
                        app(FileStorage::class)->ensureFreeSpace($bytes, true);
                    } catch (InsufficientStorage $exception) {
                        throw new InvalidItem('There is not enough free space on the server.', 0, $exception);
                    }

                    $replace = ($data['existing'] ?? 'skip') === 'replace';

                    if ($bytes > PortalImport::queuedFrom()) {
                        $source = $file->getRealPath();

                        if ($source === '') {
                            throw new Halt;
                        }

                        $run = app(ImportJobs::class)->queue($user, $ref, $source, $bytes, $replace);
                        $run->refresh();

                        if ($run->isFinished()) {
                            $this->presentImport($run, true);
                        } else {
                            Notification::make()->title(__('Import started. You can leave this page.'))->success()->send();
                        }

                        return;
                    }

                    @set_time_limit(0);
                    $stream = fopen($file->getRealPath(), 'rb');

                    if ($stream === false) {
                        throw new Halt;
                    }

                    $import = app(CollectionImport::class);
                    $result = $ref->isCalendar()
                        ? $import->calendar($user, $ref->id, $stream, $replace)
                        : $import->addressBook($user, $ref->id, $stream, $replace);

                    PortalLog::info('Portal import', [
                        'username' => $user->username,
                        'type' => $ref->type,
                        'added' => $result->added,
                        'replaced' => $result->replaced,
                        'skipped' => $result->skipped,
                        'not_held' => $result->notHeld,
                        'refused' => $result->refusedCount,
                    ]);

                    $this->replaceMountedAction('importResult', ['name' => $ref->name, 'result' => $result->toArray()]);
                } catch (Halt $halt) {
                    throw $halt;
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    // Livewire keeps the original name beside the upload; neither stays.
                    @unlink($file->getRealPath().'.json');
                    $file->delete();
                }
            });
    }

    public function importResultAction(): Action
    {
        return Action::make('importResult')
            ->modalHeading(fn (array $arguments): string => __('Import into ":name" finished', ['name' => (string) ($arguments['name'] ?? '')]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (array $arguments): array => [
                View::make('filament.portal.import.result')->viewData(['result' => (array) ($arguments['result'] ?? [])]),
            ]);
    }

    /**
     * The signed-in user's open import, or their latest result until the
     * result dialog has been shown.
     */
    public function importActivity(): ?PortalImport
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $run = PortalImport::query()->where('user_id', $user->getKey())->orderByDesc('id')->first();

        if ($run === null) {
            return null;
        }

        if (! $run->isFinished() || $run->seen_at === null) {
            return $run;
        }

        return null;
    }

    /**
     * Closes an import the worker left unfinished, then opens the result
     * when one is waiting and no other dialog is open.
     */
    public function watchImport(): void
    {
        app(ImportJobs::class)->abandonStale();
        $run = $this->importActivity();

        if ($run === null || ! $run->isFinished()) {
            return;
        }

        if ($this->getMountedAction() !== null) {
            return;
        }

        $this->presentImport($run);
    }

    /**
     * Stops the open import. A queued one ends now; a running one ends
     * after its current batch.
     */
    public function cancelImport(): void
    {
        $run = $this->importActivity();

        if ($run === null || $run->isFinished()) {
            return;
        }

        $run = app(ImportJobs::class)->cancel($run);

        if ($run->isFinished() && $this->getMountedAction() === null) {
            $this->presentImport($run);
        }
    }

    /**
     * The menu item for a collection the user may write to.
     *
     * @return array{action: string, arguments: array<string, mixed>, label: string, icon: string, danger: bool}|null
     */
    public function importMenuItem(CollectionRef $ref): ?array
    {
        if (! $ref->isWritable()) {
            return null;
        }

        return [
            'action' => 'importCollection',
            'arguments' => ['type' => $ref->type, 'id' => $ref->id],
            'label' => $ref->isCalendar() ? __('Import ICS') : __('Import VCF'),
            'icon' => 'heroicon-m-arrow-up-tray',
            'danger' => false,
        ];
    }

    /**
     * The file limit: CollectionImport's, and PHP's request limit.
     */
    public static function importLimit(): int
    {
        $request = (int) UploadedFile::getMaxFilesize();

        return $request > 0 ? min(CollectionImport::MAX_BYTES, $request) : CollectionImport::MAX_BYTES;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function importRef(array $arguments): ?CollectionRef
    {
        try {
            return app(PortalCollections::class)->find($this->importUser(), (string) ($arguments['type'] ?? ''), (int) ($arguments['id'] ?? 0));
        } catch (Throwable) {
            return null;
        }
    }

    private function presentImport(PortalImport $run, bool $replace = false): void
    {
        $result = $run->result ?? [
            'added' => 0,
            'replaced' => 0,
            'skipped' => 0,
            'notHeld' => 0,
            'refusedCount' => 0,
            'refused' => [],
        ];

        if ($run->status === PortalImport::CANCELLED) {
            $result['note'] = __('Cancelled. What was already imported stays.');
        } elseif ($run->status === PortalImport::FAILED) {
            $result['note'] = $run->summaryText();
        }

        $arguments = ['name' => $run->collection_name, 'result' => $result];

        if ($replace) {
            $this->replaceMountedAction('importResult', $arguments);
        } else {
            $this->mountAction('importResult', $arguments);
        }

        $this->notifyImport($run);
        $run->forceFill(['seen_at' => CarbonImmutable::now()])->save();
    }

    private function notifyImport(PortalImport $run): void
    {
        $refused = (int) ($run->result['refusedCount'] ?? 0);
        $title = match ($run->status) {
            PortalImport::CANCELLED => __('Cancelled. What was already imported stays.'),
            PortalImport::FAILED => __('The import stopped before it finished.'),
            default => __('Import into ":name" finished', ['name' => $run->collection_name]),
        };
        $notification = Notification::make()->title($title);
        $body = $run->status === PortalImport::FAILED ? $run->summaryText() : null;

        if ($body !== null && $body !== '') {
            $notification->body($body);
        }

        if ($run->status === PortalImport::FINISHED && $refused === 0) {
            $notification->success();
        } else {
            $notification->warning();
        }

        $notification->send();
    }

    private function importUser(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
