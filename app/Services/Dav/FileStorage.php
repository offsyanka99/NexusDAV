<?php

namespace App\Services\Dav;

use App\Models\User;
use App\Services\FileQuota;
use FilesystemIterator;
use Normalizer;
use RuntimeException;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\InsufficientStorage;

/**
 * The disk side of Files (PR 28 of the Version 1.x plan): one directory per
 * user under nexusdav.files.path (/data/files in the image), the rules for a
 * name, writes that land whole or not at all, and deletes that never follow a
 * symbolic link.
 *
 * Uploads are written into UPLOADS, a directory beside the homes on the same
 * volume, and renamed into place. A username starts with a letter or digit,
 * so it can never be that name.
 *
 * A PUT sets the upload limit and the announced length (expectUpload()); a
 * COPY or a LOCK that writes through the same nodes has neither. A full disk
 * answers 507, and so does a write that would leave less free space than
 * the Keep this much free space setting (PR 76).
 *
 * Every write into a home reserves its bytes in its owner's quota before a
 * byte is written and gives back what it did not use, and every delete is
 * recorded (FileQuota); a write into UPLOADS is not, until it is moved into
 * a home.
 */
class FileStorage
{
    public const UPLOADS = '.uploads';

    /**
     * Beside the homes, outside every WebDAV home: the trash (PR 86) of each
     * user at .meta/<username>/trash. Like UPLOADS it cannot be a username.
     */
    public const META = '.meta';

    private const FREE_SPACE_SECONDS = 5.0;

    /**
     * @var array{at: float, bytes: ?int}|null
     */
    private static ?array $free = null;

    /**
     * Bytes, the name limit of ext4, ZFS and most other filesystems.
     */
    public const MAX_NAME_BYTES = 255;

    /**
     * Uploads left behind by a killed process are removed after this long.
     */
    private const STALE_UPLOAD_SECONDS = 86400;

    private const CHUNK = 1048576;

    private ?int $uploadLimit = null;

    private ?int $expectedLength = null;

    private ?string $lastError = null;

    /**
     * Folders makeNewDirectory() made through this instance.
     *
     * @var array<string, true>
     */
    private array $made = [];

    /**
     * Limits for the next write: the most bytes it may have, and the length
     * the client announced in Content-Length. Null for no check.
     */
    public function expectUpload(?int $limitBytes, ?int $length): void
    {
        $this->uploadLimit = $limitBytes;
        $this->expectedLength = $length;
    }

    public function uploadLimit(): ?int
    {
        return $this->uploadLimit;
    }

    public function root(): string
    {
        $path = rtrim((string) config('nexusdav.files.path'), '/');

        if ($path === '') {
            throw new RuntimeException('nexusdav.files.path is not set.');
        }

        return $path;
    }

    /**
     * The folder the web container and the worker share (nexusdav.data_path,
     * /data in the image), or else the folder that holds the root.
     */
    public function dataPath(): string
    {
        $path = rtrim((string) config('nexusdav.data_path'), '/');

        return $path !== '' ? $path : dirname($this->root());
    }

    /**
     * The names in the root that are NexusDAV's: the homes and META, and
     * UPLOADS when asked. Anything else there, such as the snapshot folder
     * (.zfs) or lost+found of a volume of its own, is never counted, backed
     * up, moved or deleted. The root itself is never renamed: it can be a
     * mount point.
     *
     * @return list<string>
     */
    public function rootEntries(bool $withUploads = false): array
    {
        $root = $this->root();
        clearstatcache(true, $root);

        if (! is_dir($root)) {
            return [];
        }

        $names = [];

        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            $name = $entry->getFilename();

            if (self::isRootEntry($name) || ($withUploads && $name === self::UPLOADS)) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }

    /**
     * A home or META.
     */
    public static function isRootEntry(string $name): bool
    {
        return $name === self::META || preg_match(User::USERNAME_PATTERN, $name) === 1;
    }

    public function homePath(string $username): string
    {
        if (preg_match(User::USERNAME_PATTERN, $username) !== 1) {
            throw new RuntimeException('Not a valid username for a file home.');
        }

        return $this->root().'/'.$username;
    }

