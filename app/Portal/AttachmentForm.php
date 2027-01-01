<?php

namespace App\Portal;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileStore;
use App\Services\Portal\ItemAttachments;
use App\Services\Portal\ItemEditor;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Component;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Number;
use Sabre\VObject\Component as VComponent;
use Throwable;

/**
 * The attachments part of the event, task, note and contact dialogs: the
 * item's attachments with Remove, files from this device and copies of
 * files from Files. ItemAttachments keeps them in the item.
 */
final class AttachmentForm
{
    public const CALENDAR = 'calendar';

    public const CONTACT = 'contact';

    private const SEARCH_LIMIT = 50;

    private const SEARCH_SECONDS = 2.0;

    /**
     * The list of attachments, and on an editable form the two ways to add
     * one. $download is downloadUrl() for a stored item, null for a new one.
     *
     * @return list<Component>
     */
    public static function fields(?string $download, bool $editable = true): array
    {
        $list = ViewField::make('attachments')
            ->label(__('Attachments'))
            ->view('filament.portal.attachments.field')
            ->viewData(['download' => $download])
            ->default([])
            ->visible(fn (mixed $state): bool => is_array($state) && $state !== []);

        if (! $editable) {
            return [$list];
        }

        return [
            $list,
            FileUpload::make('attachments_upload')
                ->label(__('Attach files'))
                ->multiple()
                ->storeFiles(false)
                ->previewable(false)
                ->maxSize((int) (ItemAttachments::FILE_BYTES / 1024))
                ->maxFiles(ItemAttachments::MAX_COUNT)
                ->helperText(__('Up to :size per file and :total per item. The files are kept in the item, so the apps that sync it get them too.', [
                    'size' => Number::fileSize(ItemAttachments::FILE_BYTES),
                    'total' => Number::fileSize(ItemAttachments::TOTAL_BYTES),
                ])),
            Select::make('attachments_files')
                ->label(__('Attach from Files'))
                ->multiple()
                ->searchable()
                ->searchPrompt(__('Type to search your files'))
                ->getSearchResultsUsing(fn (string $search): array => self::searchFiles($search))
                ->getOptionLabelsUsing(fn (array $values): array => self::fileLabels($values))
                ->helperText(__('A copy of each file is attached: changing the file later leaves the attachment as it is.'))
                ->visible(fn (): bool => Files::canAccess() && app(FilesVolume::class)->available()),
        ];
    }

    /**
     * The form's value for the list, keyed by attachment key.
     *
     * @return array{attachments: array<string, array{key: string, name: string, type: string, size: ?int, link: ?string}>}
     */
    public static function values(VComponent $component): array
    {
        $values = [];

        foreach (ItemAttachments::read($component) as $entry) {
            $values[$entry['key']] = $entry;
        }

        return ['attachments' => $values];
    }

    public static function downloadUrl(string $type, int $collection, string $uri): string
    {
        return route('filament.portal.attachment', ['type' => $type, 'collection' => $collection, 'uri' => $uri]);
    }

