<?php

namespace App\Services\Portal;

use App\Models\ItemIndex;
use App\Models\User;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\PortalException;
use finfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;

/**
 * Merges a group of duplicate contacts into one (PR 91). The user keeps one
 * card they can change and picks, field by field, whose name, organisation,
 * title, birthday, note and photo it gets; emails, phones and addresses can
 * come from every card, each value once. Every other property of the kept
 * card stays as it is (Decision 13); nothing else is taken from the copies.
 * The kept card is saved through ContactStore, then the copies the user can
 * change are deleted through it, one address book at a time in id order. A
 * copy in a book the user cannot change stays.
 */
final class ContactMerge
{
    public const FIELDS = ['name', 'organization', 'title', 'birthday', 'note', 'photo'];

    public const LISTS = ['emails', 'phones', 'addresses'];

    public function __construct(
        private PortalAddressBooks $books,
        private ContactReader $reader,
        private ContactStore $store,
    ) {}

    /**
     * The contacts of a group (item_index ids), read again for the user.
     *
     * @param  list<int>  $ids
     * @return list<MergeMember>
     */
    public function members(User $user, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $books = [];

        foreach ($this->books->all($user) as $ref) {
            $books[$ref->id] = $ref;
        }

        $rows = ItemIndex::query()
            ->whereIn('id', $ids)
            ->whereIn('addressbook_id', array_keys($books))
            ->ofKind(ItemIndex::CONTACT)
            ->orderBy('id')
            ->get(['id', 'addressbook_id', 'uri']);

        if ($ids === [] || $rows->count() !== count($ids)) {
            throw new NotFound;
        }

        $members = [];

        foreach ($rows->values() as $position => $row) {
            $item = $this->reader->get($user, (int) $row->addressbook_id, (string) $row->uri);
            $modified = DB::table('cards')->where('addressbookid', $item->collection->id)->where('uri', $item->uri)->value('lastmodified');
            $members[] = new MergeMember('m'.$position, $item, ContactFields::read($item->card()), (int) $modified);
        }

        return $members;
    }

    /**
     * The card kept by default: the newest one the user can change.
     *
     * @param  list<MergeMember>  $members
     */
    public function keeper(array $members): ?MergeMember
    {
        $writable = array_values(array_filter($members, static fn (MergeMember $member): bool => $member->writable()));
        usort($writable, static fn (MergeMember $a, MergeMember $b): int => [$b->modified, $b->key] <=> [$a->modified, $a->key]);

        return $writable[0] ?? null;
    }

    /**
     * The choices of the form: for each field, the cards with a different
     * value (key => label); a field with fewer than two is not asked. For
     * each list, every value once (option => label).
     *
     * @param  list<MergeMember>  $members
     * @return array<string, array<string, string>>
     */
    public function options(array $members): array
    {
        $options = [];

        foreach (self::FIELDS as $field) {
            $values = [];

            foreach ($members as $member) {
                $value = $this->value($member, $field);

                if ($value !== null && ! isset($values[$value['same']])) {
                    $values[$value['same']] = [$member->key, $value['label']];
                }
            }

            $options[$field] = count($values) > 1 ? array_column($values, 1, 0) : [];
        }

        foreach (self::LISTS as $list) {
            $options[$list] = [];
            $seen = [];

            foreach ($members as $member) {
                foreach ($member->fields[$list] as $position => $entry) {
                    $same = self::same($list, $entry);

                    if ($same !== '' && ! isset($seen[$same])) {
                        $seen[$same] = true;
                        $options[$list][$member->key.'-'.$position] = self::entryLabel($list, $entry);
                    }
                }
            }
        }

        return $options;
    }

    /**
     * For each field, the card whose value is kept unless the user picks
     * another: the kept card's own value, else the first card that has one.
     *
     * @param  list<MergeMember>  $members
     * @return array<string, ?string>
     */
    public function defaults(array $members, MergeMember $keeper): array
    {
        $defaults = [];

        foreach (self::FIELDS as $field) {
            $defaults[$field] = null;

            foreach ([$keeper, ...$members] as $member) {
                if ($this->value($member, $field) !== null) {
                    $defaults[$field] = $member->key;

                    break;
                }
            }
        }

        return $defaults;
    }

