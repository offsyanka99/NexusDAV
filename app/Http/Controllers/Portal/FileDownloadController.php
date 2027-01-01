<?php

namespace App\Http\Controllers\Portal;

use App\Filament\Portal\Files;
use App\Filament\Portal\SharedFiles;
use App\Models\User;
use App\Services\Dav\FilesUnavailable;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileShares;
use App\Services\Portal\FileStore;
use App\Services\Portal\FolderArchive;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads a file of the signed-in user's home (PR 60), streamed from
 * FileStore so a large file is never held in memory. The path is in the
 * query string, which logs leave out, so no file name reaches a log line.
 * Any file is sent as an attachment of type application/octet-stream, so a
 * browser never renders it. A folder is sent as a zip (PR 103, FolderArchive) made in the
 * uploads directory and removed once sent; a refusal returns to the folder
 * with a notification. With the query `share`, the path is inside a file or
 * folder shared with the user (FileShares), "" for the shared entry itself.
 */
final class FileDownloadController
{
    public function __invoke(Request $request, FileStore $files): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $path = $request->query('path', '');
        $share = $request->query('share');
        abort_unless(is_string($path) && ($path !== '' || $share !== null), 404);
        abort_unless(app(FilesVolume::class)->available(), 503, '', ['Retry-After' => (string) FilesUnavailable::RETRY_SECONDS]);
        $back = null;

        try {
            if ($share !== null) {
                $shareId = filter_var($share, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                abort_if($shareId === false, 404);
                $space = app(FileShares::class)->resolve($user, $shareId, $path, false);
                $user = $space['owner'];
                $path = $space['path'];
                $back = SharedFiles::getUrl(['share' => $shareId], panel: 'portal');
            }

            $entry = $files->entryAt($user, $path);

            if ($entry->folder) {
                return $this->archive($user, $entry, $back);
            }

            $stream = $files->read($user, $path);
        } catch (NotFound) {
            abort(404);
        }

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $entry->size,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $entry->name, self::fallback($entry->name)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function archive(User $user, FileEntry $entry, ?string $back): Response
    {
        @set_time_limit(0);

        try {
            $archive = app(FolderArchive::class)->archive($user, $entry->path);
        } catch (NotFound $exception) {
            throw $exception;
        } catch (PortalException $exception) {
            Notification::make()
                ->danger()
                ->title(__('The folder could not be downloaded.'))
                ->body($exception->body() ?? $exception->title())
                ->send();
            $slash = strrpos($entry->path, '/');

            return redirect()->to($back ?? Files::getUrl($slash === false ? [] : ['folder' => substr($entry->path, 0, $slash)], panel: 'portal'));
        }

        $name = $entry->name.'.zip';

        return new StreamedResponse(static function () use ($archive): void {
            try {
                readfile($archive);
            } finally {
                @unlink($archive);
            }
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) filesize($archive),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, self::fallback($name)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The name for browsers that do not read filename*: printable ASCII
     * without the characters the header may not hold.
     */
    public static function fallback(string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', Str::ascii($name));

        return trim($ascii) === '' ? 'download' : $ascii;
    }
}
