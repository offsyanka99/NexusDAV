<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Document;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;
use Sabre\VObject\Property\Binary;

/**
 * Files attached to an event, task or note (ATTACH, RFC 5545) or to a
 * contact (X-NEXUSDAV-ATTACHMENT: vCard has no attachment property). The
 * portal embeds a file in the item, base64 encoded, so every client that
 * syncs the item has it; an attachment given as an address (ATTACH with a
 * URI) is listed and kept as it is. An attachment's key comes from its file
 * name and content: the form keeps or drops attachments by key, and the
 * download names one.
 */
final class ItemAttachments
{
    public const FILE_BYTES = 5 * 1024 * 1024;

    // Base64 makes the item a third larger: 10 MB keeps it under the
    // import limit (ContentLines::MAX_ITEM_BYTES), so an export imports back.
    public const TOTAL_BYTES = 10 * 1024 * 1024;

    public const MAX_COUNT = 20;

    public const CARD_PROPERTY = 'X-NEXUSDAV-ATTACHMENT';

    private const NAME_LENGTH = 255;

    private const NAME_PARAMETERS = ['FILENAME', 'X-FILENAME', 'X-APPLE-FILENAME', 'X-LABEL', 'LABEL'];

    /**
     * The component's attachments, in order. 'size' is null and 'link' set
     * for an attachment given as an address; both are null for an embedded
     * value that cannot be decoded.
     *
     * @return list<array{key: string, name: string, type: string, size: ?int, link: ?string}>
     */
    public static function read(Component $component): array
    {
        return array_map(static fn (array $entry): array => [
            'key' => $entry['key'],
            'name' => $entry['name'],
            'type' => $entry['type'],
            'size' => $entry['bytes'] === null ? null : strlen($entry['bytes']),
            'link' => $entry['link'],
        ], self::entries($component));
    }

    /**
     * The embedded attachment with the key, from any event, task or note of
     * the calendar object (an occurrence can have its own), or from the card.
     *
     * @return array{name: string, type: string, bytes: string}|null
     */
    public static function find(Document $document, string $key): ?array
    {
        $components = $document instanceof VCalendar
            ? array_filter($document->getComponents(), static fn (Component $component): bool => in_array($component->name, ['VEVENT', 'VTODO', 'VJOURNAL'], true))
            : [$document];

        foreach ($components as $component) {
            foreach (self::entries($component) as $entry) {
                if ($entry['key'] === $key && $entry['bytes'] !== null) {
                    return ['name' => $entry['name'], 'type' => $entry['type'], 'bytes' => $entry['bytes']];
                }
            }
        }

        return null;
    }

    /**
     * Applies the form: 'attachments' holds the attachments it showed, keyed
     * by key, with 'removed' set on those to drop (a form without the key
     * leaves them all); $added are new files. Only adding is refused over
     * the limits, so an item another app filled up can still be edited.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{name: string, type: string, bytes: string}>  $added
     */
    public static function apply(ItemEditor $editor, array $data, array $added = []): void
    {
        $component = $editor->component();

        if (is_array($data['attachments'] ?? null)) {
            $drop = [];

            foreach ($data['attachments'] as $key => $shown) {
                if (is_array($shown) && filter_var($shown['removed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $drop[(string) $key] = true;
                }
            }

            foreach (self::entries($component) as $entry) {
                if (isset($drop[$entry['key']])) {
                    $component->remove($entry['property']);
                }
            }
        }

        if ($added === []) {
            return;
        }

        foreach ($added as $file) {
            self::add($component, $file['name'], $file['type'], $file['bytes']);
        }

        $entries = self::entries($component);

        if (count($entries) > self::MAX_COUNT) {
            throw new InvalidItem('An item can have at most '.self::MAX_COUNT.' attachments.');
        }

        $total = array_sum(array_map(static fn (array $entry): int => strlen($entry['bytes'] ?? ''), $entries));

        if ($total > self::TOTAL_BYTES) {
            throw new InvalidItem('The attachments of an item can be at most '.(self::TOTAL_BYTES / 1048576).' MB together.');
        }
    }

    /**
     * A file name to store and to offer on download: no path, no control
     * characters, at most 255 characters.
     */
    public static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($name, 'UTF-8'));
        $parts = preg_split('~[/\\\\]~', $name) ?: [''];

        return mb_substr(trim((string) end($parts)), 0, self::NAME_LENGTH);
    }