    public function homeExists(string $username): bool
    {
        $path = $this->homePath($username);

        return ! is_link($path) && is_dir($path);
    }

    /**
     * Creates the home on first use, owned by the app user.
     */
    public function ensureHome(string $username): string
    {
        $path = $this->homePath($username);

        if (is_link($path)) {
            throw new RuntimeException('The file home of '.$username.' is a symbolic link; it is not served.');
        }

        if (! is_dir($path)) {
            $this->makeDirectory($this->root(), true);
            $this->makeDirectory($path);
        }

        return $path;
    }

    /**
     * Removes a deleted user's home. It is renamed out of the way first, so a
     * user created again with the same name starts with an empty home even if
     * the removal stops half way.
     */
    public function deleteHome(string $username): void
    {
        $path = $this->homePath($username);
        $meta = $this->root().'/'.self::META.'/'.$username;

        foreach ([$path => 'deleted-', $meta => 'deleted-trash-'] as $entry => $prefix) {
            if (! is_link($entry) && ! file_exists($entry)) {
                continue;
            }

            $trash = $this->uploadsDirectory().'/'.$prefix.$username.'-'.bin2hex(random_bytes(6));

            if (! @rename($entry, $trash)) {
                throw new RuntimeException('Could not move the file home of '.$username.' out of the way.');
            }

            $this->deleteTree($trash);
        }
    }

    /**
     * A name sent by a client for a new file or folder: refused or returned
     * in Unicode NFC, so a name typed on macOS (NFD) and on Linux (NFC) is
     * the same file.
     */
    public function newName(string $name): string
    {
        $this->refuseTraversal($name);

        if (! mb_check_encoding($name, 'UTF-8')) {
            throw new BadRequest('The name is not valid UTF-8.');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new BadRequest('The name contains a control character.');
        }

        $normal = Normalizer::normalize($name, Normalizer::FORM_C);

        if (! is_string($normal) || $normal === '') {
            throw new BadRequest('The name is not valid Unicode.');
        }

        if (strlen($normal) > self::MAX_NAME_BYTES) {
            throw new BadRequest('The name is longer than '.self::MAX_NAME_BYTES.' bytes.');
        }

        return $normal;
    }

    /**
     * A name looked up in a folder. Null when no file could have it, so the
     * caller answers 404; "." and ".." are refused outright.
     */
    public function lookupName(string $name): ?string
    {
        try {
            return $this->newName($name);
        } catch (BadRequest) {
            return null;
        }
    }

    /**
     * An entry the server serves: a file or a folder, not a symbolic link,
     * a device, a socket or a pipe.
     */
    public function served(string $path): bool
    {
        return ! is_link($path) && (is_file($path) || is_dir($path));
    }

    /**
     * Anything at the path, including a symbolic link whose target is gone.
     *
     * @phpstan-impure
     */
    public function taken(string $path): bool
    {
        return is_link($path) || file_exists($path);
    }

