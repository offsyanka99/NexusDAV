<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\FileResource;
use App\Services\Dav\FileStorage;
use App\Services\Dav\FileTrash;
use App\Services\Dav\PropertyStorageBackend;
use App\Services\Dav\TrashedItem;
use App\Services\FileQuota;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Push\PushChanges;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Normalizer;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Locks\Backend\PDO as LockBackend;
use Sabre\DAV\Server;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

/**
 * The user's file home in the portal, through FileStorage with the rules of
 * WebDAV: names in Unicode NFC and the same refused names, symbolic links
 * neither listed nor followed, writes that land whole, the Maximum upload
 * size, a path a WebDAV client locked is LockedItem, and WebDAV-Push as the
 * DAV plugin sends it. The home is created on first use.
 *
 * Paths are relative to the home and use "/". A path that tries to leave
 * the home (".." or "." segments, a leading "/", encoded dots or slashes)
 * is NotFound, like a path that does not exist.
 */
final class FileStore
{
    /**
     * Files one folder upload takes (PR 103).
     */
    public const FOLDER_UPLOAD_LIMIT = 10000;

    /**
     * Files and folders one folder download holds (PR 103).
     */
    public const ARCHIVE_LIMIT = 10000;

    public const UNAVAILABLE = 'The file storage is not available. Ask your administrator.';

    public function __construct(private FileStorage $storage) {}

