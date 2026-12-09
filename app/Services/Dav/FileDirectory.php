<?php

namespace App\Services\Dav;

use App\Services\FileQuota;
use App\Support\Principals;
use FilesystemIterator;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\MethodNotAllowed;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\FSExt\Directory;
use Sabre\DAV\INode;
use Sabre\DAVACL\IACL;

/**
 * A folder in a file home, on sabre's FSExt\Directory with these changes:
 * names follow FileStorage's rules and are stored in Unicode NFC; symbolic
 * links, devices, sockets and pipes are neither listed nor opened, so a link
 * planted on disk never leads out of the home; uploads land whole or not at
 * all; deletes remove links without following them; and a create, move or
 * rename takes its name in one step, so it never replaces an entry another
 * request made in the meantime (PR 123).
 */
class FileDirectory extends Directory implements IACL
{
    use FileAcl;

    /**
     * @param  (\Closure(): bool)|null  $createOnly  true when the request must not replace a name (If-None-Match: *, or a COPY with Overwrite: F)
     */
    public function __construct(string $path, string $owner, protected FileStorage $storage, protected ?\Closure $createOnly = null)
    {
        parent::__construct($path);
        $this->owner = $owner;
    }

    /**
     * A name taken between sabre's check and the write is a 412 when the
     * request must not replace it; otherwise the write replaces it, as the
     * PUT or COPY asked, and the file that was there goes to the Trash.
     */
    public function createFile($name, $data = null)
    {
        $path = $this->path.'/'.$this->storage->newName((string) $name);

        if ($this->storage->taken($path)) {
            throw new Forbidden('This name cannot be used.');
        }

        $placed = $this->storage->write($path, $data, null, function () use ($path): bool {
            if ($this->createOnly !== null && ($this->createOnly)()) {
                throw new PreconditionFailed('Another request created this name first.');
            }

            clearstatcache(true, $path);

            if (is_link($path) || ! is_file($path)) {
                return false;
            }

            (new FileTrash($this->storage))->discard($path);

            return true;
        });

        if (! $placed) {
            throw new Forbidden('This name cannot be used.');
        }

        return $this->file($path)->getETag();
    }

    public function createDirectory($name)
    {
        $path = $this->path.'/'.$this->storage->newName((string) $name);

        if ($this->storage->taken($path)) {
            throw new Forbidden('This name cannot be used.');
        }

        if (! $this->storage->makeNewDirectory($path)) {
            clearstatcache(true, $path);

            if ($this->storage->taken($path)) {
                throw new MethodNotAllowed('The resource you tried to create already exists');
            }

            // Not taken: makeDirectory() reports why the folder could not be made.
            $this->storage->makeDirectory($path);
        }
    }

    public function getChild($name)
    {
        $normal = $this->storage->lookupName((string) $name);
        $path = $this->path.'/'.$normal;

        if ($normal === null || ! $this->storage->served($path)) {
            throw new NotFound('File could not be located');
        }

        return is_dir($path) ? $this->directory($path) : $this->file($path);
    }

    public function childExists($name)
    {
        $normal = $this->storage->lookupName((string) $name);

        return $normal !== null && $this->storage->served($this->path.'/'.$normal);
    }

    /**
     * Only names a client could have created are listed: a name that is not
     * NFC, or breaks the name rules, could not be opened by its listed name.
     *
     * @return list<INode>
     */
    public function getChildren()
    {
        $nodes = [];

        foreach (new FilesystemIterator($this->path, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            $name = $entry->getFilename();
            $path = $this->path.'/'.$name;

            if ($this->storage->lookupName($name) !== $name || ! $this->storage->served($path)) {
                continue;
            }

            $nodes[] = is_dir($path) ? $this->directory($path) : $this->file($path);
        }

        return $nodes;
    }

    public function delete()
    {
        // The home itself is not a trash entry; a user's home is deleted with the user.
        if ($this->path === $this->storage->homePath(Principals::username($this->owner) ?? '')) {
            $this->storage->deleteTree($this->path);

            return;
        }

        (new FileTrash($this->storage))->discard($this->path);
    }

    /**
     * Deletes the folder outright, not to the Trash, when this request made
     * it: a folder COPY that failed part way. True when it was deleted.
     */
    public function deleteIfMade(): bool
    {
        if (! $this->storage->made($this->path)) {
            return false;
        }

        $this->storage->deleteTree($this->path);

        return true;
    }

    /**
     * The owner's quota and use when a quota is set; otherwise the volume,
     * as sabre reports it.
     *
     * @return array{0: int, 1: int}
     */
    public function getQuotaInfo()
    {
        try {
            $free = app(DiskSpace::class)->free($this->storage->root());
        } catch (\RuntimeException) {
            $free = null;
        }

        $info = app(FileQuota::class)->davInfo(Principals::username($this->owner) ?? '', $free);

        return $info ?? parent::getQuotaInfo();
    }

    public function setName($name)
    {
        $this->path = self::rename($this->storage, $this->path, $name);
    }

    public function moveInto($targetName, $sourcePath, INode $sourceNode)
    {
        if (! $sourceNode instanceof self && ! $sourceNode instanceof FileResource) {
            return false;
        }

        $target = $this->path.'/'.$this->storage->newName((string) $targetName);

        if ($sourceNode instanceof self && str_starts_with($target.'/', $sourceNode->path.'/')) {
            throw new Forbidden('A folder cannot be moved into itself.');
        }

        if ($this->storage->taken($target)) {
            throw new Forbidden('This name cannot be used.');
        }

        // sabre removed an overwritten destination already; a name that is
        // taken now was created by another request in the meantime.
        if (! $this->storage->moveToFreeName($sourceNode->path, $target)) {
            throw new PreconditionFailed('Another request created this name first.', 'Overwrite');
        }

        return true;
    }

    /**
     * Renames an entry inside its folder and returns the new path.
     */
    public static function rename(FileStorage $storage, string $path, mixed $name): string
    {
        [, $base] = \Sabre\Uri\split((string) $name);
        $target = dirname($path).'/'.$storage->newName((string) $base);

        if ($target === $path) {
            return $path;
        }

        if ($storage->taken($target)) {
            throw new Forbidden('This name cannot be used.');
        }

        if (! $storage->moveToFreeName($path, $target)) {
            throw new PreconditionFailed('Another request created this name first.', 'Overwrite');
        }

        return $target;
    }

    private function directory(string $path): self
    {
        return new self($path, $this->owner, $this->storage, $this->createOnly);
    }

    private function file(string $path): FileResource
    {
        return new FileResource($path, $this->owner, $this->storage);
    }
}
