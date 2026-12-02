<?php

namespace App\Portal\Import;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Import\CollectionImport;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\PortalLog;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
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
 * they may not write to. The result opens in its own dialog.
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

                @set_time_limit(0);
                $stream = fopen($file->getRealPath(), 'rb');

                try {
                    if ($stream === false) {
                        throw new Halt;
                    }

                    // An import grows the database on the same volume (PR 76).
                    try {
                        app(FileStorage::class)->ensureFreeSpace((int) $file->getSize(), true);
                    } catch (InsufficientStorage $exception) {
                        throw new InvalidItem('There is not enough free space on the server.', 0, $exception);
                    }

                    $import = app(CollectionImport::class);
                    $replace = ($data['existing'] ?? 'skip') === 'replace';
                    $result = $ref->isCalendar()
                        ? $import->calendar($user, $ref->id, $stream, $replace)
                        : $import->addressBook($user, $ref->id, $stream, $replace);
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

    private function importUser(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