    /**
     * Writes the data to a new file in the uploads directory and renames it
     * over the target, so the target is either the old file or the whole new
     * one, never a part. The temporary file is removed on any failure. $place,
     * when given, is called with the rename and must call it.
     *
     * With $whenTaken the target must be a new name (PR 123): the file is
     * placed with moveEntry(), which never replaces an entry, and when the
     * name was taken in between $whenTaken is called. It frees the name and
     * returns true for one more try, returns false to give up (write()
     * returns false), or throws.
     *
     * @param  resource|string|null  $data
     * @param  (\Closure(): bool)|null  $whenTaken
     */
    public function write(string $target, mixed $data, ?\Closure $place = null, ?\Closure $whenTaken = null): bool
    {
        $owner = $this->ownerOf($target);
        $replaced = $whenTaken === null ? $this->fileSize($target) : null;
        $announced = is_string($data) ? strlen($data) : $this->expectedLength;
        $reserved = 0;
        $placed = false;
        $temporary = null;

        try {
            if ($owner !== null && $announced !== null) {
                $this->quota()->reserve($owner, $announced - ($replaced ?? 0));
                $reserved = $announced - ($replaced ?? 0);
            }

            $this->ensureFreeSpace(is_string($data) ? strlen($data) : 0);
            $temporary = $this->temporaryFile('upload-');
            $written = $this->fill($temporary, $data);
            // A body of unknown length is checked once it is written.
            $this->ensureFreeSpace(0, true);

            if ($owner !== null && $written - ($replaced ?? 0) !== $reserved) {
                $this->quota()->reserve($owner, $written - ($replaced ?? 0) - $reserved);
                $reserved = $written - ($replaced ?? 0);
            }

            @chmod($temporary, 0666 & ~umask());

            $rename = function () use ($temporary, $target, $whenTaken, &$placed): void {
                if ($whenTaken !== null) {
                    $placed = $this->moveEntry($temporary, $target) || ($whenTaken() && $this->moveEntry($temporary, $target));

                    return;
                }

                if (is_link($target)) {
                    throw new Forbidden('This name cannot be used.');
                }

                if (! @rename($temporary, $target)) {
                    throw new RuntimeException('Could not move an upload into place.');
                }

                $placed = true;
            };

            // The caller may run the rename inside its own check (the portal
            // checks the DAV lock again right before it).
            $place === null ? $rename() : $place($rename);

            if ($placed && $owner !== null && $replaced === null) {
                $this->quota()->record($owner, 0, 1);
            }
        } finally {
            if (! $placed && $owner !== null && $reserved !== 0) {
                $this->quota()->record($owner, -$reserved, 0);
            }

            if ($temporary !== null && file_exists($temporary)) {
                @unlink($temporary);
            }
        }

        clearstatcache(true, $target);

        return $placed;
    }

