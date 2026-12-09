<?php

namespace App\Services\Backup;

use App\Services\Dav\FileStorage;
use App\Services\FilesVolume;
use App\Services\Push\PushKeys;
use App\Services\ResetFlag;
use App\Services\ResetGate;
use App\Services\SettingsService;
use Closure;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JsonException;
use PDO;
use Throwable;

/**
 * Puts a backup archive (BackupWriter) back, replacing every row and, when
 * the archive has them, every file.
 *
 * Order: the archive is checked and unpacked in the file storage folder, so a
 * damaged one changes nothing. Then the server closes (ResetFlag: DAV and
 * the panel answer 503, the worker waits) and, in one transaction, the
 * tables are dropped, created again by the migrations the archive was made
 * with, filled, and brought up to this version by the remaining migrations.
 * A failure there rolls everything back. Last, the unpacked files take the
 * place of the current ones.
 *
 * Devices hold sync tokens from after the archive was made, which the
 * restored change numbers would reach again and then answer with too few
 * changes. So every calendar and address book moves its change number
 * SYNC_TOKEN_GAP past the highest one before and after the restore, and
 * refuses everything below it: each device syncs from scratch once. Their
 * ids stay above the highest ever used here, as SyncToken expects.
 *
 * Restoring from another database system is refused.
 */
final class BackupRestorer
{
    private const MAX_MANIFEST_BYTES = 4194304;

    private const COLLECTIONS = ['calendars', 'addressbooks'];

    /** Covers the changes made after the archive on a server that is gone. */
    private const SYNC_TOKEN_GAP = 100000;

    /** Left free on the volume after each entry is unpacked. */
    private const SPARE_BYTES = 67108864;

    /** The manifest does not count files, so this caps the entries. */
    private const MAX_ENTRIES = 10000000;

    /**
     * The prefix of the staging folder and of the previous files in the
     * storage root, so moving them never leaves the volume. Left behind by a
     * killed restore, they are removed by TemporaryFiles.
     */
    public const STAGING = '.restore-';

    /**
     * Lets a test report the free space of the staging folder. Null in
     * production.
     *
     * @var (Closure(string): (float|false))|null
     */
    public ?Closure $freeSpace = null;

    public function __construct(
        private FileStorage $storage,
        private ResetFlag $flag,
        private ResetGate $gate,
        private SettingsService $settings,
    ) {}

    /**
     * Reads and checks the manifest of an archive.
     *
     * @return array{app_version: string, created_at: string, driver: string, migrations: list<string>, key: string, files: bool, tables: array<string, array{columns: list<string>, rows: int}>}
     *
     * @throws BackupFailed when it is not an archive this server can restore
     */
    public function inspect(string $path): array
    {
        $reader = $this->open($path);

        try {
            return $this->manifest($reader);
        } finally {
            $reader->close();
        }
    }

    /**
     * @param  array{key: string}  $manifest
     */
    public function keyMatches(array $manifest): bool
    {
        return hash_equals(Backups::keyFingerprint(), $manifest['key']);
    }

    /**
     * two_factor_cleared: the users whose two-factor sign-in was turned off
     * because the backup was made under another APP_KEY.
     *
     * @return array{rows: int, files: bool, two_factor_cleared: list<string>}
     */
    public function restore(string $path): array
    {
        if (! app(FilesVolume::class)->available()) {
            throw new BackupFailed(BackupFailed::FILES_UNAVAILABLE);
        }

        $root = $this->storage->root();

        try {
            $this->storage->makeDirectory($root, true);
        } catch (Throwable) {
            throw new BackupFailed('Could not create a folder for the restore.');
        }

        $staging = $root.'/'.self::STAGING.bin2hex(random_bytes(6));

        if (! @mkdir($staging, 0700)) {
            throw new BackupFailed('Could not create a folder for the restore.');
        }

        try {
            $manifest = $this->unpack($path, $staging);

            if ($manifest['files'] && is_link($root)) {
                throw new BackupFailed('The file storage folder is a symbolic link, so the files of the backup are not put in its place.');
            }

            $this->flag->set();

            try {
                $this->gate->drain();
                [$rows, $cleared] = $this->restoreDatabase($manifest, $staging.'/database');
                $this->flag->refresh();
                $this->settings->forget();
                $this->settings->apply();
                Cache::flush();
                app()->forgetInstance(PushKeys::class);

                if ($manifest['files']) {
                    $this->replaceFiles($staging.'/files');
                }
            } finally {
                $this->flag->clear();
            }
        } finally {
            File::deleteDirectory($staging);
        }

        Log::warning('Backup restored', ['created_at' => $manifest['created_at'], 'rows' => $rows, 'files' => $manifest['files'], 'two_factor_cleared' => $cleared]);

        return ['rows' => $rows, 'files' => $manifest['files'], 'two_factor_cleared' => $cleared];
    }

