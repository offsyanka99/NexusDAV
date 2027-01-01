<?php

namespace App\Portal\Files;

use App\Models\User;
use App\Services\DavUsage;
use App\Services\FileQuota;
use App\Services\FileUsage;
use App\Services\Portal\ChunkedUploads;
use App\Services\Portal\FileStore;
use App\Services\SettingsService;
use Illuminate\Support\Number;
use Symfony\Component\Mime\MimeTypes;

/**
 * How the Files app, its Trash and the Storage card show files and storage.
 */
final class FileDisplay
{
    /**
     * The first Storage count on a page load stops after this.
     */
    public const FIRST_COUNT_SECONDS = 2.0;

    /**
     * The settings of the page's uploader (files/uploader.blade.php). With
     * $share, uploads go into that folder shared with the user; the
     * uploads it remembers for a reload are kept apart from the user's own.
     *
     * @return array<string, mixed>
     */
    public static function uploader(User $user, ?int $share = null): array
    {
        return [
            'start' => route('filament.portal.files.uploads.start', $share === null ? [] : ['share' => $share]),
            'upload' => route('filament.portal.files.uploads.chunk', ['upload' => '__UPLOAD__']),
            'token' => csrf_token(),
            'user' => (int) $user->getKey(),
            'scope' => $share === null ? '' : 'share:'.$share,
            'chunk' => ChunkedUploads::chunkSize(),
            'limit' => FileStore::uploadLimit(),
            'folderLimit' => FileStore::FOLDER_UPLOAD_LIMIT,
            'text' => [
                'tooMany' => __('A folder upload takes at most :count files. Choose a smaller folder.', ['count' => Number::format(FileStore::FOLDER_UPLOAD_LIMIT)]),
                'queued' => __('Waiting'),
                'done' => __('Uploaded'),
                'failedShort' => __('Failed'),
                'summary' => __(':done of :total files uploaded'),
                'failedCount' => __(':count failed'),
                'exists' => __('Already there'),
                'cancelled' => __('Cancelled'),
                'skipped' => __('Skipped'),
                'tooLarge' => __('The file is larger than the maximum upload size of :size MB.', ['size' => intdiv(FileStore::uploadLimit(), 1048576)]),
                'network' => __('The connection was lost. Retry to go on where it stopped.'),
                'failed' => __('The upload failed.'),
                'unreadable' => __('The dropped files could not be read. Open New and choose Upload file or Upload folder.'),
            ],
        ];
    }

    /**
     * "2 files, 1 folder", leaving out a kind there is none of.
     */
    public static function itemsText(int $files, int $folders): string
    {
        $parts = [];

        if ($files > 0 || $folders === 0) {
            $parts[] = trans_choice(':count file|:count files', $files, ['count' => Number::format($files)]);
        }

        if ($folders > 0) {
            $parts[] = trans_choice(':count folder|:count folders', $folders, ['count' => Number::format($folders)]);
        }

        return implode(', ', $parts);
    }

    /**
     * The last count of the user's files with the changes since, and the
     * Trash. Without a count, one is queued for the worker (null:
     * "Counting…"), or made now within a short budget when no worker runs.
     *
     * @return array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}|null
     */
    public static function storage(User $user): ?array
    {
        $usage = app(FileUsage::class);
        $usage->settleUser($user);

        return $usage->currentForUser($user) ?? $usage->requestUserCount($user, self::FIRST_COUNT_SECONDS);
    }

    /**
     * How much of the user's quota the files and the Trash take, for the
     * bar; null without a quota. Any use shows at least 1%; past the quota
     * it goes over 100.
     *
     * @param  array{bytes: int, files: int, trash_bytes: int, trash_files: int, counted_at: int, complete: bool}  $storage
     * @return array{percent: int, text: string, color: string}|null
     */
    public static function quota(User $user, array $storage): ?array
    {
        $limit = FileQuota::limit($user);

        if ($limit === null) {
            return null;
        }

        $used = $storage['bytes'] + $storage['trash_bytes'];
        $ratio = $used / $limit;
        $percent = $used > 0 && $ratio < 0.01 ? 1 : (int) floor($ratio * 100);

        return [
            'percent' => $percent,
            'text' => __(':percent% used of :size', ['percent' => Number::format($percent), 'size' => Number::fileSize($limit, 0, 1)]),
            'color' => match (true) {
                $ratio >= 1 => 'danger',
                $ratio >= 0.9 => 'warning',
                default => 'primary',
            },
        ];
    }

    public static function icon(bool $folder, ?string $type): string
    {
        if ($folder) {
            return 'heroicon-o-folder';
        }

        return match (true) {
            $type === null => 'heroicon-o-document',
            str_starts_with($type, 'image/') => 'heroicon-o-photo',
            str_starts_with($type, 'video/') => 'heroicon-o-film',
            str_starts_with($type, 'audio/') => 'heroicon-o-musical-note',
            str_starts_with($type, 'text/'), $type === 'application/pdf' => 'heroicon-o-document-text',
            in_array($type, ['application/zip', 'application/x-7z-compressed', 'application/x-tar', 'application/gzip', 'application/x-rar-compressed'], true) => 'heroicon-o-archive-box',
            default => 'heroicon-o-document',
        };
    }

    /**
     * The type a file's name suggests; the content is not read.
     */
    public static function type(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $extension === '' ? null : (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null);
    }

    /**
     * "1.5 KB in 3 files", or "At least ..." when the count stopped early.
     *
     * @param  array{bytes: int, files: int, counted_at: int, complete: bool}  $storage
     */
    public static function storageText(array $storage): string
    {
        $replace = ['size' => Number::fileSize($storage['bytes'], 0, 1), 'count' => Number::format($storage['files'])];

        return $storage['complete']
            ? trans_choice(':size in :count file|:size in :count files', $storage['files'], $replace)
            : trans_choice('At least :size in :count file|At least :size in :count files', $storage['files'], $replace);
    }

    /**
     * "2 items in the Trash, 1.5 KB" for the Storage box and card; null when
     * the trash is empty.
     *
     * @param  array{bytes: int, files: int, items: int}  $size
     */
    public static function trashText(array $size): ?string
    {
        if ($size['items'] === 0) {
            return null;
        }

        return trans_choice(':count item in the Trash, :size|:count items in the Trash, :size', $size['items'], ['count' => Number::format($size['items']), 'size' => Number::fileSize($size['bytes'], 0, 1)]);
    }

    /**
     * The user's calendar and contact bytes for the Storage box and card, for
     * the services that are on.
     *
     * @return list<array{label: string, size: string}>
     */
    public static function davUsage(User $user): array
    {
        $settings = app(SettingsService::class);
        $bytes = app(DavUsage::class)->forUser($user);
        $lines = [];

        if ((bool) $settings->get('caldav')) {
            $lines[] = ['label' => __('Calendar data'), 'size' => Number::fileSize($bytes['calendars'], 0, 1)];
        }

        if ((bool) $settings->get('carddav')) {
            $lines[] = ['label' => __('Contact data'), 'size' => Number::fileSize($bytes['contacts'], 0, 1)];
        }

        return $lines;
    }
}
