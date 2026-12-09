<?php

namespace App\Services\Backup;

use App\Services\Dav\BinaryValue;
use App\Services\Dav\FileStorage;
use App\Services\FilesVolume;
use FilesystemIterator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Writes a backup archive: a .tar.gz with manifest.json, one
 * database/<table>.jsonl per table in Backups::TABLES (one JSON array of
 * column values per row) and, when asked, the file storage under files/
 * without the uploads in progress. The format is the same on SQLite and
 * PostgreSQL and needs no database tools.
 *
 * The rows are read in one read-only transaction, so they agree with each
 * other: on PostgreSQL a REPEATABLE READ snapshot, on SQLite (WAL) a read
 * transaction. Neither blocks DAV writes. Files are copied afterwards, as
 * they are at that moment.
 *
 * The archive is written as <name>.part and renamed when complete, readable
 * by the app user only. It holds encrypted values (the WebDAV-Push keys,
 * calendar link tokens, the SMTP password) but not APP_KEY, which reads
 * them; the manifest has only a fingerprint of it.
 */
final class BackupWriter
{
    public const FORMAT = 'nexusdav-backup';

    public const VERSION = 1;

    private const CHUNK_ROWS = 500;

    private const SPACE_CHECK_BYTES = 67108864;

    private const MIN_FREE_MB = 256;

    public function __construct(private Backups $backups, private FileStorage $storage) {}

    /**
     * @return array{name: string, bytes: int, rows: int, files: int, skipped: int}
     *
     * @throws BackupFailed when the volume has too little free space, or the
     *                      files are asked for and their volume is not available
     */
    public function create(bool $withFiles): array
    {
        // A backup without the files would push older ones with them out of Backups to keep.
        if ($withFiles && ! app(FilesVolume::class)->available()) {
            throw new BackupFailed(BackupFailed::FILES_UNAVAILABLE);
        }

        $directory = $this->backups->ensureDirectory();
        $this->checkSpace($directory);

        $name = $this->backups->newName();
        $part = $directory.'/'.$name.'.part';
        $work = $directory.'/.work-'.bin2hex(random_bytes(6));
        $writer = null;

        if (! @mkdir($work, 0700)) {
            throw new BackupFailed('Could not create a work folder for the backup.');
        }

        try {
            $tables = $this->dumpDatabase($work);
            $withFiles = $withFiles && is_dir($this->storage->root());

            $checked = 0;
            $writer = new TarWriter($part, function (int $written) use ($directory, &$checked): void {
                if ($written - $checked >= self::SPACE_CHECK_BYTES) {
                    $checked = $written;
                    $this->checkSpace($directory);
                }
            });
            @chmod($part, 0600);

            $now = time();
            $writer->addString('manifest.json', $this->manifest($tables, $withFiles), $now);
            $rows = 0;

            foreach ($tables as $table => $info) {
                $writer->addFile('database/'.$table.'.jsonl', $work.'/'.$table.'.jsonl');
                $rows += $info['rows'];
            }

            File::deleteDirectory($work);
            [$files, $skipped] = $withFiles ? $this->addFiles($writer, $directory) : [0, 0];

            $writer->close();
            $writer = null;

            if (! @rename($part, $directory.'/'.$name)) {
                throw new BackupFailed('Could not finish the backup.');
            }
        } catch (Throwable $exception) {
            $writer?->abandon();
            @unlink($part);

            throw $exception;
        } finally {
            File::deleteDirectory($work);
        }

        $bytes = (int) filesize($directory.'/'.$name);

        Log::info('Backup created', ['archive' => $name, 'bytes' => $bytes, 'rows' => $rows, 'files' => $files, 'files_skipped' => $skipped]);

        return ['name' => $name, 'bytes' => $bytes, 'rows' => $rows, 'files' => $files, 'skipped' => $skipped];
    }