    /**
     * The folder's files and folders, folders first, then by name.
     *
     * @return list<FileEntry>
     */
    public function list(User $user, string $folder = ''): array
    {
        $target = $this->existing($user, $folder);

        if (! is_dir($target['absolute'])) {
            throw new NotFound;
        }

        $entries = [];

        foreach (new FilesystemIterator($target['absolute'], FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            $name = $entry->getFilename();
            $absolute = $target['absolute'].'/'.$name;

            // As FileDirectory::getChildren(): only names a client could have created.
            if ($this->storage->lookupName($name) !== $name || ! $this->storage->served($absolute)) {
                continue;
            }

            $entries[] = $this->entry($user, $absolute, $this->join($target['relative'], $name));
        }

        usort($entries, static fn (FileEntry $a, FileEntry $b): int => [$b->folder, mb_strtolower($a->name)] <=> [$a->folder, mb_strtolower($b->name)]);

        return $entries;
    }

    /**
     * Files and folders anywhere in the home whose name holds every word of
     * the text, ignoring case. The walk stops at $limit matches or after
     * $seconds; 'complete' is false then.
     *
     * @return array{entries: list<FileEntry>, complete: bool}
     */
    public function search(User $user, string $text, int $limit, float $seconds): array
    {
        $normal = Normalizer::normalize(mb_strtolower(trim($text)), Normalizer::FORM_C);
        $words = preg_split('/\s+/u', is_string($normal) ? $normal : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $home = $this->existing($user, '');

        if ($words === []) {
            return ['entries' => [], 'complete' => true];
        }

        $deadline = microtime(true) + $seconds;
        $entries = [];
        $stack = [[$home['absolute'], '']];
        $seen = 0;

        while ($stack !== []) {
            [$absolute, $relative] = array_pop($stack);

            try {
                $children = new FilesystemIterator($absolute, FilesystemIterator::SKIP_DOTS);
            } catch (UnexpectedValueException) {
                continue;
            }

            foreach ($children as $child) {
                /** @var \SplFileInfo $child */
                if (++$seen % 200 === 0 && microtime(true) > $deadline) {
                    return ['entries' => $entries, 'complete' => false];
                }

                $name = $child->getFilename();
                $path = $absolute.'/'.$name;

                if ($this->storage->lookupName($name) !== $name || ! $this->storage->served($path)) {
                    continue;
                }

                $childRelative = $this->join($relative, $name);
                $lower = mb_strtolower($name);

                if (array_all($words, static fn (string $word): bool => str_contains($lower, $word))) {
                    if (count($entries) >= $limit) {
                        return ['entries' => $entries, 'complete' => false];
                    }

                    $entries[] = $this->entry($user, $path, $childRelative);
                }

                if (is_dir($path)) {
                    $stack[] = [$path, $childRelative];
                }
            }
        }

        return ['entries' => $entries, 'complete' => true];
    }

    public function createFolder(User $user, string $parent, string $name): FileEntry
    {
        $target = $this->newEntry($user, $parent, $name);

        // A name taken since newEntry() checked it is not used (PR 123).
        if (! $this->storage->makeNewDirectory($target['absolute'])) {
            clearstatcache(true, $target['absolute']);

            if ($this->storage->taken($target['absolute'])) {
                throw new AlreadyExists(true);
            }

            $this->guard(fn () => $this->storage->makeDirectory($target['absolute']));
        }

        app(PushChanges::class)->fileChanged($target['dav'], false);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    /**
     * Writes a new file, or replaces the file of that name, with the
     * Maximum upload size. $length is the size the browser announced.
     *
     * @param  resource|string  $data
     */
    public function write(User $user, string $folder, string $name, mixed $data, ?int $length = null): FileEntry
    {
        $parent = $this->existing($user, $folder);

        if (! is_dir($parent['absolute'])) {
            throw new NotFound;
        }

        $name = $this->name($name);
        $target = $this->target($user, $parent, $name);

        if (is_link($target['absolute']) || is_dir($target['absolute'])) {
            throw new AlreadyExists(true);
        }

        $this->assertUnlocked($target['dav'], false);

        $limit = self::uploadLimit();

        if ($length !== null && $length > $limit) {
            throw self::tooLarge();
        }

        $this->storage->expectUpload($limit, $length);

        try {
            $this->guard(fn () => $this->storage->write($target['absolute'], $data, function (\Closure $rename) use ($target): void {
                $this->critical(function () use ($target, $rename): void {
                    $this->assertUnlocked($target['dav'], false);
                    $rename();
                });
            }));
        } finally {
            $this->storage->expectUpload(null, null);
        }

        app(PushChanges::class)->fileChanged($target['dav'], false);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    /**
     * Maximum upload size in bytes.
     */
    public static function uploadLimit(): int
    {
        return max(1, (int) config('nexusdav.files.max_upload_mb', 128)) * 1048576;
    }

    public static function tooLarge(): InvalidItem
    {
        return new InvalidItem('The file is larger than the maximum upload size of '.intdiv(self::uploadLimit(), 1048576).' MB.');
    }

    /**
     * Checks a chunked upload (PR 61) before its first chunk, as write()
     * checks a file: the folder, the name, no folder or link of that name, a
     * file of that name only when it is to be replaced, no lock, and the size
     * within Maximum upload size. Returns the folder and the name in the form
     * placeUpload() takes.
     *
     * @return array{folder: string, name: string}
     */
    public function checkUpload(User $user, string $folder, string $name, int $size, bool $replace): array
    {
        if ($size < 0 || $size > self::uploadLimit()) {
            throw self::tooLarge();
        }

        $target = $this->uploadTarget($user, $folder, $name, $replace);
        $replaced = $this->storage->measure($target['absolute'])['bytes'];
        $this->guard(fn () => app(FileQuota::class)->ensureRoom($user, $size - $replaced));

        return ['folder' => $target['folder'], 'name' => basename($target['absolute'])];
    }

    /**
     * The folder a file of a folder upload (PR 103) goes into: $path is the
     * file's folder relative to $folder, as the browser gives it
     * ("Photos/2024"). Each name follows the rules of a new name; an empty,
     * "." or ".." name or a leading "/" is refused. A missing folder is
     * created and pushed, an existing one is used, and a file or a symbolic
     * link with a folder's name refuses the upload.
     */
    public function uploadFolder(User $user, string $folder, string $path): string
    {
        $current = $this->existing($user, $folder);

        if (! is_dir($current['absolute'])) {
            throw new NotFound;
        }

        $names = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                throw new InvalidItem('The folder of the upload is not valid.');
            }

            $names[] = $this->name($segment);
        }

        foreach ($names as $name) {
            $target = $this->target($user, $current, $name);

            if (! is_link($target['absolute']) && is_dir($target['absolute'])) {
                $current = $target;

                continue;
            }

            if ($this->storage->taken($target['absolute'])) {
                throw new InvalidItem('A file has the name of a folder of the upload.');
            }

            $this->assertUnlocked($target['dav'], false);
            $created = $this->critical(function () use ($target): bool {
                $this->assertUnlocked($target['dav'], false);

                return $this->storage->makeNewDirectory($target['absolute']);
            });
            clearstatcache(true, $target['absolute']);

            if ($created) {
                app(PushChanges::class)->fileChanged($target['dav'], false);
            } elseif (is_link($target['absolute']) || ! is_dir($target['absolute'])) {
                // Not made by another upload of the same folder at the same time.
                throw new InvalidItem('The folder could not be created.');
            }

            $current = $target;
        }

        return $current['relative'];
    }

    /**
     * A zip of the folder for its download (PR 103), as a temporary file in
     * the uploads directory that the caller removes. Entries are named from
     * the folder with "/", stored uncompressed, and an empty folder is an
     * entry too. The walk lists what list() lists, so a symbolic link is
     * skipped and never followed. More than ARCHIVE_LIMIT entries, or less
     * free space than the files take, is refused before anything is
     * written. A lock does not stop a download, and nothing is pushed.
     */
    public function archive(User $user, string $path): string
    {
        $source = $this->existing($user, $path);

        if (! is_dir($source['absolute'])) {
            throw new NotFound;
        }

        $entries = [];
        $bytes = 0;
        $stack = [[$source['absolute'], '']];

        while ($stack !== []) {
            [$absolute, $relative] = array_pop($stack);

            try {
                $children = new FilesystemIterator($absolute, FilesystemIterator::SKIP_DOTS);
            } catch (UnexpectedValueException) {
                continue;
            }

            foreach ($children as $child) {
                /** @var \SplFileInfo $child */
                $name = $child->getFilename();
                $childAbsolute = $absolute.'/'.$name;

                if ($this->storage->lookupName($name) !== $name || ! $this->storage->served($childAbsolute)) {
                    continue;
                }

                if (count($entries) >= self::ARCHIVE_LIMIT) {
                    throw new InvalidItem('The folder holds more than '.number_format(self::ARCHIVE_LIMIT).' files and folders, too many for one download.');
                }

                $childRelative = $this->join($relative, $name);

                if (is_dir($childAbsolute)) {
                    $entries[] = ['absolute' => null, 'name' => $childRelative.'/'];
                    $stack[] = [$childAbsolute, $childRelative];
                } else {
                    $entries[] = ['absolute' => $childAbsolute, 'name' => $childRelative];
                    $bytes += (int) filesize($childAbsolute);
                }
            }
        }

        $this->guard(fn () => $this->storage->ensureFreeSpace($bytes, true));
        $archive = $this->guard(fn (): string => $this->storage->temporaryArchive());

        try {
            $this->writeArchive($archive, $entries);
        } catch (Throwable $exception) {
            @unlink($archive);

            throw $exception instanceof InvalidItem ? $exception : new InvalidItem('The archive could not be created.', 0, $exception);
        }

        return $archive;
    }

    /**
     * @param  list<array{absolute: ?string, name: string}>  $entries
     */
    private function writeArchive(string $archive, array $entries): void
    {
        if ($entries === []) {
            // libzip removes an archive without entries; this is an empty zip.
            if (@file_put_contents($archive, "PK\x05\x06".str_repeat("\0", 18)) !== 22) {
                throw new InvalidItem('The archive could not be created.');
            }

            return;
        }

        $zip = new ZipArchive;

        if ($zip->open($archive, ZipArchive::OVERWRITE) !== true) {
            throw new InvalidItem('The archive could not be created.');
        }

        foreach ($entries as $entry) {
            $added = $entry['absolute'] === null
                ? $zip->addEmptyDir($entry['name'])
                : $zip->addFile($entry['absolute'], $entry['name']) && $zip->setCompressionName($entry['name'], ZipArchive::CM_STORE);

            if (! $added) {
                $zip->close();

                throw new InvalidItem('The archive could not be created.');
            }
        }

        if (! $zip->close()) {
            throw new InvalidItem('The archive could not be created.');
        }
    }

    /**
     * Moves a finished chunked upload into the folder, after the same checks
     * as checkUpload(), and pushes the change.
     */
    public function placeUpload(User $user, string $folder, string $name, string $upload, bool $replace): FileEntry
    {
        $target = $this->uploadTarget($user, $folder, $name, $replace);

        $this->critical(function () use ($upload, $target, $replace): void {
            $this->assertUnlocked($target['dav'], false);

            if ($replace) {
                $this->guard(fn () => $this->storage->adopt($upload, $target['absolute']));
            } elseif (! $this->guard(fn (): bool => $this->storage->moveToFreeName($upload, $target['absolute']))) {
                throw new AlreadyExists(true);
            }
        });
        app(PushChanges::class)->fileChanged($target['dav'], false);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    /**
     * @return array{absolute: string, relative: string, dav: string, folder: string}
     */
    private function uploadTarget(User $user, string $folder, string $name, bool $replace): array
    {
        $parent = $this->existing($user, $folder);

        if (! is_dir($parent['absolute'])) {
            throw new NotFound;
        }

        $target = $this->target($user, $parent, $this->name($name));

        if (is_link($target['absolute']) || is_dir($target['absolute']) || (! $replace && $this->storage->taken($target['absolute']))) {
            throw new AlreadyExists(true);
        }

        $this->assertUnlocked($target['dav'], false);

        return [...$target, 'folder' => $parent['relative']];
    }

    /**
     * The file's content as a stream; the caller closes it.
     *
     * @return resource
     */
    public function read(User $user, string $path)
    {
        $target = $this->existing($user, $path);

        if (! is_file($target['absolute'])) {
            throw new NotFound;
        }

        $stream = @fopen($target['absolute'], 'rb');

        if ($stream === false) {
            throw new NotFound;
        }

        return $stream;
    }

    public function entryAt(User $user, string $path): FileEntry
    {
        $target = $this->existing($user, $path);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    /**
     * Renames a file or folder inside its folder. Returns the new entry.
     */
    public function rename(User $user, string $path, string $name): FileEntry
    {
        $source = $this->existingChild($user, $path);
        $name = $this->name($name);
        $parent = $this->parentOf($user, $source);
        $target = $this->target($user, $parent, $name);

        if ($target['absolute'] === $source['absolute']) {
            return $this->entry($user, $source['absolute'], $source['relative']);
        }

        return $this->relocate($user, $source, $target);
    }

    /**
     * Moves a file or folder into another folder of the home, keeping its name.
     */
    public function move(User $user, string $path, string $folder): FileEntry
    {
        $source = $this->existingChild($user, $path);
        $parent = $this->existing($user, $folder);

        if (! is_dir($parent['absolute'])) {
            throw new NotFound;
        }

        if (is_dir($source['absolute']) && str_starts_with($parent['absolute'].'/', $source['absolute'].'/')) {
            throw new InvalidItem('A folder cannot be moved into itself.');
        }

        $target = $this->target($user, $parent, basename($source['absolute']));

        if ($target['absolute'] === $source['absolute']) {
            return $this->entry($user, $source['absolute'], $source['relative']);
        }

        return $this->relocate($user, $source, $target);
    }

    /**
     * Copies a file or folder into another folder of the home, keeping its
     * name. A lock on the source does not block a copy (RFC 4918); a lock on
     * the destination, or a depth-infinity lock on a parent, does. The name
     * is never replaced. Dead properties follow the copy, and a failure of
     * that copy removes the new bytes so the two are not split. One push is
     * sent, for the destination: the source did not change.
     *
     * A later trash path and version history (PR 86, PR 88) are keyed by the
     * same relative path. They are not stored yet; this copy does not need a
     * hook until they are.
     */
    public function copy(User $user, string $path, string $folder): FileEntry
    {
        $source = $this->existingChild($user, $path);
        $parent = $this->existing($user, $folder);

        if (! is_dir($parent['absolute'])) {
            throw new NotFound;
        }

        if (is_dir($source['absolute']) && str_starts_with($parent['absolute'].'/', $source['absolute'].'/')) {
            throw new InvalidItem('A folder cannot be copied into itself.');
        }

        $target = $this->target($user, $parent, basename($source['absolute']));

        if ($target['absolute'] === $source['absolute'] || $this->storage->taken($target['absolute'])) {
            throw new AlreadyExists(true);
        }

        $this->assertUnlocked($target['dav'], false);
        $incoming = $this->storage->measure($source['absolute'])['bytes'];
        $this->guard(fn () => app(FileQuota::class)->ensureRoom($user, $incoming));
        // A failure while copying removes what this call created (a partial
        // folder). It does not remove a name that was already taken.
        $this->copyEntry($source['absolute'], $target['absolute'], $target['dav']);

        try {
            $depth = is_dir($source['absolute']) ? Server::DEPTH_INFINITY : 0;
            $this->properties()->copy($source['dav'], $target['dav'], $depth);
        } catch (Throwable $exception) {
            $this->removeCopy($target['absolute']);

            throw $exception;
        }

        app(PushChanges::class)->fileChanged($target['dav'], false);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    public function delete(User $user, string $path): void
    {
        $source = $this->existingChild($user, $path);

        $this->assertUnlocked($source['dav'], true);
        $this->critical(function () use ($source): void {
            $this->assertUnlocked($source['dav'], true);

            try {
                $this->trash()->discard($source['absolute']);
            } catch (\RuntimeException) {
                throw new InvalidItem('The file or folder could not be deleted.');
            }
        });

        app(PushChanges::class)->fileChanged($source['dav'], true);
        $this->properties()->delete($source['dav']);
    }

    /**
     * The user's trash (PR 86), newest first.
     *
     * @return list<TrashedItem>
     */
    public function trashed(User $user): array
    {
        $this->existing($user, '');

        return $this->trash()->list((string) $user->username);
    }

    /**
     * What the user's trash holds.
     *
     * @return array{bytes: int, files: int, items: int}
     */
    public function trashSize(User $user): array
    {
        return $this->trash()->size((string) $user->username);
    }

    /**
     * Puts a trashed file or folder back at the path it had, under its own
     * name or $name. A folder that is gone is made again. A taken name is
     * AlreadyExists, so the caller asks for another. The dead properties come
     * back; a lock does not. One push, for the restored path.
     */
    public function restore(User $user, string $id, ?string $name = null): FileEntry
    {
        $this->existing($user, '');
        $username = (string) $user->username;
        $item = $this->trash()->item($username, $id) ?? throw new NotFound;
        $name = $this->name($name === null || trim($name) === '' ? $item->name() : $name);
        $folder = $item->parent() === '' ? '' : $this->uploadFolder($user, '', $item->parent());
        $target = $this->target($user, $this->existing($user, $folder), $name);

        if ($this->storage->taken($target['absolute'])) {
            throw new AlreadyExists(true);
        }

        $this->assertUnlocked($target['dav'], false);
        $properties = $this->trash()->propertiesOf($username, $id);

        $this->critical(function () use ($username, $id, $target): void {
            $this->assertUnlocked($target['dav'], false);

            try {
                $restored = $this->trash()->restore($username, $id, $target['absolute']);
            } catch (\RuntimeException) {
                throw new InvalidItem('The file or folder could not be restored.');
            } catch (DavException $exception) {
                throw new InvalidItem($exception->getMessage(), 0, $exception);
            }

            if (! $restored) {
                throw new AlreadyExists(true);
            }
        });

        $this->properties()->import($target['dav'], $properties);
        app(PushChanges::class)->fileChanged($target['dav'], false);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    /**
     * Deletes one trash entry for good.
     */
    public function deleteTrashed(User $user, string $id): void
    {
        $this->existing($user, '');

        if ($this->trash()->item((string) $user->username, $id) === null) {
            throw new NotFound;
        }

        $this->guard(fn () => $this->trash()->forget((string) $user->username, $id));
    }

    /**
     * @param  array{absolute: string, relative: string, dav: string}  $source
     * @param  array{absolute: string, relative: string, dav: string}  $target
     */
    private function relocate(User $user, array $source, array $target): FileEntry
    {
        if ($this->storage->taken($target['absolute'])) {
            throw new AlreadyExists(true);
        }

        $this->assertUnlocked($source['dav'], true);
        $this->assertUnlocked($target['dav'], false);

        $this->critical(function () use ($source, $target): void {
            $this->assertUnlocked($source['dav'], true);
            $this->assertUnlocked($target['dav'], false);

            try {
                $moved = $this->storage->moveToFreeName($source['absolute'], $target['absolute']);
            } catch (\RuntimeException) {
                throw new InvalidItem('The file or folder could not be moved.');
            }

            if (! $moved) {
                throw new AlreadyExists(true);
            }
        });

        // As a WebDAV MOVE: the old path is removed, the new one changed, and
        // the dead properties go with the entry. A later trash path and
        // version history (PR 86, PR 88) follow this same path pair.
        app(PushChanges::class)->fileChanged($source['dav'], true);
        app(PushChanges::class)->fileChanged($target['dav'], false);
        $this->properties()->move($source['dav'], $target['dav']);

        return $this->entry($user, $target['absolute'], $target['relative']);
    }

    /**
     * Copies one file or folder. A directory is created exclusively, then its
     * children; a symbolic link is skipped and never followed. Anything this
     * call created is removed again when a child fails.
     */
    private function copyEntry(string $from, string $to, string $dav): void
    {
        if (is_link($from) || ! $this->storage->served($from)) {
            throw new InvalidItem('The file or folder could not be copied.');
        }

        if (is_file($from)) {
            $copied = $this->guard(fn (): bool => $this->storage->copyFile($from, $to, function (\Closure $rename) use ($dav): bool {
                return $this->critical(function () use ($rename, $dav): bool {
                    $this->assertUnlocked($dav, false);

                    return $rename();
                });
            }));

            if (! $copied) {
                throw new AlreadyExists(true);
            }

            return;
        }

        $created = $this->critical(function () use ($to, $dav): bool {
            $this->assertUnlocked($dav, false);

            return $this->storage->makeNewDirectory($to);
        });

        if (! $created) {
            throw $this->storage->taken($to)
                ? new AlreadyExists(true)
                : new InvalidItem('The file or folder could not be copied.');
        }

        try {
            foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var \SplFileInfo $entry */
                $name = $entry->getFilename();
                $child = $from.'/'.$name;

                if ($this->storage->lookupName($name) !== $name || ! $this->storage->served($child)) {
                    continue;
                }

                $this->copyEntry($child, $to.'/'.$name, $dav.'/'.$name);
            }
        } catch (Throwable $exception) {
            $this->removeCopy($to);

            throw $exception;
        }
    }

    /**
     * Drops a copy this call created: a partial folder, or a finished copy
     * whose properties could not be stored.
     */
    private function removeCopy(string $absolute): void
    {
        if (! $this->storage->taken($absolute)) {
            return;
        }

        try {
            $this->storage->deleteTree($absolute);
        } catch (Throwable) {
            // The copy's failure is the one to report.
        }
    }

    /**
     * @return array{absolute: string, relative: string, dav: string}
     */
    private function newEntry(User $user, string $parent, string $name): array
    {
        $folder = $this->existing($user, $parent);

        if (! is_dir($folder['absolute'])) {
            throw new NotFound;
        }

        $target = $this->target($user, $folder, $this->name($name));

        if ($this->storage->taken($target['absolute'])) {
            throw new AlreadyExists(true);
        }

        $this->assertUnlocked($target['dav'], false);

        return $target;
    }

    /**
     * An existing entry other than the home itself.
     *
     * @return array{absolute: string, relative: string, dav: string}
     */
    private function existingChild(User $user, string $path): array
    {
        $target = $this->existing($user, $path);

        if ($target['relative'] === '') {
            throw new InvalidItem('The file home cannot be changed this way.');
        }

        return $target;
    }

    /**
     * @return array{absolute: string, relative: string, dav: string}
     */
    private function existing(User $user, string $path): array
    {
        if (! filter_var(config('nexusdav.features.files', false), FILTER_VALIDATE_BOOLEAN)) {
            throw new NotFound;
        }

        if (! app(FilesVolume::class)->available()) {
            throw new InvalidItem(self::UNAVAILABLE);
        }

        $home = $this->guard(fn (): string => $this->storage->ensureHome((string) $user->username));
        $segments = $this->segments($path);
        $absolute = $home;

        foreach ($segments as $index => $segment) {
            $absolute .= '/'.$segment;
            $last = $index === array_key_last($segments);

            if (! $this->storage->served($absolute) || (! $last && ! is_dir($absolute))) {
                throw new NotFound;
            }
        }

        $relative = implode('/', $segments);

        return ['absolute' => $absolute, 'relative' => $relative, 'dav' => $this->davPath($user, $relative)];
    }

    /**
     * @param  array{absolute: string, relative: string, dav: string}  $parent
     * @return array{absolute: string, relative: string, dav: string}
     */
    private function target(User $user, array $parent, string $name): array
    {
        $relative = $this->join($parent['relative'], $name);

        return ['absolute' => $parent['absolute'].'/'.$name, 'relative' => $relative, 'dav' => $this->davPath($user, $relative)];
    }

    /**
     * @param  array{absolute: string, relative: string, dav: string}  $entry
     * @return array{absolute: string, relative: string, dav: string}
     */
    private function parentOf(User $user, array $entry): array
    {
        $position = strrpos($entry['relative'], '/');

        return $this->existing($user, $position === false ? '' : substr($entry['relative'], 0, $position));
    }

    /**
     * The path's names in NFC, or NotFound for a path that tries to leave the
     * home or names nothing a client could have created.
     *
     * @return list<string>
     */
    private function segments(string $path): array
    {
        if ($path === '') {
            return [];
        }

        // The path is never URL-decoded here, so "%2e" is three plain
        // characters, which a file name may hold.
        if (str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new NotFound;
        }

        $segments = [];

        foreach (explode('/', rtrim($path, '/')) as $segment) {
            try {
                $normal = $this->storage->lookupName($segment);
            } catch (DavException) {
                $normal = null; // "." and ".." are refused outright.
            }

            if ($normal === null) {
                throw new NotFound;
            }

            $segments[] = $normal;
        }

        return $segments;
    }

    /**
     * A name for a new entry, by FileStorage's rules.
     */
    private function name(string $name): string
    {
        return $this->guard(fn (): string => $this->storage->newName($name));
    }

    private function assertUnlocked(string $davPath, bool $withChildren): void
    {
        $locks = new LockBackend(DB::connection()->getPdo());

        if ($locks->getLocks($davPath, $withChildren) !== []) {
            throw new LockedItem;
        }
    }

    private function entry(User $user, string $absolute, string $relative): FileEntry
    {
        clearstatcache(true, $absolute);
        $folder = is_dir($absolute);
        $name = $relative === '' ? (string) $user->username : basename($relative);

        return new FileEntry(
            name: $name,
            path: $relative,
            folder: $folder,
            size: $folder ? null : (int) filesize($absolute),
            modified: (int) filemtime($absolute),
            etag: $folder ? null : (new FileResource($absolute, $user->principal_uri, $this->storage))->getETag(),
        );
    }

    private function davPath(User $user, string $relative): string
    {
        return rtrim('files/'.$user->username.'/'.$relative, '/');
    }

    private function join(string $folder, string $name): string
    {
        return $folder === '' ? $name : $folder.'/'.$name;
    }

    private function properties(): PropertyStorageBackend
    {
        return new PropertyStorageBackend(DB::connection()->getPdo());
    }

    private function trash(): FileTrash
    {
        return new FileTrash($this->storage);
    }

    /**
     * FileStorage speaks sabre's exceptions (a refused name, the upload
     * limit, a full disk); the portal shows their message.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    /**
     * The DAV lock check and the change it allows, as one step (review,
     * issue 3): a database transaction, which on SQLite holds the write lock
     * a client's LOCK also needs, so no lock can be taken in between. On
     * PostgreSQL it narrows the gap to the rename itself. Only the rename or
     * the move into the trash runs inside, never a long write.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function critical(callable $operation): mixed
    {
        return DB::transaction($operation);
    }

    private function guard(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DavException $exception) {
            throw new InvalidItem($exception->getMessage(), 0, $exception);
        }
    }
}
