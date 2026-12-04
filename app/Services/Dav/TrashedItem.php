<?php

namespace App\Services\Dav;

/**
 * One deleted file or folder in a user's trash (PR 86), as its manifest
 * says: the path it had in the home, when it was deleted and what it held.
 */
final readonly class TrashedItem
{
    public function __construct(
        public string $id,
        public string $path,
        public bool $folder,
        public int $deletedAt,
        public int $bytes,
        public int $files,
    ) {}

    public function name(): string
    {
        return basename($this->path);
    }

    /**
     * The folder it was in, relative to the home; empty for the home itself.
     */
    public function parent(): string
    {
        $slash = strrpos($this->path, '/');

        return $slash === false ? '' : substr($this->path, 0, $slash);
    }
}