    /**
     * Streams a file onto a name that must be free. Returns false when that
     * name is taken. A symbolic link is neither read nor written through.
     * $place runs the rename, as write() does, so the caller can check a
     * lock in the same moment the name is taken. The bytes are not held in
     * memory, and the upload size limit does not apply: the file is already
     * stored.
     */
    public function copyFile(string $from, string $to, ?\Closure $place = null): bool
    {
        if (is_link($from) || ! is_file($from)) {
            throw new RuntimeException('Could not copy a file.');
        }

        if (is_link($to) || $this->taken($to)) {
            return false;
        }

        $size = filesize($from);
        $size = $size === false ? 0 : $size;
        $owner = $this->ownerOf($to);
        $reserved = 0;
        $moved = false;
        $in = false;
        $temporary = null;

        try {
            if ($owner !== null) {
                $this->quota()->reserve($owner, $size);
                $reserved = $size;
            }

            $this->ensureFreeSpace($size);
            $in = $this->quietly(fn () => fopen($from, 'rb'));

            if ($in === false) {
                throw new RuntimeException('Could not copy a file.');
            }

            $temporary = $this->temporaryFile('copy-');
            $written = $this->fill($temporary, $in);
            $this->ensureFreeSpace(0, true);

            if ($owner !== null && $written !== $reserved) {
                $this->quota()->reserve($owner, $written - $reserved);
                $reserved = $written;
            }

            @chmod($temporary, 0666 & ~umask());

            // moveEntry leaves a taken name in place, a symbolic link
            // included, so the copy never writes through one.
            $rename = function () use ($temporary, $to, &$moved): bool {
                return $moved = $this->moveEntry($temporary, $to);
            };

            $copied = $place === null ? $rename() : (bool) $place($rename);

            if ($moved && $owner !== null) {
                $this->quota()->record($owner, 0, 1);
            }

            return $copied;
        } finally {
            if (! $moved && $owner !== null && $reserved !== 0) {
                $this->quota()->record($owner, -$reserved, 0);
            }

            if ($in !== false) {
                fclose($in);
            }

            if ($temporary !== null && file_exists($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * A new, empty file for a chunked upload (the portal's large uploads,
     * PR 61) in the uploads directory. Its name starts with "upload-", so it
     * is removed with the other stale uploads a day after its last change.
     */
    public function startChunkedUpload(string $id): string
    {
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1) {
            throw new RuntimeException('Not a valid upload id.');
        }

        $directory = $this->uploadsDirectory();
        $this->removeStaleUploads($directory);
        $path = $this->chunkedUploadPath($id);
        $out = $this->quietly(fn () => fopen($path, 'xb'));

        if ($out === false) {
            throw $this->writeFailure('Could not create a file for an upload.');
        }

        fclose($out);

        return $path;
    }

    /**
     * Where a chunked upload of that id is written; null for an id that
     * cannot be one.
     */
    public function chunkedUploadPath(string $id): ?string
    {
        return preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? $this->root().'/'.self::UPLOADS.'/upload-chunked-'.$id : null;
    }

    /**
     * Writes a chunk at $offset of a chunked upload and returns the bytes it
     * now holds. A chunk sent again (a retry) replaces what was there from
     * its offset; an offset past the end is ChunkOffset. The file never holds
     * more than $max bytes (UploadTooLarge), and a chunk that fails is taken
     * back, so the file always ends where a chunk ended.
     *
     * @param  resource|string  $data
     */
    public function appendChunk(string $path, int $offset, mixed $data, int $max): int
    {
        $out = is_link($path) ? false : $this->quietly(fn () => fopen($path, 'r+b'));

        if ($out === false) {
            throw new RuntimeException('Could not open an upload.');
        }

        flock($out, LOCK_EX);

        try {
            clearstatcache(true, $path);
            $size = (int) (fstat($out)['size'] ?? 0);

            if ($offset < 0 || $offset > $size) {
                throw new ChunkOffset($size);
            }

            try {
                $this->ensureFreeSpace(is_string($data) ? strlen($data) : 0);
                ftruncate($out, $offset);
                fseek($out, $offset);
                $written = 0;

                if (is_string($data)) {
                    $data = [$data];
                }

                foreach (is_array($data) ? $data : $this->reads($data) as $chunk) {
                    $written += strlen($chunk);

                    if ($offset + $written > $max) {
                        throw UploadTooLarge::forLimit($max);
                    }

                    $this->writeString($out, $chunk);
                }

                if (! $this->quietly(fn () => fflush($out))) {
                    throw $this->writeFailure('Could not write an upload.');
                }

                $this->ensureFreeSpace(0, true);
            } catch (\Throwable $exception) {
                @ftruncate($out, $offset);

                throw $exception;
            }

            return $offset + $written;
        } finally {
            flock($out, LOCK_UN);
            fclose($out);
        }
    }

    /**
     * Moves a file or folder to a name that must be free, in one step, so
     * two writers cannot both take the name and the second replace the
     * first (review, issue 3). A file is hard-linked to the new name (which
     * fails when the name exists) and then unlinked; where the volume has no
     * hard links, an empty file is created exclusively and replaced. A
     * folder renames over an empty folder created exclusively. Returns false
     * when the name is taken.
     */
    public function moveToFreeName(string $from, string $to): bool
    {
        if (is_link($from) || ! file_exists($from)) {
            throw new RuntimeException('Could not move a file or folder.');
        }

        // An upload or a restore from the Trash arriving in a home; a move inside it changes nothing.
        $owner = $this->ownerOf($to);
        $arriving = $owner !== null && $this->ownerOf($from) !== $owner ? $this->measure($from) : null;
        // A restore moves the bytes out of the owner's Trash, which is in the quota too.
        $fromTrash = $owner !== null && str_starts_with($from, $this->root().'/'.self::META.'/'.$owner.'/trash/');
        $change = $arriving === null ? null : [
            $arriving['bytes'],
            $arriving['files'],
            $fromTrash ? -$arriving['bytes'] : 0,
            $fromTrash ? -$arriving['files'] : 0,
        ];

        if ($owner !== null && $change !== null) {
            $this->quota()->reserve($owner, ...$change);
        }

        $moved = false;

        try {
            $moved = $this->moveEntry($from, $to);

            return $moved;
        } finally {
            if (! $moved && $owner !== null && $change !== null) {
                $this->quota()->record($owner, -$change[0], -$change[1], -$change[2], -$change[3]);
            }
        }
    }

    private function moveEntry(string $from, string $to): bool
    {
        if (is_dir($from)) {
            if (! @mkdir($to)) {
                return false;
            }

            if (! @rename($from, $to)) {
                @rmdir($to);

                throw new RuntimeException('Could not move a file or folder.');
            }

            clearstatcache();

            return true;
        }

        if ($this->hardLink($from, $to)) {
            @unlink($from);
            clearstatcache();

            return true;
        }

        if ($this->taken($to)) {
            return false;
        }

        $placeholder = @fopen($to, 'xb');

        if ($placeholder === false) {
            return false;
        }

        fclose($placeholder);

        if (! @rename($from, $to)) {
            @unlink($to);

            throw new RuntimeException('Could not move a file or folder.');
        }

        clearstatcache();

        return true;
    }

    /**
     * False when the name exists or the volume has no hard links.
     */
    protected function hardLink(string $from, string $to): bool
    {
        return @link($from, $to);
    }

    /**
     * Moves a finished upload over the target, as write() does with its
     * temporary file.
     */
    public function adopt(string $upload, string $target): void
    {
        if (is_link($target)) {
            throw new Forbidden('This name cannot be used.');
        }

        $owner = $this->ownerOf($target);
        $size = $this->fileSize($upload) ?? 0;
        $replaced = $this->fileSize($target);
        $reserved = $owner === null ? 0 : $size - ($replaced ?? 0);

        if ($owner !== null) {
            $this->quota()->reserve($owner, $reserved);
        }

        @chmod($upload, 0666 & ~umask());

        if (! @rename($upload, $target)) {
            if ($owner !== null) {
                $this->quota()->record($owner, -$reserved, 0);
            }

            throw new RuntimeException('Could not move an upload into place.');
        }

        clearstatcache(true, $target);

        if ($owner !== null && $replaced === null) {
            $this->quota()->record($owner, 0, 1);
        }
    }

    /**
     * @param  resource  $data
     * @return \Generator<int, string>
     */
    private function reads($data): \Generator
    {
        while (! feof($data)) {
            $chunk = @fread($data, self::CHUNK);

            if ($chunk === false || ($chunk === '' && ! feof($data))) {
                throw new RuntimeException('Could not read an upload.');
            }

            if ($chunk !== '') {
                yield $chunk;
            }
        }
    }

    public function makeDirectory(string $path, bool $parents = false): void
    {
        if (is_dir($path) && ! is_link($path)) {
            return;
        }

        if (! $this->quietly(fn () => mkdir($path, 0750, $parents)) && ! (is_dir($path) && ! is_link($path))) {
            throw $this->writeFailure('Could not create a directory for Files.');
        }

        clearstatcache(true, $path);
    }

    /**
     * Creates a folder that must not exist yet. False when the name is taken
     * or the folder could not be created, so a copy does not write into a
     * folder someone else just made.
     */
    public function makeNewDirectory(string $path): bool
    {
        if ($this->quietly(fn (): bool => mkdir($path, 0750)) !== true) {
            return false;
        }

        $this->made[$path] = true;

        return true;
    }

    /**
     * Whether makeNewDirectory() made this folder through this instance, so
     * no other request did.
     */
    public function made(string $path): bool
    {
        return isset($this->made[$path]);
    }

    /**
     * Deletes a file or a folder with everything in it. A symbolic link is
     * removed itself; what it points to is never touched.
     */
    public function deleteTree(string $path): void
    {
        $owner = $this->ownerOf($path);
        $freed = ['bytes' => 0, 'files' => 0];

        try {
            $this->removeTree($path, $freed);
        } finally {
            if ($owner !== null) {
                $this->quota()->record($owner, -$freed['bytes'], -$freed['files']);
            }
        }
    }

    /**
     * @param  array{bytes: int, files: int}  $freed
     */
    private function removeTree(string $path, array &$freed): void
    {
        if (is_link($path) || ! is_dir($path)) {
            $size = $this->fileSize($path);

            if ((is_link($path) || file_exists($path)) && ! @unlink($path)) {
                throw new RuntimeException('Could not delete a file.');
            }

            if ($size !== null) {
                $freed['bytes'] += $size;
                $freed['files']++;
            }

            clearstatcache(true, $path);

            return;
        }

        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            $this->removeTree($entry->getPathname(), $freed);
        }

        if (! @rmdir($path)) {
            throw new RuntimeException('Could not delete a folder.');
        }

        clearstatcache(true, $path);
    }

    private function refuseTraversal(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, "\0")) {
            throw new Forbidden('This name is not allowed.');
        }
    }

