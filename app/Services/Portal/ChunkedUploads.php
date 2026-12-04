<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Dav\UploadTooLarge;
use App\Services\FileQuota;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\RequestBody;
use Sabre\DAV\Exception as DavException;

/**
 * Large uploads from the portal's Files page in chunks (PR 61). start()
 * checks the target as FileStore does and makes an upload file in the file
 * storage's uploads folder, with its owner, target and size in a JSON file
 * beside it; chunk() appends the chunks in order; the last one moves the
 * file into place through FileStore, with the checks again. An upload is
 * the signed-in user's only: another user's id is NotFound, like a missing
 * one. Unfinished uploads are removed by the stale-upload cleanup a day
 * after their last chunk; a refused chunk removes its upload at once.
 */
final class ChunkedUploads
{
    /**
     * Bytes per chunk, below the request limit.
     */
    public const CHUNK = 8 * 1048576;

    public function __construct(
        private FileStorage $storage,
        private FileStore $files,
    ) {}

    /**
     * The chunk size the browser sends: CHUNK, or less where PHP's request
     * limit is lower.
     */
    public static function chunkSize(): int
    {
        $limit = app(RequestBody::class)->maxBytes();

        return $limit > 0 ? max(65536, min(self::CHUNK, $limit - 65536)) : self::CHUNK;
    }

    /**
     * $path is the file's folder in a folder upload (PR 103), relative to
     * $folder; its folders are made once the size and free space allow it.
     *
     * @return array{id: string, chunk: int}
     */
    public function start(User $user, string $folder, string $name, int $size, bool $replace, string $path = ''): array
    {
        if ($path !== '') {
            if ($size < 0 || $size > FileStore::uploadLimit()) {
                throw FileStore::tooLarge();
            }

            $this->guard(fn () => $this->storage->ensureFreeSpace($size, true));
            // Before the folders are made; checkUpload() checks a replaced file.
            $this->guard(fn () => app(FileQuota::class)->ensureRoom($user, $replace ? 0 : $size));
            $folder = $this->files->uploadFolder($user, $folder, $path);
        }

        $target = $this->files->checkUpload($user, $folder, $name, $size, $replace);
        $this->guard(fn () => $this->storage->ensureFreeSpace($size, true));
        $id = bin2hex(random_bytes(16));
        $path = $this->guard(fn (): string => $this->storage->startChunkedUpload($id));

        $meta = json_encode([
            'user' => (int) $user->getKey(),
            'folder' => $target['folder'],
            'name' => $target['name'],
            'size' => $size,
            'replace' => $replace,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        if (@file_put_contents($path.'.json', $meta) !== strlen($meta)) {
            $this->remove($path);

            throw new InvalidItem('There is not enough free space on the server.');
        }

        return ['id' => $id, 'chunk' => self::chunkSize()];
    }

    /**
     * Appends a chunk at $offset; the last one places the file.
     *
     * @param  resource|string  $data
     * @return array{received: int, done: bool, entry: ?FileEntry}
     */
    public function chunk(User $user, string $id, int $offset, mixed $data): array
    {
        [$path, $meta] = $this->upload($user, $id);
        @touch($path.'.json');

        try {
            $received = $this->storage->appendChunk($path, $offset, $data, $meta['size']);
        } catch (UploadTooLarge) {
            $this->remove($path);

            throw $meta['size'] < FileStore::uploadLimit()
                ? new InvalidItem('The upload is larger than the size it announced.')
                : FileStore::tooLarge();
        } catch (DavException $exception) {
            $this->remove($path);

            throw new InvalidItem($exception->getMessage(), 0, $exception);
        }

        if ($received < $meta['size']) {
            return ['received' => $received, 'done' => false, 'entry' => null];
        }

        try {
            $entry = $this->files->placeUpload($user, $meta['folder'], $meta['name'], $path, $meta['replace']);
        } finally {
            $this->remove($path);
        }

        return ['received' => $received, 'done' => true, 'entry' => $entry];
    }

    /**
     * The bytes the upload holds, to go on after a failed chunk.
     */
    public function received(User $user, string $id): int
    {
        [$path] = $this->upload($user, $id);
        clearstatcache(true, $path);

        return (int) filesize($path);
    }

    public function cancel(User $user, string $id): void
    {
        [$path] = $this->upload($user, $id);
        $this->remove($path);
    }

    /**
     * The upload's file and what start() kept, for its owner only.
     *
     * @return array{0: string, 1: array{folder: string, name: string, size: int, replace: bool}}
     */
    private function upload(User $user, string $id): array
    {
        $path = $this->storage->chunkedUploadPath($id);

        if ($path === null || is_link($path) || ! is_file($path) || ! is_file($path.'.json')) {
            throw new NotFound;
        }

        $meta = json_decode((string) @file_get_contents($path.'.json'), true);

        if (! is_array($meta) || ($meta['user'] ?? null) !== (int) $user->getKey()) {
            throw new NotFound;
        }

        return [$path, [
            'folder' => (string) ($meta['folder'] ?? ''),
            'name' => (string) ($meta['name'] ?? ''),
            'size' => (int) ($meta['size'] ?? 0),
            'replace' => (bool) ($meta['replace'] ?? false),
        ]];
    }

    private function remove(string $path): void
    {
        @unlink($path);
        @unlink($path.'.json');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function guard(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DavException $exception) {
            throw new InvalidItem($exception->getMessage(), 0, $exception);
        }
    }
}
