<?php

namespace App\Services;

use App\Services\Dav\FileStorage;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Tells whether the file storage root holds this server's files (M34). The
 * root holds MARKER with an id and the data folder holds the same id in
 * ID_FILE. A root without the marker while the data folder has an id is a
 * volume that is not mounted, or an empty one in its place: Files answers
 * 503 then, instead of starting again with empty homes. A marker with
 * another id belongs to another server.
 *
 * With neither file (a new server, or one from before 2.4.0), both are
 * written. With only the marker (the data folder was made again), its id
 * is taken over.
 */
final class FilesVolume
{
    public const MARKER = '.nexusdav-files';

    public const ID_FILE = 'files-volume.id';

    public const OK = 'ok';

    public const MISSING = 'missing';

    public const FOREIGN = 'foreign';

    public function __construct(private FileStorage $storage) {}

    public function available(): bool
    {
        try {
            return $this->check() === self::OK;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * What is wrong, for the admin at start; null when the volume is the
     * right one.
     */
    public function problem(): ?string
    {
        try {
            $state = $this->check();
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }

        $root = $this->storage->root();

        return match ($state) {
            self::MISSING => 'The file storage folder '.$root.' does not hold the files of this server: '.self::MARKER.' is missing. Check that the files volume is mounted there, on the host too. If you moved the files on purpose, copy '.self::MARKER.' with them; to start with this folder as it is, delete '.$this->idPath().'.',
            self::FOREIGN => 'The file storage folder '.$root.' holds the files of another NexusDAV server: its '.self::MARKER.' does not match '.$this->idPath().'.',
            default => null,
        };
    }

    /**
     * @return self::OK|self::MISSING|self::FOREIGN
     *
     * @throws RuntimeException when a new volume cannot be marked
     */
    private function check(): string
    {
        $root = $this->storage->root();
        $marker = $this->read($root.'/'.self::MARKER);
        $id = $this->read($this->idPath());

        if ($marker !== null && $id !== null) {
            return $this->same($id, $marker) ? self::OK : self::FOREIGN;
        }

        if ($id !== null) {
            return self::MISSING;
        }

        if ($marker === '') {
            return self::FOREIGN;
        }

        if ($marker === null) {
            $this->storage->makeDirectory($root, true);
            $this->create($root.'/'.self::MARKER, bin2hex(random_bytes(16)));
            // Another process may have marked it first.
            $marker = $this->read($root.'/'.self::MARKER) ?? throw new RuntimeException('Could not mark the file storage folder.');
        } else {
            Log::warning('The file storage was taken over: the data folder had no record of it');
        }

        $this->create($this->idPath(), $marker);
        $id = $this->read($this->idPath()) ?? throw new RuntimeException('Could not write '.$this->idPath().'.');

        return $this->same($id, $marker) ? self::OK : self::FOREIGN;
    }

    private function same(string $id, string $marker): bool
    {
        return $id !== '' && hash_equals($id, $marker);
    }

    private function idPath(): string
    {
        return $this->storage->dataPath().'/'.self::ID_FILE;
    }

    /**
     * The id in the file; null when there is no such file, and '' for
     * anything that is not an id.
     */
    private function read(string $path): ?string
    {
        clearstatcache(true, $path);

        if (! is_link($path) && ! file_exists($path)) {
            return null;
        }

        $value = is_link($path) ? false : @file_get_contents($path, length: 64);
        $value = $value === false ? '' : trim($value);

        return preg_match('/^[0-9a-f]{32}$/', $value) === 1 ? $value : '';
    }

    /**
     * Writes the file unless it exists.
     */
    private function create(string $path, string $id): void
    {
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        $handle = @fopen($path, 'x');

        if ($handle === false) {
            return;
        }

        try {
            fwrite($handle, $id."\n");
        } finally {
            fclose($handle);
        }

        @chmod($path, 0600);
    }
}
