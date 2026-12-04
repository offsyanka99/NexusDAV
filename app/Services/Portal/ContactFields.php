<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use finfo;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Document;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;
use Sabre\VObject\Property\Binary;

/**
 * The fields of the portal's contact form (PR 59) on a vCard: names,
 * organisation and title, emails, phones and postal addresses with a type,
 * birthday and note. Writing changes only what the form changed and keeps
 * every other property (Decision 13): custom fields, and an email, phone or
 * address that was not changed keep their own parameters and group. A photo
 * is replaced or removed only when the form says so (PR 80); otherwise it
 * stays byte for byte. The card keeps its version; a new card is vCard 3.0.
 */
final class ContactFields
{
    public const EMAIL_TYPES = ['home', 'work', 'other'];

    public const PHONE_TYPES = ['cell', 'home', 'work', 'fax', 'other'];

    public const ADDRESS_TYPES = ['home', 'work', 'other'];

    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const PHOTO_BYTES = 6 * 1024 * 1024;

    /**
     * The form's values. A birthday without a year (vCard 4.0 "--MMDD") has
     * no date here; birthday_text shows it.
     *
     * Each email, phone and address also carries its position in the stored
     * card (index), which the form sends back so that a changed entry can keep
     * the parts and parameters the form does not show.
     *
     * @return array{display: string, given: string, family: string, organization: string, title: string, emails: list<array{value: string, type: string, index: int}>, phones: list<array{value: string, type: string, index: int}>, addresses: list<array{type: string, street: string, city: string, region: string, postal_code: string, country: string, index: int}>, birthday: ?string, birthday_text: ?string, note: string}
     */
    public static function read(VCard $card): array
    {
        $n = self::parts($card->N ?? null, 5);
        $birthday = self::birthday($card->BDAY ?? null);

        return [
            'display' => isset($card->FN) ? trim((string) $card->FN) : '',
            'given' => $n[1],
            'family' => $n[0],
            'organization' => self::parts($card->ORG ?? null, 1)[0],
            'title' => isset($card->TITLE) ? trim((string) $card->TITLE) : '',
            'emails' => self::indexed($card, 'EMAIL'),
            'phones' => self::indexed($card, 'TEL'),
            'addresses' => self::indexed($card, 'ADR'),
            'birthday' => $birthday,
            'birthday_text' => $birthday === null && isset($card->BDAY) ? (string) $card->BDAY : null,
            'note' => isset($card->NOTE) ? rtrim((string) $card->NOTE) : '',
        ];
    }

