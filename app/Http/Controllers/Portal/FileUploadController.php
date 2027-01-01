<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Services\Dav\ChunkOffset;
use App\Services\Dav\FilesUnavailable;
use App\Services\Dav\StorageCounting;
use App\Services\Portal\ChunkedUploads;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\FileStore;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Sabre\DAV\Exception\InsufficientStorage;

/**
 * The portal's chunked uploads (PR 61), for the Files page: start, the
 * chunks in order, the bytes received (to go on after a failed chunk), and
 * cancel. A route of the portal panel, so the portal session and CSRF
 * apply; ChunkedUploads checks the owner of the upload and FileStore the
 * target. Answers are JSON with a message in the user's language. No file
 * name is in the address, so none reaches the request log. The query
 * `share` of start names a folder shared with the user (FileShares).
 */
final class FileUploadController
{
    public function start(Request $request): JsonResponse
    {
        $folder = $request->input('folder', '');
        $path = $request->input('path', '');
        $name = $request->input('name');
        $size = $request->input('size');
        $share = $request->query('share');
        $shareId = $share === null ? null : filter_var($share, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (! is_string($folder ?? '') || ! is_string($path ?? '') || ! is_string($name) || ! is_int($size) || $shareId === false) {
            return $this->refusal(new InvalidItem('The upload is not valid.'));
        }

        return $this->answer(function () use ($folder, $path, $name, $size, $request, $shareId): JsonResponse {
            $started = $this->uploads()->start($this->user(), (string) $folder, $name, $size, $request->boolean('replace'), (string) $path, $shareId);

            return response()->json($started, 201);
        });
    }

    public function chunk(Request $request, string $upload): JsonResponse
    {
        $offset = filter_var($request->query('offset'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($offset === false) {
            return $this->refusal(new InvalidItem('The upload is not valid.'));
        }

        return $this->answer(function () use ($request, $upload, $offset): JsonResponse {
            $result = $this->uploads()->chunk($this->user(), $upload, $offset, $request->getContent(true), $request->boolean('replace'));

            if ($result['done']) {
                PortalLog::info('Portal file uploaded', ['username' => $this->user()->username]);
            }

            return response()->json(['received' => $result['received'], 'done' => $result['done']]);
        });
    }

    public function status(string $upload): JsonResponse
    {
        return $this->answer(fn (): JsonResponse => response()->json(['received' => $this->uploads()->received($this->user(), $upload)]));
    }

    public function cancel(string $upload): JsonResponse
    {
        return $this->answer(function () use ($upload): JsonResponse {
            $this->uploads()->cancel($this->user(), $upload);

            return response()->json(['cancelled' => true]);
        });
    }

    /**
     * @param  Closure(): JsonResponse  $operation
     */
    private function answer(Closure $operation): JsonResponse
    {
        try {
            return $operation();
        } catch (ChunkOffset $exception) {
            return response()->json(['code' => 'offset', 'received' => $exception->received], 409);
        } catch (PortalException $exception) {
            return $this->refusal($exception);
        }
    }

    private function refusal(PortalException $exception): JsonResponse
    {
        $notification = PortalErrors::notification($exception);
        $status = match (true) {
            $exception instanceof NotFound => 404,
            $exception instanceof AlreadyExists => 409,
            $exception instanceof LockedItem => 423,
            $exception->getPrevious() instanceof InsufficientStorage => 507,
            $exception->getMessage() === FileStore::tooLarge()->getMessage() => 413,
            $exception->getMessage() === FileStore::UNAVAILABLE => 503,
            default => 422,
        };
        $retry = match (true) {
            $exception->getPrevious() instanceof StorageCounting => StorageCounting::RETRY_SECONDS,
            $status === 503 => FilesUnavailable::RETRY_SECONDS,
            default => null,
        };

        return response()->json([
            'code' => $exception instanceof AlreadyExists ? 'exists' : null,
            'message' => trim($notification->getTitle().' '.($notification->getBody() ?? '')),
        ], $status, $retry === null ? [] : ['Retry-After' => (string) $retry]);
    }

    private function uploads(): ChunkedUploads
    {
        return app(ChunkedUploads::class);
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
