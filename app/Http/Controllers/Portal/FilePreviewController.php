<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Services\Dav\FilesUnavailable;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FilePreview;
use App\Services\Portal\FileStore;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The bytes of an image, a PDF, a video or an office document for View in
 * Files (PR 104, 105 and 93), streamed inline with the type its content
 * shows. The path is in the query string, which logs leave out, and is
 * looked up again for the signed-in user. Any other file, a folder, an
 * image, PDF or office document over FilePreview::MAX_BYTES and another
 * user's path are 404, so the route never serves a page. One byte range is
 * answered with 206.
 */
final class FilePreviewController
{
    private const CHUNK_BYTES = 65536;

    public function __invoke(Request $request, FileStore $files, FilePreview $previews): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $path = $request->query('path');
        abort_unless(is_string($path) && $path !== '', 404);
        abort_unless(app(FilesVolume::class)->available(), 503, '', ['Retry-After' => (string) FilesUnavailable::RETRY_SECONDS]);

        try {
            $entry = $files->entryAt($user, $path);
            $preview = $previews->of($user, $entry);
            abort_if($preview === null || $preview['kind'] === FilePreview::TEXT || FilePreview::tooLarge($preview, (int) $entry->size), 404);
            $stream = $files->read($user, $path);
        } catch (NotFound) {
            abort(404);
        }

        $size = (int) (fstat($stream)['size'] ?? 0);
        $range = self::range($request->headers->get('Range'), $size);

        if ($range === false) {
            fclose($stream);

            return response('', 416, ['Content-Range' => 'bytes */'.$size]);
        }

        [$start, $end] = $range ?? [0, $size - 1];
        $length = $end - $start + 1;
        $headers = [
            'Content-Type' => $preview['type'],
            'Content-Length' => (string) $length,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $entry->name, FileDownloadController::fallback($entry->name)),
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => 'sandbox',
        ];

        if ($range !== null) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }

        return new StreamedResponse(static function () use ($stream, $start, $length): void {
            try {
                if ($start > 0) {
                    fseek($stream, $start);
                }

                while ($length > 0) {
                    $chunk = fread($stream, min(self::CHUNK_BYTES, $length));

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                    $length -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $range === null ? 200 : 206, $headers);
    }

    /**
     * One range of "bytes=": its first and last byte, null to send the whole
     * file (no range, several, or one that is not valid), false when it
     * starts past the end.
     *
     * @return array{int, int}|false|null
     */
    private static function range(?string $header, int $size): array|false|null
    {
        if ($header === null || preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $match) !== 1 || $match[1].$match[2] === '') {
            return null;
        }

        if ($match[1] === '') {
            $suffix = (int) $match[2];

            return $suffix === 0 || $size === 0 ? false : [max(0, $size - $suffix), $size - 1];
        }

        $start = (int) $match[1];

        if ($match[2] !== '' && (int) $match[2] < $start) {
            return null;
        }

        if ($start >= $size) {
            return false;
        }

        return [$start, $match[2] === '' ? $size - 1 : min((int) $match[2], $size - 1)];
    }
}