    private static function add(Component $component, string $name, string $type, string $bytes): void
    {
        if (strlen($bytes) > self::FILE_BYTES) {
            throw new InvalidItem('An attachment can be at most '.(self::FILE_BYTES / 1048576).' MB.');
        }

        $name = self::cleanName($name);
        $type = self::mediaType($type) ?? 'application/octet-stream';
        $named = $name === '' ? [] : ['FILENAME' => $name];

        if (! $component instanceof VCard) {
            $component->add('ATTACH', $bytes, ['VALUE' => 'BINARY', 'ENCODING' => 'BASE64', 'FMTTYPE' => $type, ...$named]);

            return;
        }

        if ($component->getDocumentType() === Document::VCARD40) {
            $component->add(self::CARD_PROPERTY, 'data:'.$type.';base64,'.base64_encode($bytes), ['VALUE' => 'URI', ...$named]);

            return;
        }

        $component->add(self::CARD_PROPERTY, $bytes, ['VALUE' => 'BINARY', 'ENCODING' => 'b', 'MEDIATYPE' => $type, ...$named]);
    }

    /**
     * @return list<array{key: string, name: string, type: string, bytes: ?string, link: ?string, property: Property}>
     */
    private static function entries(Component $component): array
    {
        $entries = [];
        $seen = [];

        foreach ($component->select($component instanceof VCard ? self::CARD_PROPERTY : 'ATTACH') as $property) {
            if (! $property instanceof Property) {
                continue;
            }

            [$bytes, $link, $dataType] = self::content($property);
            $stored = self::storedName($property);
            $hash = 'a'.substr(hash('sha256', ($link === null ? 'b' : 'u')."\0".$stored."\0".($bytes ?? $link ?? '')), 0, 24);
            $seen[$hash] = ($seen[$hash] ?? 0) + 1;
            $name = $stored !== '' ? $stored : ($link !== null ? self::linkName($link) : '');

            $entries[] = [
                'key' => $seen[$hash] === 1 ? $hash : $hash.'-'.$seen[$hash],
                'name' => $name !== '' ? $name : 'attachment',
                'type' => self::mediaType(self::parameter($property, 'FMTTYPE') ?? self::parameter($property, 'MEDIATYPE') ?? '') ?? $dataType ?? 'application/octet-stream',
                'bytes' => $bytes,
                'link' => $link,
                'property' => $property,
            ];
        }

        return $entries;
    }

    /**
     * The embedded bytes, or the address, and the media type a data URI names.
     *
     * @return array{?string, ?string, ?string}
     */
    private static function content(Property $property): array
    {
        if ($property instanceof Binary) {
            return [(string) $property->getValue(), null, null];
        }

        $value = (string) $property->getValue();
        $encoding = strtoupper(self::parameter($property, 'ENCODING') ?? '');

        if ($encoding === 'BASE64' || $encoding === 'B') {
            $bytes = base64_decode((string) preg_replace('/\s+/', '', $value), true);

            return [is_string($bytes) ? $bytes : null, null, null];
        }

        if (preg_match('/^data:([^,;]*)((?:;[^,;]*)*?)(;base64)?,(.*)$/is', $value, $match) === 1) {
            $bytes = $match[3] !== '' ? base64_decode((string) preg_replace('/\s+/', '', $match[4]), true) : rawurldecode($match[4]);

            return [is_string($bytes) ? $bytes : null, null, self::mediaType($match[1])];
        }

        return [null, trim($value), null];
    }

    private static function storedName(Property $property): string
    {
        foreach (self::NAME_PARAMETERS as $parameter) {
            $name = self::cleanName(self::parameter($property, $parameter) ?? '');

            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    private static function parameter(Property $property, string $name): ?string
    {
        $parameter = $property->offsetGet($name);

        return $parameter instanceof Parameter ? (string) $parameter->getValue() : null;
    }

    private static function linkName(string $link): string
    {
        $path = parse_url($link, PHP_URL_PATH);

        return is_string($path) ? self::cleanName(rawurldecode(basename($path))) : '';
    }

    private static function mediaType(string $type): ?string
    {
        $type = strtolower(trim($type));

        return preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}$~', $type) === 1 ? $type : null;
    }
}