    private function open(string $path): TarReader
    {
        try {
            return new TarReader($path);
        } catch (Throwable) {
            throw new BackupFailed('The archive could not be opened.');
        }
    }

    /**
     * @return array{app_version: string, created_at: string, driver: string, migrations: list<string>, key: string, files: bool, tables: array<string, array{columns: list<string>, rows: int}>}
     */
    private function manifest(TarReader $reader): array
    {
        try {
            $entry = $reader->next();

            if ($entry === null || $entry['name'] !== 'manifest.json' || $entry['type'] !== '0') {
                throw new BackupFailed('This is not a NexusDAV backup.');
            }

            $manifest = json_decode($reader->read(self::MAX_MANIFEST_BYTES), true, 64, JSON_THROW_ON_ERROR);
        } catch (BackupFailed $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new BackupFailed('This is not a NexusDAV backup.');
        }

        if (! is_array($manifest) || ($manifest['format'] ?? null) !== BackupWriter::FORMAT) {
            throw new BackupFailed('This is not a NexusDAV backup.');
        }

        if (($manifest['version'] ?? null) !== BackupWriter::VERSION) {
            throw new BackupFailed('The backup was made by a newer NexusDAV.');
        }

        if (($manifest['driver'] ?? null) !== DB::connection()->getDriverName()) {
            throw new BackupFailed('The backup was made on another database system.');
        }

        $migrations = $manifest['migrations'] ?? null;
        $tables = $manifest['tables'] ?? null;

        if (! is_array($migrations) || ! is_array($tables) || ! is_string($manifest['key'] ?? null) || ! is_bool($manifest['files'] ?? null)) {
            throw new BackupFailed('This is not a NexusDAV backup.');
        }

        if (array_diff($migrations, array_keys($this->migrationFiles())) !== []) {
            throw new BackupFailed('The backup was made by a newer NexusDAV.');
        }

        foreach ($tables as $table => $info) {
            if (! in_array($table, Backups::TABLES, true) || ! is_array($info['columns'] ?? null) || ! is_int($info['rows'] ?? null)) {
                throw new BackupFailed('This is not a NexusDAV backup.');
            }

            foreach ($info['columns'] as $column) {
                if (! is_string($column) || preg_match('/^[a-z_][a-z0-9_]*$/', $column) !== 1) {
                    throw new BackupFailed('This is not a NexusDAV backup.');
                }
            }
        }

        /** @var array{app_version: string, created_at: string, driver: string, migrations: list<string>, key: string, files: bool, tables: array<string, array{columns: list<string>, rows: int}>} */
        return [
            'app_version' => (string) ($manifest['app_version'] ?? ''),
            'created_at' => (string) ($manifest['created_at'] ?? ''),
            'driver' => $manifest['driver'],
            'migrations' => array_values($migrations),
            'key' => $manifest['key'],
            'files' => $manifest['files'],
            'tables' => $tables,
        ];
    }

