<?php

namespace App\Services\Dav;

use App\Models\User;
use App\Services\FileQuota;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * The trash of a file home (PR 86). A deleted file or folder is renamed, in
 * one step, to /<root>/.meta/<username>/trash/<id>/data, with a manifest
 * (its path, kind, time and size) and the DAV dead properties it had beside
 * it. .meta is a sibling of the homes, outside every WebDAV home, so it is
 * never listed and never counted as the user's files; what it holds is in
 * the quota (PR 122), and the oldest entries are deleted when a write needs
 * the room (FileQuota). A restore moves the data back to a free name and is
 * checked against the quota; a lock is not kept.
 *
 * The home on disk stays the source of truth: there is no file table.
 */
final class FileTrash
{
    private const MANIFEST = 'manifest.json';

    private const PROPERTIES = 'properties.json';

    private const DATA = 'data';

    public function __construct(private FileStorage $storage) {}

    /**
     * Moves a file or folder of a home into its owner's trash and returns
     * the trash id. The caller holds whatever locks apply.
     */
    public function discard(string $absolute): string
    {
        $prefix = $this->storage->root().'/';

        if (! str_starts_with($absolute, $prefix)) {
            throw new RuntimeException('Not a path in a file home.');
        }

        [$username, $path] = explode('/', substr($absolute, strlen($prefix)), 2) + [1 => ''];
        $folder = $this->folder($username);

        if ($path === '') {
            throw new RuntimeException('The file home itself is not moved to the trash.');
        }

        $measured = $this->storage->measure($absolute);
        clearstatcache(true, $absolute);
        $directory = ! is_link($absolute) && is_dir($absolute);
        $properties = $this->properties()->export('files/'.$username.'/'.$path);
        $id = bin2hex(random_bytes(8));
        $target = $folder.'/'.$id;
        $this->storage->makeDirectory($target, true);

        if (! @rename($absolute, $target.'/'.self::DATA)) {
            @rmdir($target);

            throw new RuntimeException('Could not delete a file or folder.');
        }

        clearstatcache();

        try {
            $this->write($target.'/'.self::PROPERTIES, $properties);
            $this->write($target.'/'.self::MANIFEST, [
                'path' => $path,
                'folder' => $directory,
                'deleted_at' => time(),
                'bytes' => $measured['bytes'],
                'files' => $measured['files'],
            ]);
        } catch (Throwable $exception) {
            // No manifest, no trash entry: put the data back where it was.
            if (@rename($target.'/'.self::DATA, $absolute)) {
                $this->storage->deleteTree($target);
            }

            throw $exception;
        }

        app(FileQuota::class)->record($username, -$measured['bytes'], -$measured['files'], $measured['bytes'], $measured['files']);

        return $id;
    }

