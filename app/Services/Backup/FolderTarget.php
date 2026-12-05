<?php

namespace App\Services\Backup;

use FilesystemIterator;

/**
 * A folder mounted into the container from the host or a NAS share. It must
 * already exist: it is never created, so a share that is not mounted fails
 * the copy instead of filling the container's own disk.
 */
final class FolderTarget implements BackupTarget
{
    public function __construct(private string $path) {}

    public function kind(): string
    {
        return 'folder';
    }

    public function put(string $local, string $name): void
    {
        $this->ensureFolder();
        $part = $this->path.'/'.$name.'.part';
        $source = @fopen($local, 'rb');
        $target = @fopen($part, 'wb');

        if ($source === false || $target === false) {
            is_resource($source) && fclose($source);
            is_resource($target) && fclose($target);
            @unlink($part);

            throw new BackupTargetFailed(BackupTargetFailed::FOLDER_MISSING);
        }

        $copied = stream_copy_to_stream($source, $target);
        $flushed = fflush($target);
        fclose($source);
        fclose($target);
        clearstatcache(true, $local);

        if ($copied !== filesize($local) || ! $flushed) {
            @unlink($part);

            throw new BackupTargetFailed(BackupTargetFailed::NO_SPACE);
        }

        @chmod($part, 0600);

        if (! @rename($part, $this->path.'/'.$name)) {
            @unlink($part);

            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }
    }

    public function names(): array
    {
        $this->ensureFolder();
        $names = [];

        foreach (new FilesystemIterator($this->path) as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && ! $file->isLink()) {
                $names[] = $file->getFilename();
            }
        }

        return $names;
    }

    public function delete(string $name): void
    {
        $path = $this->path.'/'.$name;

        if (is_file($path) && ! is_link($path) && ! @unlink($path)) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }
    }

    private function ensureFolder(): void
    {
        if (! is_dir($this->path) || is_link($this->path) || ! is_writable($this->path)) {
            throw new BackupTargetFailed(BackupTargetFailed::FOLDER_MISSING);
        }
    }
}