    /**
     * Unpacks the database part to <staging>/database and the files to
     * <staging>/files, refusing any entry it did not expect.
     *
     * @return array{app_version: string, created_at: string, driver: string, migrations: list<string>, key: string, files: bool, tables: array<string, array{columns: list<string>, rows: int}>}
     */
    private function unpack(string $path, string $staging): array
    {
        $reader = $this->open($path);

        try {
            $manifest = $this->manifest($reader);
            mkdir($staging.'/database', 0700);

            if ($manifest['files']) {
                mkdir($staging.'/files', 0750);
            }

            $seen = [];
            $entries = 0;

            while (($entry = $this->nextEntry($reader)) !== null) {
                if (++$entries > self::MAX_ENTRIES) {
                    throw new BackupFailed('The archive has more entries than a backup can have.');
                }

                $name = $entry['name'];

                if (preg_match('#^database/([a-z_]+)\.jsonl$#', $name, $match) === 1 && $entry['type'] === '0' && isset($manifest['tables'][$match[1]]) && ! isset($seen[$match[1]])) {
                    $seen[$match[1]] = true;
                    $this->ensureSpace($staging, $entry['size']);
                    $this->extract($reader, $staging.'/database/'.$match[1].'.jsonl', $entry['mtime']);

                    continue;
                }

                if ($manifest['files'] && ($name === 'files/' || $name === 'files') && $entry['type'] === '5') {
                    continue;
                }

                $relative = $manifest['files'] && str_starts_with($name, 'files/') ? $this->relative(substr($name, 6)) : null;

                if ($relative === null || ! in_array($entry['type'], ['0', '5'], true)) {
                    throw new BackupFailed('The archive has an entry that a backup does not have.');
                }

                $target = $staging.'/files/'.$relative;

                if ($entry['type'] === '5') {
                    if (! is_dir($target) && ! @mkdir($target, 0750, true)) {
                        throw new BackupFailed('Could not unpack the archive.');
                    }

                    continue;
                }

                if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0750, true)) {
                    throw new BackupFailed('Could not unpack the archive.');
                }

                $this->ensureSpace($staging, $entry['size']);
                $this->extract($reader, $target, $entry['mtime']);
            }

            if (count($seen) !== count($manifest['tables'])) {
                throw new BackupFailed('The archive is incomplete.');
            }