    /**
     * The user's trash, newest first.
     *
     * @return list<TrashedItem>
     */
    public function list(string $username): array
    {
        $folder = $this->folder($username);
        $items = [];

        foreach ($this->ids($folder) as $id) {
            $item = $this->read($folder.'/'.$id, $id);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        usort($items, static fn (TrashedItem $a, TrashedItem $b): int => [$b->deletedAt, $a->id] <=> [$a->deletedAt, $b->id]);

        return $items;
    }

    public function item(string $username, string $id): ?TrashedItem
    {
        return self::validId($id) ? $this->read($this->folder($username).'/'.$id, $id) : null;
    }

    /**
     * What the trash holds, for the Storage card.
     *
     * @return array{bytes: int, files: int, items: int}
     */
    public function size(string $username): array
    {
        $total = ['bytes' => 0, 'files' => 0, 'items' => 0];

        foreach ($this->list($username) as $item) {
            $total['bytes'] += $item->bytes;
            $total['files'] += $item->files;
            $total['items']++;
        }

        return $total;
    }

    /**
     * What every user's trash holds, for the admin's file count.
     *
     * @return array{bytes: int, files: int}
     */
    public function totals(): array
    {
        $total = ['bytes' => 0, 'files' => 0];

        foreach ($this->usernames() as $username) {
            $size = $this->size($username);
            $total['bytes'] += $size['bytes'];
            $total['files'] += $size['files'];
        }

        return $total;
    }

    /**
     * The dead properties the entry had, relative to its own path.
     *
     * @return list<array{path: string, name: string, valuetype: ?int, value: ?string}>
     */
    public function propertiesOf(string $username, string $id): array
    {
        if (! self::validId($id)) {
            return [];
        }

        $file = $this->folder($username).'/'.$id.'/'.self::PROPERTIES;
        $rows = is_file($file) && ! is_link($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * Moves the data to a path in the home that must be free. False when the
     * name is taken. The entry is gone from the trash once it has moved.
     */
    public function restore(string $username, string $id, string $target): bool
    {
        $directory = $this->directory($username, $id);

        if ($directory === null || ! $this->storage->taken($directory.'/'.self::DATA)) {
            throw new RuntimeException('The trash entry is gone.');
        }

        if (! $this->storage->moveToFreeName($directory.'/'.self::DATA, $target)) {
            return false;
        }

        $this->storage->deleteTree($directory);

        return true;
    }

    /**
     * Deletes one trash entry for good.
     */
    public function forget(string $username, string $id): void
    {
        $directory = $this->directory($username, $id);

        if ($directory !== null) {
            $this->delete($username, $directory, $this->read($directory, $id));
        }
    }

    /**
     * Deletes the entries deleted more than $days days ago, of every user,
     * and the half-made ones left by a crash after the same time.
     *
     * @return array{removed: int, failed: int}
     */
    public function purge(int $days): array
    {
        $cutoff = time() - max(1, $days) * 86400;
        $removed = 0;
        $failed = 0;

        foreach ($this->usernames() as $username) {
            $folder = $this->folder($username);

            foreach ($this->ids($folder) as $id) {
                $directory = $folder.'/'.$id;
                $item = $this->read($directory, $id);
                $time = $item === null ? (int) @filemtime($directory) : $item->deletedAt;

                if ($time >= $cutoff) {
                    continue;
                }

                try {
                    $this->delete($username, $directory, $item);
                    $removed++;
                } catch (Throwable) {
                    $failed++;
                }
            }
        }

        return ['removed' => $removed, 'failed' => $failed];
    }

    /**
     * The trash of one user: .meta/<username>/trash.
     */
    public function folder(string $username): string
    {
        $this->storage->homePath($username);

        return $this->storage->root().'/'.FileStorage::META.'/'.$username.'/trash';
    }

    private function directory(string $username, string $id): ?string
    {
        if (! self::validId($id)) {
            return null;
        }

        $directory = $this->folder($username).'/'.$id;

        return ! is_link($directory) && is_dir($directory) ? $directory : null;
    }

    /**
     * Deletes an entry and takes what its manifest says off the owner's
     * Trash in the quota.
     */
    private function delete(string $username, string $directory, ?TrashedItem $item): void
    {
        $this->storage->deleteTree($directory);

        if ($item !== null) {
            app(FileQuota::class)->record($username, 0, 0, -$item->bytes, -$item->files);
        }
    }

    private static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{16}$/', $id) === 1;
    }

    /**
     * @return list<string>
     */
    private function usernames(): array
    {
        $meta = $this->storage->root().'/'.FileStorage::META;
        $names = [];

        if (is_link($meta) || ! is_dir($meta)) {
            return [];
        }

        foreach (new FilesystemIterator($meta, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            if (! $entry->isLink() && $entry->isDir() && preg_match(User::USERNAME_PATTERN, $entry->getFilename()) === 1) {
                $names[] = $entry->getFilename();
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function ids(string $folder): array
    {
        if (is_link($folder) || ! is_dir($folder)) {
            return [];
        }

        $ids = [];

        try {
            foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var \SplFileInfo $entry */
                if (! $entry->isLink() && $entry->isDir() && self::validId($entry->getFilename())) {
                    $ids[] = $entry->getFilename();
                }
            }
        } catch (UnexpectedValueException) {
            return [];
        }

        return $ids;
    }

    private function read(string $directory, string $id): ?TrashedItem
    {
        $file = $directory.'/'.self::MANIFEST;

        if (is_link($directory) || is_link($file) || ! is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        if (! is_array($data) || ! is_string($data['path'] ?? null) || $data['path'] === '' || ! is_int($data['deleted_at'] ?? null)) {
            return null;
        }

        return new TrashedItem(
            id: $id,
            path: $data['path'],
            folder: (bool) ($data['folder'] ?? false),
            deletedAt: $data['deleted_at'],
            bytes: max(0, (int) ($data['bytes'] ?? 0)),
            files: max(0, (int) ($data['files'] ?? 0)),
        );
    }

    /**
     * @param  array<mixed>  $data
     */
    private function write(string $path, array $data): void
    {
        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new RuntimeException('Could not write the trash manifest.');
        }

        if (@file_put_contents($path, $json, LOCK_EX) === false) {
            throw new RuntimeException('Could not write the trash manifest.');
        }
    }

    private function properties(): PropertyStorageBackend
    {
        return new PropertyStorageBackend(DB::connection()->getPdo());
    }
}