    /**
     * Where the attachment opens: the download of an embedded file, or the
     * address of a linked one when it is a web address.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function href(array $entry, ?string $download): ?string
    {
        $link = $entry['link'] ?? null;

        if (is_string($link)) {
            return preg_match('~^https?://~i', $link) === 1 ? $link : null;
        }

        return $download !== null && is_string($entry['key'] ?? null) && is_int($entry['size'] ?? null)
            ? $download.'&key='.rawurlencode($entry['key'])
            : null;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function detail(array $entry): string
    {
        if (is_string($entry['link'] ?? null)) {
            return __('Link');
        }

        return is_int($entry['size'] ?? null) ? Number::fileSize($entry['size'], 0, 1) : __('Cannot be read');
    }

    /**
     * Whether the form removes or adds an attachment.
     *
     * @param  array<string, mixed>  $data
     */
    public static function changes(array $data): bool
    {
        foreach (is_array($data['attachments'] ?? null) ? $data['attachments'] : [] as $entry) {
            if (is_array($entry) && filter_var($entry['removed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        return self::uploads($data['attachments_upload'] ?? null) !== [] || array_filter((array) ($data['attachments_files'] ?? []), is_string(...)) !== [];
    }

    /**
     * Sets the form's attachments on an item the form made.
     *
     * @param  array<string, mixed>  $data
     */
    public static function apply(User $user, ItemEditor $editor, array $data): void
    {
        ItemAttachments::apply($editor, $data, self::added($user, $data));
    }

    /**
     * Wraps a field mapper for a series edit, which may apply the form more
     * than once: the files are read once.
     *
     * @param  Closure(ItemEditor, array<string, mixed>, string): void  $fields
     * @return Closure(ItemEditor, array<string, mixed>, string): void
     */
    public static function withFields(User $user, Closure $fields): Closure
    {
        $added = null;

        return function (ItemEditor $editor, array $data, string $timezone) use ($user, $fields, &$added): void {
            $fields($editor, $data, $timezone);
            $added ??= self::added($user, $data);
            ItemAttachments::apply($editor, $data, $added);
        };
    }

    /**
     * The files the form adds: uploads from this device, then copies of the
     * chosen files of the user's Files.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{name: string, type: string, bytes: string}>
     */
    public static function added(User $user, array $data): array
    {
        $added = [];

        foreach (self::uploads($data['attachments_upload'] ?? null) as $file) {
            $size = $file->getSize();
            $path = $file->getRealPath();

            if ($size > ItemAttachments::FILE_BYTES) {
                throw new InvalidItem(self::tooLarge());
            }

            $bytes = is_string($path) ? @file_get_contents($path) : false;

            if (! is_string($bytes)) {
                throw new InvalidItem('The file could not be read.');
            }

            $added[] = self::file($file->getClientOriginalName(), $bytes);
        }

        $paths = array_values(array_filter((array) ($data['attachments_files'] ?? []), is_string(...)));

        if ($paths === []) {
            return $added;
        }

        $files = app(FileStore::class);

        foreach ($paths as $path) {
            try {
                $entry = $files->entryAt($user, $path);

                if ($entry->folder) {
                    throw new InvalidItem('Choose a file, not a folder.');
                }

                if (($entry->size ?? 0) > ItemAttachments::FILE_BYTES) {
                    throw new InvalidItem(self::tooLarge());
                }

                $stream = $files->read($user, $path);
            } catch (NotFound) {
                throw new InvalidItem('That file is no longer in Files.');
            }

            try {
                $bytes = stream_get_contents($stream, ItemAttachments::FILE_BYTES + 1);
            } finally {
                fclose($stream);
            }

            if (! is_string($bytes)) {
                throw new InvalidItem('The file could not be read.');
            }

            if (strlen($bytes) > ItemAttachments::FILE_BYTES) {
                throw new InvalidItem(self::tooLarge());
            }

            $added[] = self::file($entry->name, $bytes);
        }

        return $added;
    }

    /**
     * @return array{name: string, type: string, bytes: string}
     */
    private static function file(string $name, string $bytes): array
    {
        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return ['name' => $name, 'type' => is_string($type) ? $type : 'application/octet-stream', 'bytes' => $bytes];
    }

    private static function tooLarge(): string
    {
        return 'An attachment can be at most '.(ItemAttachments::FILE_BYTES / 1048576).' MB.';
    }

    /**
     * @return list<UploadedFile>
     */
    private static function uploads(mixed $state): array
    {
        $files = [];

        foreach (is_array($state) ? $state : [$state] as $file) {
            if ($file instanceof UploadedFile) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Files of the user's home whose name holds the words, small enough to attach.
     *
     * @return array<string, string>
     */
    private static function searchFiles(string $search): array
    {
        $user = self::user();

        if ($user === null) {
            return [];
        }

        try {
            $found = app(FileStore::class)->search($user, $search, self::SEARCH_LIMIT, self::SEARCH_SECONDS);
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach ($found['entries'] as $entry) {
            if (! $entry->folder && ($entry->size ?? 0) <= ItemAttachments::FILE_BYTES) {
                $options[$entry->path] = $entry->path;
            }
        }

        return $options;
    }

    /**
     * Labels for the chosen paths; a path that is not a file of the user's
     * home has none, so the form refuses it.
     *
     * @param  array<mixed>  $values
     * @return array<string, string>
     */
    private static function fileLabels(array $values): array
    {
        $user = self::user();
        $labels = [];

        foreach ($values as $path) {
            if ($user === null || ! is_string($path)) {
                continue;
            }

            try {
                if (! app(FileStore::class)->entryAt($user, $path)->folder) {
                    $labels[$path] = $path;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $labels;
    }

    private static function user(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }
}
