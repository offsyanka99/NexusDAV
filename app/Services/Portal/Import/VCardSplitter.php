<?php

namespace App\Services\Portal\Import;

use App\Services\Portal\Exceptions\InvalidItem;
use Generator;

/**
 * Splits a vCard stream into cards, one at a time, as they are in the file
 * (PR 63). The card is not parsed here: the store checks it like a client
 * upload, so a broken card is refused on its own and the next one is still
 * read (sabre's splitter stops at the first parse error).
 */
final class VCardSplitter
{
    public int $cards = 0;

    /**
     * @param  resource  $stream
     * @return Generator<int, array{data: string, position: int, label: ?string}>
     */
    public static function cards($stream, ?self $counter = null): Generator
    {
        $depth = 0;
        $card = '';
        $label = null;
        $position = 0;

        foreach (ContentLines::read($stream) as $line) {
            $value = strtoupper(trim($line['value']));

            if ($line['name'] === 'BEGIN' && $value === 'VCARD') {
                if ($depth === 0) {
                    $card = '';
                    $label = null;
                }

                $depth++;
            }

            if ($depth === 0) {
                continue;
            }

            $card .= $line['raw'];

            if (strlen($card) > ContentLines::MAX_ITEM_BYTES) {
                throw new InvalidItem(ContentLines::ITEM_TOO_LARGE);
            }

            if ($depth === 1 && $line['name'] === 'FN' && $label === null) {
                $text = trim(strtr($line['value'], ['\\n' => ' ', '\\,' => ',', '\\;' => ';', '\\\\' => '\\']));
                $label = $text === '' ? null : mb_substr($text, 0, 100);
            }

            if ($line['name'] === 'END' && $value === 'VCARD' && --$depth === 0) {
                $position++;

                if ($counter !== null) {
                    $counter->cards = $position;
                }

                yield ['data' => $card, 'position' => $position, 'label' => $label];
            }
        }
    }
}
