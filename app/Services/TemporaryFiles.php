<?php

namespace App\Services;

use App\Services\Backup\BackupRestorer;
use App\Services\Dav\FileStorage;
use App\Services\Portal\Import\ImportJobs;
use FilesystemIterator;
use SplFileInfo;
use Throwable;

/**
 * What interrupted work leaves behind (PR 73): `nexusdav-import-*` folders
 * in the system temporary directory (an import that stopped half way), and
 * in the file storage's uploads folder the `upload-*` files (uploads and
 * chunked uploads with their `.json`) and `deleted-*` files and folders (a
 * deleted entry or a user's home whose removal stopped), in the file
 * storage root the `.reset-*` and `.restore-*` entries of a factory reset
 * or a restore that was killed, and an import file left under `.meta` a
 * day after its import closed. Only entries with these prefixes, at least a
 * day old, are removed. A link is removed as a link, never followed.
 */
class TemporaryFiles
{
    public const MAX_AGE_SECONDS = 86400;

    public function __construct(private FileStorage $storage) {}

    /**
     * @param  int|null  $now  the current Unix time; tests move it forward
     * @return array{files: int, folders: int, failed: int}
     */
    public function clean(?int $now = null): array
    {
        $cutoff = ($now ?? time()) - self::MAX_AGE_SECONDS;
        $counts = ['files' => 0, 'folders' => 0, 'failed' => 0];

        $this->sweep(sys_get_temp_dir(), ['nexusdav-import-' => 'dir'], $cutoff, $counts);

        $uploads = $this->uploadsDirectory();

        if ($uploads !== null) {
            $this->sweep($uploads, ['upload-' => 'file', 'deleted-' => 'any'], $cutoff, $counts);
        }

        $root = $this->root();

        if ($root !== null) {
            $this->sweep($root, [FactoryReset::QUARANTINE => 'any', BackupRestorer::STAGING => 'any'], $cutoff, $counts);
        }

        $imports = app(ImportJobs::class)->cleanLeftovers($now);
        $counts['files'] += $imports['files'];
        $counts['folders'] += $imports['folders'];
        $counts['failed'] += $imports['failed'];

        return $counts;
    }

    /**
     * @param  array<string, string>  $prefixes  prefix => "file", "dir" or "any"
     * @param  array{files: int, folders: int, failed: int}  $counts
     */
    private function sweep(string $directory, array $prefixes, int $cutoff, array &$counts): void
    {
        if ($directory === '' || is_link($directory) || ! is_dir($directory)) {
            return;
        }

        try {
            $entries = iterator_to_array(new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS), false);
        } catch (Throwable) {
            $counts['failed']++;

            return;
        }

        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            $kind = $this->kind($entry, $prefixes);

            if ($kind === null || $this->age($entry) > $cutoff) {
                continue;
            }

            try {
                $this->storage->deleteTree($entry->getPathname());
                $counts[$kind === 'dir' ? 'folders' : 'files']++;
            } catch (Throwable) {
                $counts['failed']++;
            }
        }
    }

    /**
     * @param  array<string, string>  $prefixes
     */
    private function kind(SplFileInfo $entry, array $prefixes): ?string
    {
        foreach ($prefixes as $prefix => $kind) {
            if (! str_starts_with($entry->getFilename(), $prefix)) {
                continue;
            }

            if ($entry->isLink()) {
                return 'file';
            }

            if ($kind === 'any') {
                return $entry->isDir() ? 'dir' : 'file';
            }

            if ($kind === 'dir' ? $entry->isDir() : $entry->isFile()) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * The last change, or the move into place: a renamed folder keeps its
     * old modification time but gets a new change time.
     */
    private function age(SplFileInfo $entry): int
    {
        $stat = @lstat($entry->getPathname());

        return $stat === false ? PHP_INT_MAX : max((int) $stat['mtime'], (int) $stat['ctime']);
    }

    private function uploadsDirectory(): ?string
    {
        $root = $this->root();

        if ($root === null) {
            return null;
        }

        $path = $root.'/'.FileStorage::UPLOADS;

        return is_dir($path) && ! is_link($path) ? $path : null;
    }

    /**
     * Null while the files volume is not this server's (FilesVolume).
     */
    private function root(): ?string
    {
        try {
            return app(FilesVolume::class)->available() ? $this->storage->root() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
