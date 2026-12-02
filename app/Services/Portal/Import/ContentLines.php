<?php

namespace App\Services\Portal\Import;

use Generator;

/**
 * The content lines of an iCalendar or vCard stream, read one physical line
 * at a time: each logical line (a line with its folded continuations) with
 * its name in upper case and its text as it was, folding kept, with CRLF
 * endings. A UTF-8 BOM before the first line is dropped.
 */
final class ContentLines
{
    /**
     * @param  resource  $stream
     * @return Generator<int, array{name: string, head: string, value: string, raw: string}>
     */
    public static function read($stream): Generator
    {
        $current = null;
        $first = true;

        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\r\n");

            if ($first) {
                $line = (string) preg_replace('/^\xEF\xBB\xBF/', '', $line);
                $first = false;
            }

            if ($current !== null && ($line !== '' && ($line[0] === ' ' || $line[0] === "\t"))) {
                $current['unfolded'] .= substr($line, 1);
                $current['raw'] .= "\r\n".$line;

                continue;
            }

            if ($current !== null) {
                yield self::finish($current);
            }

            $current = $line === '' ? null : ['unfolded' => $line, 'raw' => $line];
        }

        if ($current !== null) {
            yield self::finish($current);
        }
    }

    /**
     * @param  array{unfolded: string, raw: string}  $line
     * @return array{name: string, head: string, value: string, raw: string}
     */
    private static function finish(array $line): array
    {
        $colon = self::colon($line['unfolded']);
        $head = $colon === null ? $line['unfolded'] : substr($line['unfolded'], 0, $colon);
        $name = strtoupper(trim(explode(';', $head, 2)[0]));

        // A group ("item1.EMAIL") is not part of the name.
        if (str_contains($name, '.')) {
            $name = substr($name, (int) strrpos($name, '.') + 1);
        }

        return [
            'name' => $name,
            'head' => $head,
            'value' => $colon === null ? '' : substr($line['unfolded'], $colon + 1),
            'raw' => $line['raw']."\r\n",
        ];
    }

    /**
     * The colon that ends the name and parameters; one inside a quoted
     * parameter value does not count.
     */
    private static function colon(string $line): ?int
    {
        $quoted = false;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            if ($line[$i] === '"') {
                $quoted = ! $quoted;
            } elseif ($line[$i] === ':' && ! $quoted) {
                return $i;
            }
        }

        return null;
    }
}
