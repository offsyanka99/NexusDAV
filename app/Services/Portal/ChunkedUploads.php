<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\ChunkOffset;
use App\Services\Dav\FileStorage;
use App\Services\Dav\UploadTooLarge;
use App\Services\FileQuota;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\RequestBody;
use Sabre\DAV\Exception as DavException;
use Throwable;

/**
 * Large uploads from the portal's Files page in chunks (PR 61). start()
 * checks the target as FileStore does and makes an upload file in the file
 * storage's uploads folder, with its owner, target and size in a JSON file
 * beside it; chunk() appends the chunks in order; the last one moves the
 * file into place through FileStore, with the checks again. An upload is
 * the signed-in user's only: another user's id is NotFound, like a missing
 * one. The page can ask again after a reload and go on from the bytes held
 * (PR 82). Before every tenth chunk, and again before the file is placed,
 * the name, the lock, the quota and the free space are checked; a name taken
 * meanwhile leaves the upload in place so the same id can replace it.
 * Unfinished uploads are removed by the stale-upload cleanup a day after
 * their last chunk; a refused chunk removes its upload at once.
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
     * With $share, $folder is inside a folder shared with the user read and
     * write (FileShares), and the file goes to the owner's home, in the
     * owner's quota; every chunk checks the share again.
     *
     * @return array{id: string, chunk: int}
     */
    public function start(User $user, string $folder, string $name, int $size, bool $replace, string $path = '', ?int $share = null): array
    {
        $owner = $user;

        if ($share !== null) {
            $space = app(FileShares::class)->resolve($user, $share, $folder, true);
            $owner = $space['owner'];
            $folder = $space['path'];
        }

        if ($path !== '') {
            if ($size < 0 || $size > FileStore::uploadLimit()) {
                throw FileStore::tooLarge();
            }

            $this->guard(fn () => $this->storage->ensureFreeSpace($size, true));
            // Before the folders are made; checkUpload() checks a replaced file.
            $this->guard(fn () => app(FileQuota::class)->ensureRoom($owner, $replace ? 0 : $size));
            $folder = $this->files->uploadFolder($owner, $folder, $path);
        }

        $target = $this->files->checkUpload($owner, $folder, $name, $size, $replace);
        $this->guard(fn () => $this->storage->ensureFreeSpace($size, true));
        $id = bin2hex(random_bytes(16));
        $path = $this->guard(fn (): string => $this->storage->startChunkedUpload($id));

        try {
            $this->saveMeta($path, [
                'user' => (int) $user->getKey(),
                'share' => $share,
                'folder' => $target['folder'],
                'name' => $target['name'],
                'size' => $size,
                'replace' => $replace,
                'chunks' => 0,
            ]);
        } catch (InvalidItem $exception) {
            $this->remove($path);

            throw $exception;
        }

        return ['id' => $id, 'chunk' => self::chunkSize()];
    }

    /**
     * Appends a chunk at $offset; the last one places the file. $replace is
     * the page's Replace for a name taken while the upload was running: it is
     * kept on the upload and the finished file replaces the one that took the
     * name. A chunk past the bytes held is refused before that check.
     *
     * @param  resource|string  $data
     * @return array{received: int, done: bool, entry: ?FileEntry}
     */
    public function chunk(User $user, string $id, int $offset, mixed $data, bool $replace = false): array
    {
        [$path, $meta] = $this->upload($user, $id);

        try {
            $owner = $this->owner($user, $meta);
        } catch (Throwable $exception) {
            $this->remove($path);

            throw $exception;
        }

        if ($replace) {
            $meta['replace'] = true;
            $this->saveMeta($path, $meta);
        } else {
            @touch($path.'.json');
        }

        clearstatcache(true, $path);
        $held = (int) filesize($path);

        // Before the name is checked again, so a bad offset is not reported as a taken name.
        if ($offset < 0 || $offset > $held) {
            throw new ChunkOffset($held);
        }

        $continuing = $offset === $held;
        $number = $meta['chunks'] + 1;

        if ($replace || ($continuing && $number % 10 === 0)) {
            $this->recheck($owner, $path, $meta);
        }

        try {
            $received = $this->storage->appendChunk($path, $offset, $data, $meta['size']);
        } catch (ChunkOffset $exception) {
            throw $exception;
        } catch (UploadTooLarge) {
            $this->remove($path);

            throw $meta['size'] < FileStore::uploadLimit()
                ? new InvalidItem('The upload is larger than the size it announced.')
                : FileStore::tooLarge();
        } catch (DavException $exception) {
            $this->remove($path);

            throw new InvalidItem($exception->getMessage(), 0, $exception);
        }

        if ($continuing) {
            $meta['chunks'] = $number;
            // A missed count only delays the next check. The bytes stay.
            $this->saveMeta($path, $meta);
        } else {
            @touch($path.'.json');
        }

        if ($received < $meta['size']) {
            return ['received' => $received, 'done' => false, 'entry' => null];
        }

        try {
            $this->recheck($owner, $path, $meta);
            $entry = $this->files->placeUpload($owner, $meta['folder'], $meta['name'], $path, $meta['replace']);
        } catch (AlreadyExists $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->remove($path);

            throw $exception;
        }

        $this->remove($path);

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
     * @return array{0: string, 1: array{user: int, share: ?int, folder: string, name: string, size: int, replace: bool, chunks: int}}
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
            'user' => (int) $meta['user'],
            'share' => is_int($meta['share'] ?? null) ? $meta['share'] : null,
            'folder' => (string) ($meta['folder'] ?? ''),
            'name' => (string) ($meta['name'] ?? ''),
            'size' => (int) ($meta['size'] ?? 0),
            'replace' => (bool) ($meta['replace'] ?? false),
            'chunks' => (int) ($meta['chunks'] ?? 0),
        ]];
    }

    /**
     * Whose home the upload goes to: the user's, or for an upload into a
     * share the owner's, while the share still allows it and its folder is
     * still the one the upload started in.
     *
     * @param  array{user: int, share: ?int, folder: string, name: string, size: int, replace: bool, chunks: int}  $meta
     */
    private function owner(User $user, array $meta): User
    {
        if ($meta['share'] === null) {
            return $user;
        }

        $space = app(FileShares::class)->resolve($user, $meta['share'], '', true);

        if ($meta['folder'] !== $space['path'] && ! str_starts_with($meta['folder'], $space['path'].'/')) {
            throw new NotFound;
        }

        return $space['owner'];
    }

    /**
     * The name, the lock, the quota and the free space for the bytes still
     * to come. A name that is now taken leaves the upload in place.
     *
     * @param  array{user: int, share: ?int, folder: string, name: string, size: int, replace: bool, chunks: int}  $meta
     */
    private function recheck(User $user, string $path, array $meta): void
    {
        try {
            $this->files->checkUpload($user, $meta['folder'], $meta['name'], $meta['size'], $meta['replace']);
            clearstatcache(true, $path);
            $remaining = max(0, $meta['size'] - (int) filesize($path));
            $this->guard(fn () => $this->storage->ensureFreeSpace($remaining));
        } catch (AlreadyExists $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->remove($path);

            throw $exception;
        }
    }

    /**
     * @param  array{user: int, share: ?int, folder: string, name: string, size: int, replace: bool, chunks: int}  $meta
     */
    private function saveMeta(string $path, array $meta): void
    {
        $json = json_encode([
            'user' => $meta['user'],
            'share' => $meta['share'],
            'folder' => $meta['folder'],
            'name' => $meta['name'],
            'size' => $meta['size'],
            'replace' => $meta['replace'],
            'chunks' => $meta['chunks'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        if (@file_put_contents($path.'.json', $json) !== strlen($json)) {
            throw new InvalidItem('There is not enough free space on the server.');
        }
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
