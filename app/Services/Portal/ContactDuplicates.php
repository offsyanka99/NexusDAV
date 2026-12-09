<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;

/**
 * Finds contacts that look like the same person (PR 91), in every address
 * book the user can read, from item_index alone: no card is opened. Two
 * contacts are duplicates when they share an email, or share a phone number
 * and a name; a name alone or a phone alone is not enough. Pairs chain into
 * groups (A and B share an email, B and C a phone and name). The index holds
 * the first email and the first phone of each card.
 */
final class ContactDuplicates
{
    /**
     * A larger group is listed but not offered for merging.
     */
    public const MAX_GROUP = 20;

    /**
     * Contacts compared at most, the first by index id; the rest are left out.
     */
    public const MAX_SCAN = 20000;

    public function __construct(private PortalAddressBooks $books) {}

    /**
     * Whether the user has more contacts than groups() compares.
     */
    public function capped(User $user): bool
    {
        $books = $this->books->all($user);

        return $books !== [] && ItemIndex::query()->inCollections($books)->ofKind(ItemIndex::CONTACT)->count() > self::MAX_SCAN;
    }

    /**
     * The groups of two or more contacts, by the name of their first contact.
     *
     * @return list<list<array{id: int, book: CollectionRef, uri: string, name: string, email: ?string, phone: ?string}>>
     */
    public function groups(User $user): array
    {
        $books = [];

        foreach ($this->books->all($user) as $ref) {
            $books[$ref->id] = $ref;
        }

        if ($books === []) {
            return [];
        }

        $rows = [];
        $parent = [];
        $seen = [];
        $scanned = 0;

        $query = ItemIndex::query()
            ->inCollections(array_values($books))
            ->ofKind(ItemIndex::CONTACT)
            ->select(['id', 'addressbook_id', 'uri', 'title', 'sort_name', 'email', 'phone']);

        foreach ($query->lazyById(500) as $index) {
            if (++$scanned > self::MAX_SCAN) {
                break;
            }

            $id = (int) $index->id;
            $parent[$id] = $id;
            $rows[$id] = [
                'id' => $id,
                'book' => $books[(int) $index->addressbook_id],
                'uri' => (string) $index->uri,
                'name' => filled($index->title) ? (string) $index->title : __('(No name)'),
                'email' => $index->email,
                'phone' => $index->phone,
            ];

            $email = self::email((string) $index->email);
            $name = self::name((string) $index->sort_name);
            $phone = self::phone((string) $index->phone);

            foreach ([$email === '' ? null : "e\0".$email, $name === '' || $phone === '' ? null : "p\0".$name."\0".$phone] as $key) {
                if ($key === null) {
                    continue;
                }

                if (isset($seen[$key])) {
                    self::union($parent, $seen[$key], $id);
                } else {
                    $seen[$key] = $id;
                }
            }
        }

        $groups = [];

        foreach (array_keys($parent) as $id) {
            $groups[self::find($parent, $id)][] = $rows[$id];
        }

        $groups = array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1));
        usort($groups, static fn (array $a, array $b): int => [mb_strtolower($a[0]['name']), $a[0]['id']] <=> [mb_strtolower($b[0]['name']), $b[0]['id']]);

        return $groups;
    }

    public static function email(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * The digits of a phone number; the last eight when there are at least
     * eight, so "+44 20 7946 0958" and "020 7946 0958" are the same number.
     */
    public static function phone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        return strlen($digits) >= 8 ? substr($digits, -8) : $digits;
    }

    /**
     * The family and given name (else the display name), as the index sorts by.
     */
    public static function name(string $sortName): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($sortName)));
    }

    /**
     * @param  array<int, int>  $parent
     */
    private static function find(array &$parent, int $id): int
    {
        while ($parent[$id] !== $id) {
            $parent[$id] = $parent[$parent[$id]];
            $id = $parent[$id];
        }

        return $id;
    }

    /**
     * @param  array<int, int>  $parent
     */
    private static function union(array &$parent, int $a, int $b): void
    {
        $a = self::find($parent, $a);
        $b = self::find($parent, $b);

        if ($a !== $b) {
            $parent[max($a, $b)] = min($a, $b);
        }
    }
}
