<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\ItemTrash;
use App\Services\Portal\Exceptions\NotFound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The trash of events, tasks, notes and contacts (PR 87) as the signed-in
 * user sees it: the copies kept of objects deleted from the user's own
 * calendars and address books, by the user, a sharee or a client. A restore
 * writes the copy back through the store, like a new item: under its old
 * name, or a new one when that name is taken; refused when another item of
 * the collection has its UID, when the collection is read-only or does not
 * take the component now.
 */
final class TrashedItems
{
    public function __construct(private PortalCollections $collections) {}

    /**
     * The user's copies of one kind (ItemIndex::EVENT, TASK, NOTE, CONTACT),
     * newest first.
     *
     * @return list<array{id: int, title: string, collection: string, deleted_at: string}>
     */
    public function list(User $user, string $kind): array
    {
        $names = [];

        foreach ($kind === ItemIndex::CONTACT ? $this->collections->addressBooks($user) : $this->collections->calendars($user) as $ref) {
            if ($ref->isOwner()) {
                $names[$ref->id] = $ref->name;
            }
        }

        $column = $kind === ItemIndex::CONTACT ? 'addressbook_id' : 'calendar_id';
        $rows = [];

        foreach (DB::table(ItemTrash::TABLE)->where('user_id', $user->id)->where('kind', $kind)->orderByDesc('deleted_at')->orderByDesc('id')->get(['id', $column, 'uri', 'title', 'deleted_at']) as $row) {
            $title = is_string($row->title) && trim($row->title) !== '' ? $row->title : (string) $row->uri;
            $rows[] = [
                'id' => (int) $row->id,
                'title' => $title,
                'collection' => $names[(int) $row->{$column}] ?? '',
                'deleted_at' => (string) $row->deleted_at,
            ];
        }

        return $rows;
    }

    public function count(User $user, string $kind): int
    {
        return DB::table(ItemTrash::TABLE)->where('user_id', $user->id)->where('kind', $kind)->count();
    }

    /**
     * Writes the copy back and removes it from the trash.
     */
    public function restore(User $user, int $id): ItemResult
    {
        $row = $this->row($user, $id);
        $calendar = $row->calendar_id !== null;
        $collectionId = (int) ($calendar ? $row->calendar_id : $row->addressbook_id);
        $uri = (string) $row->uri;
        $taken = $calendar
            ? DB::table('calendarobjects')->where('calendarid', $collectionId)->where('uri', $uri)->exists()
            : DB::table('cards')->where('addressbookid', $collectionId)->where('uri', $uri)->exists();

        if ($taken) {
            $uri = Str::uuid().($calendar ? '.ics' : '.vcf');
        }

        $store = $calendar ? app(CalendarItemStore::class) : app(ContactStore::class);

        return DB::transaction(function () use ($store, $user, $collectionId, $uri, $row, $id): ItemResult {
            $result = $store->create($user, $collectionId, $uri, BinaryValue::toString($row->body));
            DB::table(ItemTrash::TABLE)->where('id', $id)->delete();

            return $result;
        });
    }

    public function forget(User $user, int $id): void
    {
        $this->row($user, $id);
        DB::table(ItemTrash::TABLE)->where('id', $id)->where('user_id', $user->id)->delete();
    }

    private function row(User $user, int $id): object
    {
        return DB::table(ItemTrash::TABLE)->where('id', $id)->where('user_id', $user->id)->first() ?? throw new NotFound;
    }
}