    /**
     * Saves the merged card and deletes the copies the user can change.
     * The ETags are the ones the form was opened with: a card changed since
     * then refuses the merge.
     *
     * @param  list<MergeMember>  $members
     * @param  array<string, mixed>  $choices  a member key per field; a list of options per list
     * @param  array<string, string>  $etags  member key => ETag
     * @return array{deleted: int, failed: int, kept: int}
     */
    public function merge(User $user, array $members, string $keeperKey, array $choices, array $etags): array
    {
        $byKey = [];

        foreach ($members as $member) {
            if (($etags[$member->key] ?? null) !== $member->item->etag) {
                throw new ChangedElsewhere;
            }

            $byKey[$member->key] = $member;
        }

        $keeper = $byKey[$keeperKey] ?? null;

        if ($keeper === null || ! $keeper->writable()) {
            throw new InvalidItem('Choose a contact you can change to keep.');
        }

        $defaults = $this->defaults($members, $keeper);
        $pick = function (string $field) use ($choices, $defaults, $byKey): ?MergeMember {
            $chosen = $byKey[(string) ($choices[$field] ?? '')] ?? $byKey[(string) $defaults[$field]] ?? null;

            return $chosen !== null && $this->value($chosen, $field) !== null ? $chosen : null;
        };

        $data = $keeper->fields;
        $name = $pick('name');

        if ($name !== null) {
            $data['display'] = $name->fields['display'];
            $data['given'] = $name->fields['given'];
            $data['family'] = $name->fields['family'];
        }

        foreach (['organization', 'title', 'note'] as $field) {
            $data[$field] = $pick($field)?->fields[$field] ?? $data[$field];
        }

        $birthday = $pick('birthday');

        if ($birthday !== null && $birthday->fields['birthday'] !== null) {
            $data['birthday'] = $birthday->fields['birthday'];
        }

        foreach (self::LISTS as $list) {
            $data[$list] = $this->list($list, $keeper, $byKey, $choices[$list] ?? null);
        }

        $editor = ItemEditor::forCard($keeper->card());
        ContactFields::apply($editor, $data);

        if ($birthday !== null && $birthday !== $keeper && $birthday->fields['birthday'] === null) {
            $this->copyBirthday($editor, $birthday);
        }

        $photo = $pick('photo');

        if ($photo !== null && $photo !== $keeper) {
            $this->copyPhoto($editor, $photo);
        }

        $editor->touch();
        $this->store->update($user, $keeper->item->collection->id, $keeper->item->uri, $editor->serialize(), $keeper->item->etag);

        $copies = [];
        $kept = 0;

        foreach ($members as $member) {
            if ($member === $keeper) {
                continue;
            }

            if ($member->writable()) {
                $copies[$member->item->collection->id][] = ['uri' => $member->item->uri, 'etag' => $member->item->etag];
            } else {
                $kept++;
            }
        }

        ksort($copies);
        $deleted = 0;
        $failed = 0;

        foreach ($copies as $bookId => $items) {
            try {
                $this->store->deleteMany($user, $bookId, $items);
                $deleted += count($items);
            } catch (PortalException) {
                $failed += count($items);
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed, 'kept' => $kept];
    }

    /**
     * A field's value on one card: what makes two values the same, and how
     * the form shows it. Null when the card has none.
     *
     * @return array{same: string, label: string}|null
     */
    private function value(MergeMember $member, string $field): ?array
    {
        $fields = $member->fields;

        switch ($field) {
            case 'name':
                $same = trim($fields['display'])."\0".trim($fields['given'])."\0".trim($fields['family']);

                return $same === "\0\0" ? null : ['same' => $same, 'label' => $member->name()];
            case 'birthday':
                $value = (string) ($fields['birthday'] ?? $fields['birthday_text'] ?? '');

                return $value === '' ? null : ['same' => $value, 'label' => $value];
            case 'photo':
                $bytes = ContactFields::photoBytes($member->card());

                return $bytes === null ? null : ['same' => sha1($bytes), 'label' => __('Photo of :contact', ['contact' => $member->label()])];
            default:
                $value = trim((string) $fields[$field]);

                return $value === '' ? null : ['same' => $value, 'label' => Str::limit(str_replace("\n", ' ', $value), 80)];
        }
    }

    /**
     * The kept card's entries that stay ticked, in their order, then the
     * ticked entries of the other cards; each value once. No choice keeps
     * every value.
     *
     * @param  array<string, MergeMember>  $byKey
     * @return list<array<string, mixed>>
     */
    private function list(string $list, MergeMember $keeper, array $byKey, mixed $chosen): array
    {
        $picked = [];

        foreach ($byKey as $member) {
            foreach ($member->fields[$list] as $position => $entry) {
                if (! is_array($chosen) || in_array($member->key.'-'.$position, $chosen, true)) {
                    $picked[] = $entry;
                }
            }
        }

        $wanted = array_flip(array_map(static fn (array $entry): string => self::same($list, $entry), $picked));
        $result = [];
        $seen = [];

        foreach ([...$keeper->fields[$list], ...$picked] as $position => $entry) {
            $same = self::same($list, $entry);

            if ($same === '' || isset($seen[$same]) || ! isset($wanted[$same])) {
                continue;
            }

            $seen[$same] = true;

            if ($position >= count($keeper->fields[$list])) {
                unset($entry['index']);
            }

            $result[] = $entry;
        }

        return $result;
    }

    /**
     * A birthday without a year, as the other card stores it.
     */
    private function copyBirthday(ItemEditor $editor, MergeMember $from): void
    {
        $bday = $from->card()->BDAY ?? null;

        if ($bday instanceof Property) {
            $editor->set('BDAY', $bday->getValue(), self::parameters($bday));
        }
    }

    /**
     * The other card's embedded photo, in the kept card's version.
     */
    private function copyPhoto(ItemEditor $editor, MergeMember $from): void
    {
        $bytes = ContactFields::photoBytes($from->card());

        if ($bytes === null) {
            return;
        }

        $type = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $card = $editor->component();

        if (str_starts_with((string) ($card->VERSION ?? '3.0'), '3')) {
            $subtype = strtoupper(str_contains($type, '/') ? substr($type, strpos($type, '/') + 1) : 'JPEG');
            $editor->set('PHOTO', $bytes, ['ENCODING' => 'b', 'TYPE' => $subtype]);
        } else {
            $editor->set('PHOTO', 'data:'.$type.';base64,'.base64_encode($bytes));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function parameters(Property $property): array
    {
        $parameters = [];

        foreach ($property->parameters() as $parameter) {
            if ($parameter instanceof Parameter && $parameter->name !== null) {
                $parameters[$parameter->name] = $parameter->getParts();
            }
        }

        return $parameters;
    }

    /**
     * What makes two entries of a list the same value.
     *
     * @param  array<string, mixed>  $entry
     */
    private static function same(string $list, array $entry): string
    {
        $value = trim((string) ($entry['value'] ?? ''));

        return match ($list) {
            'emails' => ContactDuplicates::email($value),
            'phones' => ContactDuplicates::phone($value) !== '' ? ContactDuplicates::phone($value) : mb_strtolower($value),
            default => trim(mb_strtolower(implode("\0", array_map(static fn (string $key): string => trim((string) ($entry[$key] ?? '')), ['street', 'city', 'region', 'postal_code', 'country']))), "\0"),
        };
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function entryLabel(string $list, array $entry): string
    {
        if ($list !== 'addresses') {
            return (string) $entry['value'];
        }

        $parts = array_filter(array_map(static fn (string $key): string => trim((string) ($entry[$key] ?? '')), ['street', 'city', 'region', 'postal_code', 'country']), static fn (string $part): bool => $part !== '');

        return str_replace("\n", ', ', implode(', ', $parts));
    }
}
