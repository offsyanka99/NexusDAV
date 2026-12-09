<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use FilesystemIterator;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

/**
 * A folder of the user's file home as a zip, for its download (PR 103).
 */
final class FolderArchive
{
    /**
     * Files and folders one folder download holds (PR 103).
     */
    public const ARCHIVE_LIMIT = 10000;

    public function __construct(private FileStorage $storage, private FileHomePaths $paths) {}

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
        $source = $this->paths->existing($user, $path);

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

                $childRelative = $this->paths->join($relative, $name);

                if (is_dir($childAbsolute)) {
                    $entries[] = ['absolute' => null, 'name' => $childRelative.'/'];
                    $stack[] = [$childAbsolute, $childRelative];
                } else {
                    $entries[] = ['absolute' => $childAbsolute, 'name' => $childRelative];
                    $bytes += (int) filesize($childAbsolute);
                }
            }
        }

        InvalidItem::fromDav(fn () => $this->storage->ensureFreeSpace($bytes, true));
        $archive = InvalidItem::fromDav(fn (): string => $this->storage->temporaryArchive());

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
}
