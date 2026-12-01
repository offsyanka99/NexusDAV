<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Dav\AddressBookBackend;
use App\Services\Dav\BinaryValue;
use App\Services\Portal\Index\IndexValues;
use App\Services\Portal\Index\ItemIndexer;
use Illuminate\Support\Facades\DB;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Document;
use Sabre\VObject\Parser\MimeDir;

/**
 * Contacts of the user's address books, written through AddressBookBackend
 * like a CardDAV PUT or DELETE. A card keeps the vCard version it has; only
 * a new contact from a form is written as vCard 3.0 (Decision 13).
 */
final class ContactStore extends ItemStore
{
    /**
     * A new contact from a form: vCard 3.0, a random UUID as its UID and
     * <uid>.vcf as its URI.
     */
    public function createFromForm(User $user, int $addressBookId, VCard $card): ItemResult
    {
        if ($card->getDocumentType() !== Document::VCARD30) {
            $card = $card->convert(Document::VCARD30);
        }

        $uid = $this->newUid();
        $card->remove('UID');
        $card->add('UID', $uid);

        return $this->create($user, $addressBookId, $uid.'.vcf', $card->serialize());
    }

    /**
     * The UID of a stored card, read from its text without parsing the
     * whole card: cards have no UID column.
     */
    public static function uidOf(string $data): ?string
    {
        $unfolded = (string) preg_replace("/\r?\n[ \t]/", '', $data);

        if (preg_match('/^(?:[A-Za-z0-9-]+\.)?UID(?:;(?:[^:;"\r\n]|"[^"\r\n]*")*)*:([^\r\n]*)/mi', $unfolded, $match) !== 1) {
            return null;
        }

        $uid = trim($match[1]);

        return $uid === '' ? null : $uid;
    }

    protected function type(): string
    {
        return CollectionRef::ADDRESS_BOOK;
    }

    protected function extension(): string
    {
        return '.vcf';
    }

    /**
     * The parser's UID in the form item_index stores: trimmed, without NUL
     * bytes, at most 200 characters. A current index row is compared with
     * that, not with the raw UID line.
     */
    protected function validate(string $data, CollectionRef $ref): ValidatedItem
    {
        $item = $this->validator->card($data);

        return new ValidatedItem($item->data, IndexValues::text($item->uid, 200) ?? $item->uid, $item->component);
    }

    protected function current(CollectionRef $ref, string $uri): ?array
    {
        $row = DB::table('cards')->where('addressbookid', $ref->id)->where('uri', $uri)->first(['etag', 'carddata']);

        if ($row === null) {
            return null;
        }

        return ['etag' => '"'.$row->etag.'"', 'uid' => $this->cardUid($row->carddata)];
    }

    protected function byUid(CollectionRef $ref): array
    {
        $rows = $this->cardRows($ref);
        $bodies = $this->cardBodies($rows);
        $cards = [];

        foreach ($rows as $row) {
            $uid = $row->index_uid !== null ? (string) $row->index_uid : $this->cardUid($bodies[(int) $row->id] ?? null);

            if ($uid !== null && $uid !== '' && ! isset($cards[$uid])) {
                $cards[$uid] = ['uri' => (string) $row->uri, 'etag' => '"'.$row->etag.'"'];
            }
        }

        return $cards;
    }

    protected function storedUris(CollectionRef $ref): array
    {
        return DB::table('cards')->where('addressbookid', $ref->id)->pluck('uri')->map(static fn (mixed $uri): string => (string) $uri)->all();
    }

    protected function uidTakenBy(CollectionRef $ref, string $uid, string $exceptUri): ?string
    {
        $indexed = DB::table('item_index')
            ->join('cards', function ($join): void {
                $join->on('cards.addressbookid', '=', 'item_index.addressbook_id')
                    ->on('cards.uri', '=', 'item_index.uri')
                    ->on('cards.etag', '=', 'item_index.etag');
            })
            ->where('item_index.addressbook_id', $ref->id)
            ->where('item_index.indexer_version', '>=', ItemIndexer::VERSION)
            ->where('item_index.uid', $uid)
            ->where('item_index.uri', '!=', $exceptUri)
            ->value('item_index.uri');

        if (is_string($indexed)) {
            return $indexed;
        }

        $rows = $this->cardRows($ref);
        $bodies = $this->cardBodies($rows);

        foreach ($rows as $row) {
            if ($row->index_uid !== null || (string) $row->uri === $exceptUri) {
                continue;
            }

            if ($this->cardUid($bodies[(int) $row->id] ?? null) === $uid) {
                return (string) $row->uri;
            }
        }

        return null;
    }

    protected function backendCreate(CollectionRef $ref, string $uri, string $data): string
    {
        return (string) $this->backend()->createCard($ref->id, $uri, $data);
    }

    protected function backendUpdate(CollectionRef $ref, string $uri, string $data): string
    {
        return (string) $this->backend()->updateCard($ref->id, $uri, $data);
    }

    protected function backendDelete(CollectionRef $ref, string $uri): void
    {
        $this->backend()->deleteCard($ref->id, $uri);
    }

    /**
     * Every card, with the UID from a current index row (same ETag, indexer
     * version in use). index_uid is null when that row is missing: the body
     * is read only for those cards.
     *
     * @return list<object{id: int|string, uri: string, etag: string|null, index_uid: ?string}>
     */
    private function cardRows(CollectionRef $ref): array
    {
        return DB::table('cards')
            ->leftJoin('item_index', function ($join): void {
                $join->on('item_index.addressbook_id', '=', 'cards.addressbookid')
                    ->on('item_index.uri', '=', 'cards.uri')
                    ->on('item_index.etag', '=', 'cards.etag')
                    ->where('item_index.indexer_version', '>=', ItemIndexer::VERSION);
            })
            ->where('cards.addressbookid', $ref->id)
            ->orderBy('cards.id')
            ->get(['cards.id', 'cards.uri', 'cards.etag', 'item_index.uid as index_uid'])
            ->all();
    }

    /**
     * The card bodies that have no current index row.
     *
     * @param  list<object{id: int|string, index_uid: ?string}>  $rows
     * @return array<int, mixed>
     */
    private function cardBodies(array $rows): array
    {
        $missing = [];

        foreach ($rows as $row) {
            if ($row->index_uid === null) {
                $missing[] = (int) $row->id;
            }
        }

        if ($missing === []) {
            return [];
        }

        $bodies = [];

        foreach (DB::table('cards')->whereIn('id', $missing)->get(['id', 'carddata']) as $row) {
            $bodies[(int) $row->id] = $row->carddata;
        }

        return $bodies;
    }

    /**
     * The UID in the same form as item_index.uid: the parser's value, not
     * the raw UID line.
     */
    private function cardUid(mixed $data): ?string
    {
        $raw = self::uidOf(BinaryValue::toString($data));

        if ($raw === null) {
            return null;
        }

        $unescaped = MimeDir::unescapeValue($raw, '');

        return IndexValues::text(is_string($unescaped) ? $unescaped : '', 200);
    }

    private function backend(): AddressBookBackend
    {
        return app(AddressBookBackend::class);
    }
}