    /**
     * @return array<string, array{columns: list<string>, rows: int}>
     */
    private function dumpDatabase(string $work): array
    {
        $connection = DB::connection();
        $own = $connection->transactionLevel() === 0;

        // Started on the PDO, as Laravel has no read-only transaction; only
        // reads run until it ends. Inside an open transaction (a test) its
        // view is used.
        if ($own) {
            $connection->getPdo()->exec($connection->getDriverName() === 'pgsql'
                ? 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY'
                : 'BEGIN DEFERRED');
        }

        try {
            $tables = [];

            foreach (Backups::TABLES as $table) {
                $tables[$table] = $this->dumpTable($connection, $table, $work.'/'.$table.'.jsonl');
            }

            return $tables;
        } finally {
            if ($own) {
                $connection->getPdo()->exec('ROLLBACK');
            }
        }
    }

    /**
     * @return array{columns: list<string>, rows: int}
     */
    private function dumpTable(Connection $connection, string $table, string $path): array
    {
        $columns = [];
        $binary = [];

        foreach (Schema::getColumns($table) as $column) {
            $columns[] = $column['name'];

            if (in_array(strtolower($column['type_name']), ['bytea', 'blob'], true)) {
                $binary[$column['name']] = true;
            }
        }

        $handle = fopen($path, 'xb');

        if ($handle === false) {
            throw new BackupFailed('Could not write the backup.');
        }

        $rows = 0;

        try {
            foreach ($connection->table($table)->lazyById(self::CHUNK_ROWS, 'id') as $row) {
                $values = [];

                foreach ($columns as $column) {
                    $value = $row->{$column} ?? null;

                    if (isset($binary[$column]) && $value !== null) {
                        $value = BinaryValue::toString($value);
                    } elseif (is_resource($value)) {
                        $value = (string) stream_get_contents($value);
                    }

                    $values[] = is_string($value) && ! mb_check_encoding($value, 'UTF-8') ? ['$b64' => base64_encode($value)] : $value;
                }

                $line = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)."\n";

                if (fwrite($handle, $line) !== strlen($line)) {
                    throw new BackupFailed('Could not write the backup.');
                }

                $rows++;
            }
        } finally {
            fclose($handle);
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param  array<string, array{columns: list<string>, rows: int}>  $tables
     */
    private function manifest(array $tables, bool $withFiles): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'app_version' => (string) config('nexusdav.version'),
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'driver' => DB::connection()->getDriverName(),
            'migrations' => DB::table('migrations')->orderBy('id')->pluck('migration')->all(),
            'key' => Backups::keyFingerprint(),
            'files' => $withFiles,
            'tables' => $tables,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * Every folder and regular file in the homes and the trash, except the
     * backups folder. Symbolic links are not followed and not saved; a file
     * removed during the walk is skipped.
     *
     * @return array{0: int, 1: int} files added, files skipped
     */
    private function addFiles(TarWriter $writer, string $backups): array
    {
        $root = $this->storage->root();
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                fn (SplFileInfo $file): bool => ! $file->isLink() && $file->getPathname() !== $backups && ($file->isDir() || $file->isFile())
                    && ($file->getPath() !== $root || FileStorage::isRootEntry($file->getFilename())),
            ),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        $writer->addDirectory('files', time());
        $added = 0;
        $skipped = 0;

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            $name = 'files/'.substr($file->getPathname(), strlen($root) + 1);

            if ($file->isDir()) {
                $writer->addDirectory($name, (int) $file->getMTime());
            } elseif ($writer->addFile($name, $file->getPathname())) {
                $added++;
            } else {
                $skipped++;
            }
        }

        return [$added, $skipped];
    }

    /**
     * Stops before the backup would leave less free space than Keep this
     * much free space, and never less than MIN_FREE_MB.
     */
    private function checkSpace(string $directory): void
    {
        $free = @disk_free_space($directory);
        $needed = max((int) config('nexusdav.files.min_free_mb'), self::MIN_FREE_MB) * 1048576;

        if ($free !== false && $free < $needed) {
            throw new BackupFailed(BackupFailed::NO_SPACE);
        }
    }
}
