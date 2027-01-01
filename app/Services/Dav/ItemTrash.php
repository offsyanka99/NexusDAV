<?php

namespace App\Services\Dav;

use App\Models\ItemIndex;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use PDO;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\Server;
use Throwable;

/**
 * Keeps a copy of each event, task, note and contact a user deletes (PR 87),
 * in deleted_objects, for the owner of its calendar or address book. Only a
 * delete the user asked for keeps one: a DAV DELETE of the object, or a
 * delete on the portal (ItemStore::delete(), deleteMany()). A MOVE, a refresh
 * of a holiday or birthday calendar and a deleted collection keep none. The
 * copy is written by the backend before the object goes, in the same
 * transaction, so both stay or both go.
 */
final class ItemTrash
{
    public const TABLE = 'deleted_objects';

    /**
     * After the auth plugin (10) and the write lock (110).
     */
    private const PRIORITY = 120;

    private const KINDS = ['VEVENT' => ItemIndex::EVENT, 'VTODO' => ItemIndex::TASK, 'VJOURNAL' => ItemIndex::NOTE];

    private ?int $actorId = null;

    /**
     * Runs $delete with a copy kept of each object it deletes, deleted by $actor.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $delete
     * @return TResult
     */
    public function keeping(User $actor, Closure $delete): mixed
    {
        $before = $this->actorId;
        $this->actorId = (int) $actor->id;

        try {
            return $delete();
        } finally {
            $this->actorId = $before;
        }
    }

    /**
     * A DAV DELETE keeps a copy of the object; no other method does.
     */
    public function attach(Server $server): void
    {
        $server->on('beforeMethod:DELETE', function () use ($server): void {
            $auth = $server->getPlugin('auth');
            $principal = $auth instanceof AuthPlugin ? $auth->getCurrentPrincipal() : null;

            if (is_string($principal)) {
                $id = User::forPrincipal($principal)?->getKey();
                $this->actorId = $id === null ? null : (int) $id;
            }
        }, self::PRIORITY);
    }

    public function reset(): void
    {
        $this->actorId = null;
    }

    public function calendarObject(int $calendarId, string $uri): void
    {
        if ($this->actorId === null) {
            return;
        }

        $object = DB::table('calendarobjects')->where('calendarid', $calendarId)->where('uri', $uri)->first(['calendardata', 'etag', 'uid', 'componenttype']);
        $owner = DB::table('calendarinstances')->where('calendarid', $calendarId)->where('access', 1)->value('principaluri');

        if ($object === null || ! is_string($owner)) {
            return;
        }

        $index = $this->indexRow('calendar_id', $calendarId, $uri, ['kind', 'title']);
        $kind = $index !== null ? (string) $index->kind : (self::KINDS[strtoupper((string) $object->componenttype)] ?? ItemIndex::EVENT);

        $this->keep($owner, $kind, ['calendar_id' => $calendarId], $uri, $object->uid, $index?->title, $object->calendardata, $object->etag);
    }

    public function card(int $addressBookId, string $uri): void
    {
        if ($this->actorId === null) {
            return;
        }

        $card = DB::table('cards')->where('addressbookid', $addressBookId)->where('uri', $uri)->first(['carddata', 'etag']);
        $owner = DB::table('addressbooks')->where('id', $addressBookId)->value('principaluri');

        if ($card === null || ! is_string($owner)) {
            return;
        }

        $index = $this->indexRow('addressbook_id', $addressBookId, $uri, ['uid', 'title']);

        $this->keep($owner, ItemIndex::CONTACT, ['addressbook_id' => $addressBookId], $uri, $index?->uid, $index?->title, $card->carddata, $card->etag);
    }

    /**
     * Removes the copies older than $days days.
     */
    public static function purge(int $days): int
    {
        return DB::table(self::TABLE)->where('deleted_at', '<', now()->subDays(max(1, $days)))->delete();
    }

    /**
     * The index only adds a title; a failing index must not fail the delete.
     * The savepoint keeps a PostgreSQL transaction usable after an error.
     *
     * @param  list<string>  $columns
     */
    private function indexRow(string $column, int $collectionId, string $uri, array $columns): ?object
    {
        try {
            return DB::transaction(fn () => DB::table('item_index')->where($column, $collectionId)->where('uri', $uri)->first($columns));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, int>  $collection
     */
    private function keep(string $owner, string $kind, array $collection, string $uri, mixed $uid, mixed $title, mixed $body, mixed $etag): void
    {
        $ownerId = User::forPrincipal($owner)?->getKey();

        if ($ownerId === null) {
            return;
        }

        $row = [
            'user_id' => (int) $ownerId,
            'actor_id' => $this->actorId,
            'kind' => $kind,
            ...$collection,
            'uri' => $uri,
            'uid' => is_string($uid) ? $uid : null,
            'title' => is_string($title) ? $title : null,
            'body' => BinaryValue::toString($body),
            'etag' => is_string($etag) ? $etag : null,
            'deleted_at' => now(),
        ];

        // PostgreSQL rejects a text binding for bytea when the body has an
        // iCalendar escape such as \n. A large-object binding sends the bytes.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            DB::table(self::TABLE)->insert($row);

            return;
        }

        $columns = array_keys($row);
        $statement = DB::connection()->getPdo()->prepare(
            'insert into '.self::TABLE.' ('.implode(', ', $columns).') values ('.implode(', ', array_fill(0, count($columns), '?')).')',
        );
        $index = 1;

        foreach ($row as $column => $value) {
            if ($column === 'body') {
                $statement->bindValue($index, $value, PDO::PARAM_LOB);
            } elseif ($value === null) {
                $statement->bindValue($index, null, PDO::PARAM_NULL);
            } else {
                $statement->bindValue($index, $value);
            }

            $index++;
        }

        $statement->execute();
    }
}