            return $manifest;
        } finally {
            $reader->close();
        }
    }

    /**
     * @return array{name: string, type: string, size: int, mtime: int}|null
     */
    private function nextEntry(TarReader $reader): ?array
    {
        try {
            return $reader->next();
        } catch (Throwable) {
            throw new BackupFailed('The archive is damaged.');
        }
    }

    private function ensureSpace(string $staging, int $size): void
    {
        $free = $this->freeSpace !== null ? ($this->freeSpace)($staging) : @disk_free_space($staging);

        if ($free !== false && $free < $size + self::SPARE_BYTES) {
            throw new BackupFailed('Not enough free space to unpack the backup.');
        }
    }

    private function extract(TarReader $reader, string $target, int $mtime): void
    {
        $handle = @fopen($target, 'xb');

        if ($handle === false) {
            throw new BackupFailed('Could not unpack the archive.');
        }

        try {
            $reader->copyTo($handle);
        } catch (Throwable) {
            throw new BackupFailed('The archive is damaged.');
        } finally {
            fclose($handle);
        }

        @touch($target, $mtime);
    }

    /**
     * A path inside the files folder, or null for an absolute path, an
     * empty part, "." or "..".
     */
    private function relative(string $path): ?string
    {
        $path = rtrim($path, '/');

        if ($path === '' || str_contains($path, "\0")) {
            return null;
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }

        return $path;
    }

    /**
     * Returns the number of rows and the users whose two-factor sign-in was
     * turned off: a secret saved under another APP_KEY cannot be read here.
     *
     * @param  array{key: string, migrations: list<string>, tables: array<string, array{columns: list<string>, rows: int}>}  $manifest
     * @return array{0: int, 1: list<string>}
     */
    private function restoreDatabase(array $manifest, string $directory): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $files = $this->migrationFiles();

        return DB::transaction(function () use ($manifest, $directory, $migrator, $files): array {
            $before = $this->collectionHighWater();
            $this->dropTables();

            $migrator->getRepository()->createRepository();
            $older = array_values(array_intersect_key($files, array_flip($manifest['migrations'])));
            $migrator->requireFiles($older);
            $migrator->runPending($older);

            $tables = array_keys($manifest['tables']);

            foreach (array_reverse($this->parentsFirst($tables)) as $table) {
                DB::table($table)->delete();
            }

            $rows = 0;

            foreach ($this->parentsFirst($tables) as $table) {
                $rows += $this->insertRows($table, $manifest['tables'][$table]['columns'], $directory.'/'.$table.'.jsonl');
                $this->flag->refresh();
            }

            $migrator->run([database_path('migrations'), ...$migrator->paths()]);
            $this->resetSequences($tables);
            $this->restartSync($before);

            $cleared = [];

            if (! $this->keyMatches($manifest)) {
                $users = DB::table('users')->whereNotNull('app_authentication_secret');
                $cleared = array_values(array_map('strval', (clone $users)->orderBy('username')->pluck('username')->all()));

                $users->update(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null]);
            }

            return [$rows, $cleared];
        });
    }

    /**
     * The highest id and change number each collection table has used.
     *
     * @return array<string, array{id: int, synctoken: int}>
     */
    private function collectionHighWater(): array
    {
        $high = [];

        foreach (self::COLLECTIONS as $table) {
            $high[$table] = Schema::hasTable($table)
                ? ['id' => max($this->lastId($table), (int) DB::table($table)->max('id')), 'synctoken' => (int) DB::table($table)->max('synctoken')]
                : ['id' => 0, 'synctoken' => 0];
        }

        return $high;
    }

    private function lastId(string $table): int
    {
        $name = DB::connection()->getTablePrefix().$table;

        if (DB::connection()->getDriverName() === 'pgsql') {
            return (int) DB::scalar("select pg_sequence_last_value(pg_get_serial_sequence(?, 'id')::regclass)", [$name]);
        }

        return (int) DB::selectOne('select seq from sqlite_sequence where name = ?', [$name])?->seq;
    }

    /**
     * @param  array<string, array{id: int, synctoken: int}>  $before
     */
    private function restartSync(array $before): void
    {
        $number = self::SYNC_TOKEN_GAP + max(array_merge(
            array_column($before, 'synctoken'),
            array_map(fn (string $table): int => (int) DB::table($table)->max('synctoken'), self::COLLECTIONS),
        ));

        foreach (self::COLLECTIONS as $table) {
            DB::table($table)->update(['synctoken' => $number, 'synctoken_min' => $number]);

            if ($before[$table]['id'] > max($this->lastId($table), (int) DB::table($table)->max('id'))) {
                $this->keepIdsAbove($table, $before[$table]['id']);
            }
        }
    }

    private function keepIdsAbove(string $table, int $id): void
    {
        $name = DB::connection()->getTablePrefix().$table;

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select("select setval(pg_get_serial_sequence(?, 'id'), ?)", [$name, $id]);

            return;
        }

        if (DB::selectOne('select seq from sqlite_sequence where name = ?', [$name]) === null) {
            DB::insert('insert into sqlite_sequence (name, seq) values (?, ?)', [$name, $id]);
        } else {
            DB::update('update sqlite_sequence set seq = ? where name = ?', [$id, $name]);
        }
    }

    /**
     * @return array<string, string> migration name => file
     */
    private function migrationFiles(): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');

        return $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
    }

    /**
     * Every table, children before parents on SQLite, where a dropped table
     * deletes its rows and checks the foreign keys that point at them.
     */
    private function dropTables(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            Schema::dropAllTables();

            return;
        }

        $tables = array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $table): bool => ! str_starts_with($table, 'sqlite_'),
        ));

        foreach (array_reverse($this->parentsFirst($tables)) as $table) {
            Schema::drop($table);
        }
    }

    /**
     * The tables ordered so that a table comes after every table its
     * foreign keys point at.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function parentsFirst(array $tables): array
    {
        $parents = [];

        foreach ($tables as $table) {
            $parents[$table] = array_values(array_filter(
                array_column(Schema::getForeignKeys($table), 'foreign_table'),
                fn (string $parent): bool => $parent !== $table && in_array($parent, $tables, true),
            ));
        }

        $ordered = [];

        while ($parents !== []) {
            $ready = array_keys(array_filter($parents, fn (array $list): bool => array_diff($list, $ordered) === []));

            if ($ready === []) {
                // A cycle: the rest in the order given.
                $ready = array_keys($parents);
            }

            foreach ($ready as $table) {
                $ordered[] = $table;
                unset($parents[$table]);
            }
        }

        return $ordered;
    }

    /**
     * @param  list<string>  $columns
     */
    private function insertRows(string $table, array $columns, string $path): int
    {
        $types = [];

        foreach (Schema::getColumns($table) as $column) {
            $types[$column['name']] = strtolower($column['type_name']);
        }

        foreach ($columns as $column) {
            if (! isset($types[$column])) {
                throw new BackupFailed('The archive does not match the database.');
            }
        }

        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $statement = $connection->getPdo()->prepare(
            'insert into '.$grammar->wrapTable($table).' ('.$grammar->columnize($columns).') values ('.implode(', ', array_fill(0, count($columns), '?')).')'
        );

        $pgsql = $connection->getDriverName() === 'pgsql';
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new BackupFailed('Could not unpack the archive.');
        }

        $rows = 0;

        try {
            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }

                try {
                    $values = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new BackupFailed('The archive is damaged.');
                }

                if (! is_array($values) || count($values) !== count($columns)) {
                    throw new BackupFailed('The archive is damaged.');
                }

                foreach (array_values($values) as $index => $value) {
                    $type = $types[$columns[$index]];
                    $encoded = is_array($value);

                    if ($encoded) {
                        $decoded = is_string($value['$b64'] ?? null) ? base64_decode($value['$b64'], true) : false;

                        if ($decoded === false) {
                            throw new BackupFailed('The archive is damaged.');
                        }

                        $value = $decoded;
                    }

                    match (true) {
                        $value === null => $statement->bindValue($index + 1, null, PDO::PARAM_NULL),
                        $pgsql && $type === 'bytea', ! $pgsql && $encoded => $statement->bindValue($index + 1, $value, PDO::PARAM_LOB),
                        is_bool($value) || ($pgsql && $type === 'bool') => $statement->bindValue($index + 1, (bool) $value, PDO::PARAM_BOOL),
                        is_int($value) => $statement->bindValue($index + 1, $value, PDO::PARAM_INT),
                        default => $statement->bindValue($index + 1, is_float($value) ? (string) $value : $value, PDO::PARAM_STR),
                    };
                }

                $statement->execute();
                $rows++;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * @param  list<string>  $tables
     */
    private function resetSequences(array $tables): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($tables as $table) {
            $wrapped = DB::connection()->getQueryGrammar()->wrapTable($table);
            DB::select("select setval(pg_get_serial_sequence(?, 'id'), coalesce((select max(id) from {$wrapped}), 1), (select max(id) from {$wrapped}) is not null)", [DB::connection()->getTablePrefix().$table]);
        }
    }

    /**
     * Puts the unpacked homes and trash in place of the current ones, which
     * are then deleted. Each entry of the root is moved on its own: the root
     * can be a mount point, which cannot be renamed, and what else it holds
     * (.zfs, lost+found) is left alone.
     */
    private function replaceFiles(string $unpacked): void
    {
        $root = $this->storage->root();
        $prefix = $root.'/'.self::STAGING.bin2hex(random_bytes(6)).'-';
        $previous = [];

        foreach ($this->storage->rootEntries(true) as $name) {
            if (! @rename($root.'/'.$name, $prefix.$name)) {
                $this->moveBack($previous);

                throw new BackupFailed('The database was restored, but the current files could not be moved out of the way, so they are kept.', true);
            }

            $previous[] = [$root.'/'.$name, $prefix.$name];
        }

        $placed = [];

        foreach (is_dir($unpacked) ? (scandir($unpacked) ?: []) : [] as $name) {
            if (! FileStorage::isRootEntry($name)) {
                continue;
            }

            if (! @rename($unpacked.'/'.$name, $root.'/'.$name)) {
                $this->moveBack($placed);
                $this->moveBack($previous);

                throw new BackupFailed('The database was restored, but the files of the backup could not be put in place; the current files are kept.', true);
            }

            $placed[] = [$unpacked.'/'.$name, $root.'/'.$name];
        }

        foreach ($previous as [, $path]) {
            try {
                $this->storage->deleteTree($path);
            } catch (Throwable $exception) {
                Log::error('Restore could not delete the previous files', ['exception' => $exception]);
            }
        }
    }

    /**
     * @param  list<array{0: string, 1: string}>  $moved  the old and the new path of each entry
     */
    private function moveBack(array $moved): void
    {
        foreach (array_reverse($moved) as [$original, $path]) {
            @rename($path, $original);
        }
    }
}