    /**
     * A new vCard 3.0 from the form. The store gives it its UID.
     *
     * @param  array<string, mixed>  $data
     */
    public static function create(array $data): VCard
    {
        $card = new VCard(['VERSION' => '3.0', 'PRODID' => '-//NexusDAV//User portal//EN']);
        $editor = ItemEditor::forCard($card);
        self::apply($editor, $data);
        $editor->touch();

        return $card;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function apply(ItemEditor $editor, array $data): void
    {
        $card = $editor->component();

        if (! $card instanceof VCard) {
            throw new InvalidItem('This collection can only support vcard objects.');
        }

        $old = self::read($card);
        $given = self::text($data['given'] ?? null);
        $family = self::text($data['family'] ?? null);
        $organization = self::text($data['organization'] ?? null);
        $emails = self::clean($data['emails'] ?? [], ['value'], self::EMAIL_TYPES);
        $display = self::displayName(self::text($data['display'] ?? null), $given, $family, $organization, $emails[0]['value'] ?? '');

        if ($display !== $old['display']) {
            $editor->set('FN', $display);
        }

        // N is required in vCard 3.0; prefix, middle names and suffix are kept.
        if ($given !== $old['given'] || $family !== $old['family'] || (! isset($card->N) && self::isV3($card))) {
            $n = self::parts($card->N ?? null, 5);
            [$n[0], $n[1]] = [$family, $given];
            $editor->set('N', $n);
        }

        if ($organization !== $old['organization']) {
            $org = self::parts($card->ORG ?? null, 1);
            $org[0] = $organization;
            $editor->set('ORG', implode('', $org) === '' ? null : (count($org) === 1 ? $organization : $org));
        }

        foreach (['title' => 'TITLE', 'note' => 'NOTE'] as $field => $name) {
            $value = $field === 'note' ? rtrim((string) ($data[$field] ?? '')) : self::text($data[$field] ?? null);

            if ($value !== $old[$field]) {
                $editor->set($name, $value);
            }
        }

        $birthday = is_string($data['birthday'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}/', $data['birthday']) === 1 ? substr($data['birthday'], 0, 10) : null;

        if ($birthday !== $old['birthday'] && ($birthday !== null || $old['birthday'] !== null)) {
            $editor->set('BDAY', $birthday === null ? null : (self::isV3($card) ? $birthday : str_replace('-', '', $birthday)));
        }

        self::sync($card, 'EMAIL', $emails);
        self::sync($card, 'TEL', self::clean($data['phones'] ?? [], ['value'], self::PHONE_TYPES));
        self::sync($card, 'ADR', self::clean($data['addresses'] ?? [], ['street', 'city', 'region', 'postal_code', 'country'], self::ADDRESS_TYPES));
        self::photoChange($editor, $card, $data);
    }

    /**
     * Writes the portal's JPEG in the card's own version, or removes PHOTO.
     * Neither key: the stored photo is left as it is, including one a client
     * uploaded. A vCard 4.0 photo is a data URI, so the comma in "base64,"
     * stays unescaped (ItemEditor). A vCard 3.0 photo is binary.
     *
     * @param  array<string, mixed>  $data
     */
    private static function photoChange(ItemEditor $editor, VCard $card, array $data): void
    {
        $jpeg = $data['photo_jpeg'] ?? null;

        if (is_string($jpeg) && $jpeg !== '') {
            if (self::isV3($card)) {
                $editor->set('PHOTO', $jpeg, ['ENCODING' => 'b', 'TYPE' => 'JPEG']);
            } else {
                $editor->set('PHOTO', 'data:image/jpeg;base64,'.base64_encode($jpeg));
            }

            return;
        }

        if (filter_var($data['remove_photo'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $editor->remove('PHOTO');
        }
    }

    /**
     * The contact's own photo as a data URI for an <img>: an embedded JPEG,
     * PNG, GIF or WebP only. A photo on a remote address is not fetched.
     */
    /**
     * The embedded photo's bytes, or null when PHOTO is absent or is a remote
     * address. The bytes are not checked; ContactPhoto decides what can be shown.
     */
    public static function photoBytes(VCard $card): ?string
    {
        $photo = $card->PHOTO ?? null;

        if (! $photo instanceof Property) {
            return null;
        }

        if ($photo instanceof Binary) {
            $bytes = (string) $photo->getValue();
        } elseif (preg_match('/^data:[^,]*?(;base64)?,(.*)$/is', (string) $photo->getValue(), $match) === 1) {
            $bytes = $match[1] !== '' ? (string) base64_decode($match[2], true) : rawurldecode($match[2]);
        } else {
            return null;
        }

        return $bytes === '' ? null : $bytes;
    }

    public static function photo(VCard $card): ?string
    {
        $bytes = self::photoBytes($card);

        if ($bytes === null || strlen($bytes) > self::PHOTO_BYTES) {
            return null;
        }

        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return in_array($type, self::PHOTO_TYPES, true) ? 'data:'.$type.';base64,'.base64_encode($bytes) : null;
    }

    /**
     * The name a contact is shown with: the display name, else given and
     * family name, else the organisation, else the first email.
     */
    public static function displayName(string $display, string $given, string $family, string $organization, string $email): string
    {
        foreach ([$display, trim($given.' '.$family), $organization, $email] as $name) {
            if ($name !== '') {
                return $name;
            }
        }

        throw new InvalidItem('Give the contact a name, an organisation or an email.');
    }

    /**
     * Rewrites one kind of property (EMAIL, TEL, ADR) to the form's list. An
     * entry that is unchanged keeps its stored property. A changed entry that
     * names its stored position (index) is that property with the form's
     * values: the parts and parameters the form does not show stay, and a
     * changed type drops the Apple label. A removed entry takes its grouped
     * labels (item1.X-ABLabel) with it. Nothing is written when the list did
     * not change.
     *
     * @param  list<array<string, mixed>>  $wanted
     */
    private static function sync(VCard $card, string $name, array $wanted): void
    {
        $stored = self::entries($card, $name);
        $indexes = array_column($wanted, 'index');
        $wanted = array_map(static fn (array $entry): array => array_diff_key($entry, ['index' => true]), $wanted);

        if (array_column($stored, 'entry') === $wanted) {
            return;
        }

        $used = [];
        $keep = [];

        foreach ($wanted as $position => $entry) {
            foreach ($stored as $i => $candidate) {
                if (! isset($used[$i]) && $candidate['entry'] === $entry) {
                    $used[$i] = true;
                    $keep[$position] = $candidate['property'];

                    break;
                }
            }
        }

        foreach ($wanted as $position => $entry) {
            if (isset($keep[$position])) {
                continue;
            }

            $index = $indexes[$position] ?? null;

            if (is_int($index) && isset($stored[$index]) && ! isset($used[$index])) {
                $used[$index] = true;
                $keep[$position] = self::changed($card, $name, $stored[$index], $entry);
            } else {
                $keep[$position] = self::property($card, $name, $entry);
            }
        }

        ksort($keep);

        foreach ($stored as $i => $candidate) {
            $group = $candidate['property']->group;

            if (! isset($used[$i]) && is_string($group) && $group !== '') {
                foreach ($card->children() as $child) {
                    if ($child instanceof Property && $child->group === $group && $child->name !== $name) {
                        $card->remove($child);
                    }
                }
            }
        }

        $card->remove($name);

        foreach ($keep as $property) {
            $card->add($property);
        }
    }

    /**
     * A stored property with the form's values: a copy, so the form's part is
     * written and the rest (PO box and extended address, PREF and other
     * parameters, the group) is as stored. A changed type replaces the type
     * and drops the group's Apple label, which no longer fits.
     *
     * @param  array{entry: array<string, string>, property: Property}  $stored
     * @param  array<string, string>  $entry
     */
    private static function changed(VCard $card, string $name, array $stored, array $entry): Property
    {
        $property = clone $stored['property'];

        if ($name === 'ADR') {
            $parts = self::parts($property, 7);
            array_splice($parts, 2, 5, [$entry['street'], $entry['city'], $entry['region'], $entry['postal_code'], $entry['country']]);
            $property->setParts($parts);
        } else {
            $current = (string) $property->getValue();
            $property->setValue($name === 'TEL' && stripos($current, 'tel:') === 0 ? 'tel:'.$entry['value'] : $entry['value']);
        }

        if ($entry['type'] !== $stored['entry']['type']) {
            $kept = array_values(array_filter(self::types($property), static fn (string $type): bool => ! in_array($type, [...self::EMAIL_TYPES, ...self::PHONE_TYPES, ...self::ADDRESS_TYPES, 'mobile', 'iphone'], true)));

            if ($entry['type'] !== 'other') {
                $kept[] = $entry['type'];
            }

            unset($property['TYPE']);

            if ($kept !== []) {
                $property['TYPE'] = self::isV3($card) ? array_map('strtoupper', $kept) : $kept;
            }

            $group = $property->group;

            if (is_string($group) && $group !== '') {
                foreach ($card->children() as $child) {
                    if ($child instanceof Property && $child->group === $group && $child->name === 'X-ABLABEL') {
                        $card->remove($child);
                    }
                }
            }
        }

        return $property;
    }

    /**
     * @param  array<string, string>  $entry
     */
    private static function property(VCard $card, string $name, array $entry): Property
    {
        $parameters = [];

        if ($entry['type'] !== 'other') {
            $parameters['TYPE'] = self::isV3($card) ? strtoupper($entry['type']) : $entry['type'];
        }

        $value = $name === 'ADR'
            ? ['', '', $entry['street'], $entry['city'], $entry['region'], $entry['postal_code'], $entry['country']]
            : $entry['value'];

        return $card->createProperty($name, $value, $parameters);
    }

    /**
     * The stored entries for the form, each with its position.
     *
     * @return list<array<string, mixed>>
     */
    private static function indexed(VCard $card, string $name): array
    {
        $rows = [];

        foreach (self::entries($card, $name) as $i => $stored) {
            $rows[] = [...$stored['entry'], 'index' => $i];
        }

        return $rows;
    }

    /**
     * The stored emails, phones or addresses as form entries, each with its
     * property.
     *
     * @return list<array{entry: array<string, string>, property: Property}>
     */
    private static function entries(VCard $card, string $name): array
    {
        $entries = [];

        foreach ($card->select($name) as $property) {
            if (! $property instanceof Property) {
                continue;
            }

            $types = self::types($property);

            $entry = match ($name) {
                'EMAIL' => ['value' => trim((string) $property->getValue()), 'type' => self::firstType($types, ['work', 'home'])],
                'TEL' => [
                    'value' => trim((string) preg_replace('/^tel:/i', '', (string) $property->getValue())),
                    'type' => in_array('mobile', $types, true) || in_array('iphone', $types, true) ? 'cell' : self::firstType($types, ['fax', 'cell', 'work', 'home']),
                ],
                default => self::address($property, self::firstType($types, ['work', 'home'])),
            };

            $entries[] = ['entry' => $entry, 'property' => $property];
        }

        return $entries;
    }

    /**
     * @return array{type: string, street: string, city: string, region: string, postal_code: string, country: string}
     */
    private static function address(Property $property, string $type): array
    {
        $parts = self::parts($property, 7);

        return ['type' => $type, 'street' => $parts[2], 'city' => $parts[3], 'region' => $parts[4], 'postal_code' => $parts[5], 'country' => $parts[6]];
    }

    /**
     * The form's list: trimmed, empty entries dropped, unknown types as
     * "other", each with the stored position it names (or null).
     *
     * @param  list<string>  $fields
     * @param  list<string>  $types
     * @return list<array<string, int|string|null>>
     */
    private static function clean(mixed $rows, array $fields, array $types): array
    {
        $clean = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = in_array($row['type'] ?? null, $types, true) ? (string) $row['type'] : 'other';
            $entry = $fields === ['value'] ? [] : ['type' => $type];

            foreach ($fields as $field) {
                $entry[$field] = self::text($row[$field] ?? null);
            }

            if (implode('', array_diff_key($entry, ['type' => true])) === '') {
                continue;
            }

            $entry = $fields === ['value'] ? [...$entry, 'type' => $type] : $entry;
            $index = $row['index'] ?? null;
            $entry['index'] = is_int($index) || (is_string($index) && ctype_digit($index)) ? (int) $index : null;
            $clean[] = $entry;
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    private static function types(Property $property): array
    {
        $types = [];
        $parameter = $property['TYPE'];

        if ($parameter instanceof Parameter) {
            foreach ($parameter->getParts() as $part) {
                foreach (explode(',', (string) $part) as $type) {
                    $types[] = strtolower(trim($type));
                }
            }
        }

        return $types;
    }

    /**
     * @param  list<string>  $types
     * @param  list<string>  $order
     */
    private static function firstType(array $types, array $order): string
    {
        foreach ($order as $type) {
            if (in_array($type, $types, true)) {
                return $type;
            }
        }

        return 'other';
    }

    /**
     * The parts of a structured value (N, ORG, ADR), padded to a length.
     *
     * @return list<string>
     */
    private static function parts(mixed $property, int $length): array
    {
        $parts = $property instanceof Property ? array_map(static fn (mixed $part): string => trim((string) $part), $property->getParts()) : [];

        return array_pad(array_values($parts), $length, '');
    }

    /**
     * A birthday with a year as "Y-m-d"; null without one, or when it is
     * not a date.
     */
    private static function birthday(mixed $property): ?string
    {
        if (! $property instanceof Property) {
            return null;
        }

        $value = (string) $property->getValue();

        if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', $value, $match) !== 1 || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        return $match[1].'-'.$match[2].'-'.$match[3];
    }

    private static function isV3(VCard $card): bool
    {
        return $card->getDocumentType() !== Document::VCARD40;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
