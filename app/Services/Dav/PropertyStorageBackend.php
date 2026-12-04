<?php

namespace App\Services\Dav;

use Illuminate\Support\Facades\DB;
use Sabre\DAV\PropertyStorage\Backend\PDO as SabrePropertyBackend;
use Sabre\DAV\PropFind;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Server;
use Sabre\DAV\Xml\Property\Complex;
use Sabre\Uri;

/**
 * sabre's property storage queried once per resource, so a depth-1 PROPFIND
 * on a calendar of 500 events ran 500 queries. This loads the dead properties
 * of every child of a collection in one query and answers the siblings from
 * that. The cache lives for one request and is dropped on any write.
 * Property names longer than the column are refused with 403.
 */
final class PropertyStorageBackend extends SabrePropertyBackend
{
    /**
     * @var array<string, array<string, list<array{name: string, value: mixed, valuetype: mixed}>>>
     */
    private array $byParent = [];

    public function propFind($path, PropFind $propFind)
    {
        if (! $propFind->isAllProps() && count($propFind->get404Properties()) === 0) {
            return;
        }

        foreach ($this->rowsFor((string) $path) as $row) {
            $value = $row['value'] === null ? null : BinaryValue::toString($row['value']);

            switch ($row['valuetype'] === null ? null : (int) $row['valuetype']) {
                case null:
                case self::VT_STRING:
                    $propFind->set($row['name'], $value);
                    break;
                case self::VT_XML:
                    $propFind->set($row['name'], new Complex((string) $value));
                    break;
                case self::VT_OBJECT:
                    $propFind->set($row['name'], unserialize((string) $value));
                    break;
            }
        }
    }

    public function propPatch($path, PropPatch $propPatch)
    {
        $this->byParent = [];

        foreach ($propPatch->getRemainingMutations() as $name) {
            if (mb_strlen((string) $name) > DavLimits::PROPERTY_NAME) {
                $propPatch->setResultCode($name, 403);
            }
        }

        parent::propPatch($path, $propPatch);
    }

    /**
     * sabre's delete matches children with LIKE, which on SQLite also takes
     * a path that differs only in case.
     */
    public function delete($path)
    {
        $this->byParent = [];

        $this->deleteTree((string) $path);
    }

    public function move($source, $destination)
    {
        $this->byParent = [];

        // Row by row in sabre; one transaction, so a failure leaves the
        // properties at the source rather than split between the two paths.
        DB::transaction(fn () => parent::move($source, $destination));
    }

    /**
     * Dead properties follow a COPY (RFC 4918, 9.8.2); sabre's property
     * plugin has no copy hook. The destination's old properties go first,
     * because sabre replaces an existing destination without an unbind
     * event. Depth 0 copies the collection's own properties only.
     */
    public function copy(string $source, string $destination, int $depth): void
    {
        $this->byParent = [];

        DB::transaction(function () use ($source, $destination, $depth): void {
            $this->deleteTree($destination);

            $select = $this->pdo->prepare('SELECT id, path FROM '.$this->tableName." WHERE path = ? OR path LIKE ? ESCAPE '='");
            $select->execute([$source, strtr($source, ['=' => '==', '%' => '=%', '_' => '=_']).'/%']);
            $rows = $select->fetchAll(\PDO::FETCH_ASSOC);

            $insert = $this->pdo->prepare(
                'INSERT INTO '.$this->tableName.' (path, name, valuetype, value) SELECT ?, name, valuetype, value FROM '.$this->tableName.' WHERE id = ?',
            );

            foreach ($rows as $row) {
                $path = (string) $row['path'];

                // SQLite LIKE ignores case.
                if ($path !== $source && ! str_starts_with($path, $source.'/')) {
                    continue;
                }

                $relative = substr($path, strlen($source) + 1);

                if ($relative !== '' && $depth !== Server::DEPTH_INFINITY && substr_count($relative, '/') + 1 > $depth) {
                    continue;
                }

                $insert->execute([$relative === '' ? $destination : $destination.'/'.$relative, $row['id']]);
            }
        });
    }