    /**
     * The bytes and files under a path as FileUsage counts them: regular
     * files, never through a symbolic link.
     *
     * @return array{bytes: int, files: int}
     */
    public function measure(string $path): array
    {
        $size = $this->fileSize($path);

        if ($size !== null || is_link($path) || ! is_dir($path)) {
            return ['bytes' => $size ?? 0, 'files' => $size === null ? 0 : 1];
        }

        $total = ['bytes' => 0, 'files' => 0];

        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            $inside = $this->measure($entry->getPathname());
            $total['bytes'] += $inside['bytes'];
            $total['files'] += $inside['files'];
        }

        return $total;
    }

    /**
     * The size of a regular file; null for anything else or nothing.
     */
    private function fileSize(string $path): ?int
    {
        clearstatcache(true, $path);
        $size = ! is_link($path) && is_file($path) ? @filesize($path) : false;

        return $size === false ? null : $size;
    }

    /**
     * The user whose home holds the path; null for UPLOADS and the root.
     */
    private function ownerOf(string $path): ?string
    {
        $root = $this->root().'/';

        if (! str_starts_with($path, $root)) {
            return null;
        }

        $first = explode('/', substr($path, strlen($root)), 2)[0];

        return preg_match(User::USERNAME_PATTERN, $first) === 1 ? $first : null;
    }

    private function quota(): FileQuota
    {
        return app(FileQuota::class);
    }

    /**
     * The file an upload is written to. Tests replace it to simulate a full
     * disk.
     *
     * @return resource|false
     */
    protected function openTemporary(string $path)
    {
        return @fopen($path, 'wb');
    }

    /**
     * @param  resource|string|null  $data
     * @return int the bytes written
     */
    private function fill(string $path, mixed $data): int
    {
        $out = $this->openTemporary($path);

        if ($out === false) {
            throw new RuntimeException('Could not open a temporary file for an upload.');
        }

        $done = false;
        $written = 0;

        try {
            if (is_resource($data)) {
                $written = $this->copyStream($data, $out);
            } elseif (is_string($data)) {
                $this->checkLimit(strlen($data));
                $this->writeString($out, $data);
                $written = strlen($data);
            } elseif ($data !== null) {
                throw new RuntimeException('Unsupported upload body.');
            }

            if (! $this->quietly(fn () => fflush($out))) {
                throw $this->writeFailure('Could not write an upload.');
            }

            if ($this->expectedLength !== null && $written !== $this->expectedLength) {
                throw new BadRequest('The upload ended after '.$written.' of '.$this->expectedLength.' bytes.');
            }

            $done = true;
        } finally {
            $closed = $this->quietly(fn () => fclose($out));

            // A write error already on its way is the one to report.
            if (! $closed && $done) {
                throw $this->writeFailure('Could not write an upload.');
            }
        }

        return $written;
    }

    /**
     * Read by read, not stream_copy_to_stream(): that maps a file-backed
     * stream (sabre's php://temp above 2 MB) without setting its end flag,
     * so a short copy could not be told from a whole one. Counting as it
     * reads stops an upload without Content-Length at the limit.
     *
     * @param  resource  $data
     * @param  resource  $out
     */
    private function copyStream($data, $out): int
    {
        $written = 0;

        while (! feof($data)) {
            $chunk = @fread($data, self::CHUNK);

            if ($chunk === false || ($chunk === '' && ! feof($data))) {
                throw new RuntimeException('Could not read an upload.');
            }

            $written += strlen($chunk);
            $this->checkLimit($written);
            $this->writeString($out, $chunk);
        }

        return $written;
    }

    private function checkLimit(int $bytes): void
    {
        if ($this->uploadLimit !== null && $bytes > $this->uploadLimit) {
            throw UploadTooLarge::forLimit($this->uploadLimit);
        }
    }

    /**
     * @param  resource  $out
     */
    private function writeString($out, string $data): void
    {
        $length = strlen($data);

        for ($written = 0; $written < $length; $written += $count) {
            $count = $this->quietly(fn () => fwrite($out, substr($data, $written)));

            if ($count === false || $count === 0) {
                throw $this->writeFailure('Could not write an upload.');
            }
        }
    }

    /**
     * Runs a filesystem call and keeps its warning. Laravel's error handler
     * takes warnings before error_get_last() sees them, and the warning is
     * what tells a full disk from another failure.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function quietly(callable $operation): mixed
    {
        $this->lastError = null;
        set_error_handler(function (int $level, string $message): bool {
            $this->lastError = $message;

            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 507 when the disk or a quota is full (ENOSPC, EDQUOT), otherwise a
     * server error that is logged.
     */
    private function writeFailure(string $message): \Throwable
    {
        $error = (string) $this->lastError;

        if (preg_match('/errno=(28|122)\b|No space left on device|Disk quota exceeded/i', $error) === 1) {
            return new InsufficientStorage('There is not enough free space on the server.');
        }

        return new RuntimeException($message.($error === '' ? '' : ' '.$error));
    }

    /**
     * An empty file for a folder download's archive (PR 103) in the uploads
     * directory. Its name starts with "upload-", so one left behind is
     * removed with the stale uploads.
     */
    public function temporaryArchive(): string
    {
        return $this->temporaryFile('upload-archive-');
    }

    /**
     * An empty file in the uploads directory. tempnam() falls back to the
     * system temp directory when it cannot write here (a full disk); that
     * is outside the data volume and is refused.
     */
    private function temporaryFile(string $prefix): string
    {
        $directory = $this->uploadsDirectory();
        $this->removeStaleUploads($directory);
        $temporary = $this->quietly(fn () => tempnam($directory, $prefix));

        if (! is_string($temporary)) {
            throw $this->writeFailure('Could not create a temporary file for an upload.');
        }

        if (dirname($temporary) !== (realpath($directory) ?: $directory)) {
            $failure = $this->writeFailure('Could not create a temporary file for an upload.');
            @unlink($temporary);

            throw $failure;
        }

        return $temporary;
    }

    private function uploadsDirectory(): string
    {
        $path = $this->root().'/'.self::UPLOADS;
        $this->makeDirectory($this->root(), true);
        $this->makeDirectory($path);

        return $path;
    }

    /**
     * Refuses a write that would leave the volume with less free space than
     * the Keep this much free space setting (PR 76): 507. $incoming is what
     * is about to be written, 0 when unknown or already written. The free
     * space is read at most every few seconds, unless $fresh.
     */
    public function ensureFreeSpace(int $incoming = 0, bool $fresh = false): void
    {
        $keep = max(0, (int) config('nexusdav.files.min_free_mb', 1024)) * 1024 * 1024;

        if ($keep === 0) {
            return;
        }

        $free = $this->freeBytes($fresh);

        if ($free !== null && $free - max(0, $incoming) < $keep) {
            // What is written now is removed again; the next write reads afresh.
            self::$free = null;

            throw new InsufficientStorage('There is not enough free space on the server.');
        }
    }

    private function freeBytes(bool $fresh): ?int
    {
        $now = microtime(true);

        if (! $fresh && self::$free !== null && $now - self::$free['at'] < self::FREE_SPACE_SECONDS) {
            return self::$free['bytes'];
        }

        try {
            $bytes = app(DiskSpace::class)->free($this->root());
        } catch (RuntimeException) {
            return null;
        }

        self::$free = ['at' => $now, 'bytes' => $bytes];

        return $bytes;
    }

    public static function forgetFreeSpace(): void
    {
        self::$free = null;
    }

    private function removeStaleUploads(string $directory): void
    {
        $cutoff = time() - self::STALE_UPLOAD_SECONDS;

        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            if (str_starts_with($entry->getFilename(), 'upload-') && ! $entry->isLink() && $entry->isFile() && $entry->getMTime() < $cutoff) {
                @unlink($entry->getPathname());
            }
        }
    }
}
