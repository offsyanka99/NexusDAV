<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileStore;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads a file of the signed-in user's home (PR 60), streamed from
 * FileStore so a large file is never held in memory. The path is in the
 * query string, which logs leave out, so no file name reaches a log line.
 * Any file is sent as an attachment of type application/octet-stream, so a
 * browser never renders it.
 */
final class FileDownloadController
{
    public function __invoke(Request $request, FileStore $files): StreamedResponse
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $path = $request->query('path');
        abort_unless(is_string($path) && $path !== '', 404);

        try {
            $entry = $files->entryAt($user, $path);
            abort_if($entry->folder, 404);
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

    /**
     * The name for browsers that do not read filename*: printable ASCII
     * without the characters the header may not hold.
     */
    private static function fallback(string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', Str::ascii($name));

        return trim($ascii) === '' ? 'download' : $ascii;
    }
}