    /**
     * The dead properties of a path and everything below it, with the path
     * relative to it ('' for the path itself), for the trash (PR 86). A
     * value is base64, because it may be any bytes.
     *
     * @return list<array{path: string, name: string, valuetype: ?int, value: ?string}>
     */
    public function export(string $path): array
    {
        $rows = [];

        foreach (array_chunk(PathTree::ids(DB::table($this->tableName), 'path', $path), PathTree::CHUNK) as $ids) {
            foreach (DB::table($this->tableName)->whereIn('id', $ids)->orderBy('id')->get() as $row) {
                $rows[] = [
                    'path' => substr((string) $row->path, strlen($path)),
                    'name' => (string) $row->name,
                    'valuetype' => $row->valuetype === null ? null : (int) $row->valuetype,
                    'value' => $row->value === null ? null : base64_encode(BinaryValue::toString($row->value)),
                ];
            }
        }

        return $rows;
    }

    /**
     * Puts rows from export() back under a path, replacing a property of the
     * same name.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function import(string $path, array $rows): void
    {
        $this->byParent = [];

        DB::transaction(function () use ($path, $rows): void {
            $delete = $this->pdo->prepare('DELETE FROM '.$this->tableName.' WHERE path = ? AND name = ?');
            $insert = $this->pdo->prepare('INSERT INTO '.$this->tableName.' (path, name, valuetype, value) VALUES (?, ?, ?, ?)');

            foreach ($rows as $row) {
                $relative = (string) ($row['path'] ?? '');
                $name = (string) ($row['name'] ?? '');

                if ($name === '' || ($relative !== '' && ! str_starts_with($relative, '/')) || str_contains($relative, '..')) {
                    continue;
                }

                $target = $path.$relative;
                $value = isset($row['value']) && is_string($row['value']) ? base64_decode($row['value'], true) : null;
                $stream = null;

                if (is_string($value)) {
                    $stream = fopen('php://memory', 'r+');
                    fwrite($stream, $value);
                    rewind($stream);
                }

                $delete->execute([$target, $name]);
                $insert->bindValue(1, $target);
                $insert->bindValue(2, $name);
                $insert->bindValue(3, isset($row['valuetype']) ? (int) $row['valuetype'] : null, isset($row['valuetype']) ? \PDO::PARAM_INT : \PDO::PARAM_NULL);
                $insert->bindValue(4, $stream, $stream === null ? \PDO::PARAM_NULL : \PDO::PARAM_LOB);
                $insert->execute();
            }
        });
    }

    private function deleteTree(string $path): void
    {
        foreach (array_chunk(PathTree::ids(DB::table($this->tableName), 'path', $path), PathTree::CHUNK) as $ids) {
            DB::table($this->tableName)->whereIn('id', $ids)->delete();
        }
    }

    /**
     * @return list<array{name: string, value: mixed, valuetype: mixed}>
     */
    private function rowsFor(string $path): array
    {
        if ($path === '') {
            return $this->select('SELECT path, name, value, valuetype FROM '.$this->tableName.' WHERE path = ?', [''])[''] ?? [];
        }

        $parent = Uri\split($path)[0];

        if (! array_key_exists($parent, $this->byParent)) {
            $this->byParent[$parent] = $this->children($parent);
        }

        return $this->byParent[$parent][$path] ?? [];
    }

    /**
     * Rows for the direct children of $parent, grouped by path.
     *
     * @return array<string, list<array{name: string, value: mixed, valuetype: mixed}>>
     */
    private function children(string $parent): array
    {
        if ($parent === '') {
            $rows = $this->select(
                'SELECT path, name, value, valuetype FROM '.$this->tableName." WHERE path NOT LIKE '%/%'",
                [],
            );
        } else {
            $prefix = strtr($parent, ['=' => '==', '%' => '=%', '_' => '=_']).'/';
            $rows = $this->select(
                'SELECT path, name, value, valuetype FROM '.$this->tableName
                ." WHERE path LIKE ? ESCAPE '=' AND path NOT LIKE ? ESCAPE '='",
                [$prefix.'%', $prefix.'%/%'],
            );
        }

        // SQLite LIKE ignores case, so keep only the exact parent.
        $children = [];

        foreach ($rows as $path => $pathRows) {
            if (Uri\split((string) $path)[0] === $parent) {
                $children[(string) $path] = $pathRows;
            }
        }

        return $children;
    }

    /**
     * @param  list<string>  $bindings
     * @return array<string, list<array{name: string, value: mixed, valuetype: mixed}>>
     */
    private function select(string $sql, array $bindings): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);
        $grouped = [];

        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            $value = $row['value'];

            // A bytea stream must be read before the next row is fetched.
            if (is_resource($value)) {
                $value = BinaryValue::toString($value);
            }

            $grouped[(string) $row['path']][] = [
                'name' => (string) $row['name'],
                'value' => $value,
                'valuetype' => $row['valuetype'],
            ];
        }

        return $grouped;
    }
}
