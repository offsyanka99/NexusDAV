<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\LockedItem;
use App\Services\Portal\Exceptions\NotFound;
use Illuminate\Support\Facades\DB;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Locks\Backend\PDO as LockBackend;

/**
 * Paths in the user's file home for FileStore and FolderArchive: the step
 * that keeps a portal request inside the home (rule 1). Paths are relative
 * to the home and use "/". A path that tries to leave the home (".." or "."
 * segments, a leading "/", encoded dots or slashes) is NotFound, like a
 * path that does not exist.
 */
final class FileHomePaths
{
    public function __construct(private FileStorage $storage) {}

    /**
     * @return array{absolute: string, relative: string, dav: string}
     */
    public function newEntry(User $user, string $parent, string $name): array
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
    public function existingChild(User $user, string $path): array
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
    public function existing(User $user, string $path): array
    {
        if (! filter_var(config('nexusdav.features.files', false), FILTER_VALIDATE_BOOLEAN)) {
            throw new NotFound;
        }

        if (! app(FilesVolume::class)->available()) {
            throw new InvalidItem(FileStore::UNAVAILABLE);
        }

        $home = InvalidItem::fromDav(fn (): string => $this->storage->ensureHome((string) $user->username));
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
    public function target(User $user, array $parent, string $name): array
    {
        $relative = $this->join($parent['relative'], $name);

        return ['absolute' => $parent['absolute'].'/'.$name, 'relative' => $relative, 'dav' => $this->davPath($user, $relative)];
    }

    /**
     * @param  array{absolute: string, relative: string, dav: string}  $entry
     * @return array{absolute: string, relative: string, dav: string}
     */
    public function parentOf(User $user, array $entry): array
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
    public function segments(string $path): array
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
    public function name(string $name): string
    {
        return InvalidItem::fromDav(fn (): string => $this->storage->newName($name));
    }

    public function assertUnlocked(string $davPath, bool $withChildren): void
    {
        $locks = new LockBackend(DB::connection()->getPdo());

        if ($locks->getLocks($davPath, $withChildren) !== []) {
            throw new LockedItem;
        }
    }

    public function davPath(User $user, string $relative): string
    {
        return rtrim('files/'.$user->username.'/'.$relative, '/');
    }

    public function join(string $folder, string $name): string
    {
        return $folder === '' ? $name : $folder.'/'.$name;
    }
}
