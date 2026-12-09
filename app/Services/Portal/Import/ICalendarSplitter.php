<?php

namespace App\Services\Portal\Import;

use App\Services\Portal\Exceptions\InvalidItem;
use Generator;
use RuntimeException;

/**
 * Splits an iCalendar stream into calendar objects, one per UID, without
 * holding the file in memory (PR 63). The first pass reads the stream line
 * by line: it keeps the VTIMEZONE components and appends each event, task
 * or note to a spool file of its UID in a temporary folder, so a recurring
 * event and its exceptions become one object wherever they are in the file.
 * The second pass reads the spool files in the order their UIDs first came
 * and builds each object with the time zones it uses.
 *
 * A component without a UID is not given one: it is reported as refused.
 * sabre's own splitter is not used: it reads the whole file and gives such
 * a component a new UID.
 */
final class ICalendarSplitter
{
    private const ITEMS = ['VEVENT', 'VTODO', 'VJOURNAL'];

    /**
     * @var array<string, string> VTIMEZONE text by TZID
     */
    private array $zones = [];

    private string $prodid = '-//NexusDAV//Import//EN';

    private string $folder;

    /**
     * Components that could not be an item: no UID, or a kind no calendar
     * holds. Each with its position in the file.
     *
     * @var list<array{position: int, label: ?string, reason: string}>
     */
    public array $refused = [];

    public int $components = 0;

    private bool $spooled = false;

    public bool $calendar = false;

    /**
     * @param  resource  $stream
     */
    public function __construct(private $stream)
    {
        $this->folder = sys_get_temp_dir().'/nexusdav-import-'.bin2hex(random_bytes(8));

        if (! @mkdir($this->folder, 0700)) {
            throw new RuntimeException('Could not create a folder for an import.');
        }
    }

    public function __destruct()
    {
        $this->cleanUp();
    }

    /**
     * The objects, one per UID, in the order their UIDs first came: the
     * object's text, its kinds of component, its position (the number of its
     * first component in the file) and a label (its summary).
     *
     * @return Generator<int, array{data: string, kinds: list<string>, position: int, label: ?string}>
     */
    /**
     * Reads the whole file into the work folder, once. After it, $calendar
     * says whether the file is an iCalendar file, before any object is
     * written (review, issue 2).
     */
    public function read(): void
    {
        if (! $this->spooled) {
            $this->spool();
            $this->spooled = true;
        }
    }

    public function objects(): Generator
    {
        $this->read();
        $order = fopen($this->folder.'/order', 'rb');

        if ($order === false) {
            return;
        }

        try {
            while (($line = fgets($order)) !== false) {
                [$hash, $position] = explode("\t", rtrim($line, "\n")) + ['', '0'];
                $body = (string) file_get_contents($this->path($hash));
                $unfolded = str_replace(["\r\n ", "\r\n\t"], '', $body);
                preg_match_all('/^BEGIN:(VEVENT|VTODO|VJOURNAL)\r?$/mi', $unfolded, $kinds);
                $label = preg_match('/^SUMMARY(?:;[^:\r\n]*)?:([^\r\n]*)/mi', $unfolded, $match) === 1 ? self::text($match[1]) : null;

                yield [
                    'data' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:".$this->prodid."\r\n".$this->zonesFor($unfolded).$body."END:VCALENDAR\r\n",
                    'kinds' => array_values(array_unique(array_map('strtoupper', $kinds[1]))),
                    'position' => (int) $position,
                    'label' => $label,
                ];

                @unlink($this->path($hash));
            }
        } finally {
            fclose($order);
        }
    }

    public function cleanUp(): void
    {
        if (! is_dir($this->folder)) {
            return;
        }

        foreach (glob($this->folder.'/*/*') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob($this->folder.'/*') ?: [] as $entry) {
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }

        @rmdir($this->folder);
    }

    private function spool(): void
    {
        $order = fopen($this->folder.'/order', 'wb');
        $stack = [];
        $component = null;

        if ($order === false) {
            throw new RuntimeException('Could not write an import.');
        }

        try {
            foreach (ContentLines::read($this->stream) as $line) {
                $value = strtoupper(trim($line['value']));

                if ($line['name'] === 'BEGIN') {
                    $stack[] = $value;

                    if (count($stack) === 1 && $value === 'VCALENDAR') {
                        $this->calendar = true;
                    }

                    if (count($stack) === 2) {
                        $component = ['name' => $value, 'raw' => '', 'uid' => null, 'summary' => null, 'tzid' => null];
                    }
                }

                if ($component !== null) {
                    $component['raw'] .= $line['raw'];

                    if (strlen($component['raw']) > ContentLines::MAX_ITEM_BYTES) {
                        throw new InvalidItem(ContentLines::ITEM_TOO_LARGE);
                    }

                    if (count($stack) === 2) {
                        match ($line['name']) {
                            'UID' => $component['uid'] ??= trim($line['value']),
                            'SUMMARY' => $component['summary'] ??= trim($line['value']),
                            'TZID' => $component['tzid'] ??= trim($line['value']),
                            default => null,
                        };
                    }
                } elseif (count($stack) === 1 && $line['name'] === 'PRODID' && trim($line['value']) !== '') {
                    $this->prodid = trim($line['value']);
                }

                if ($line['name'] === 'END' && $stack !== []) {
                    if (count($stack) === 2 && $component !== null) {
                        $this->keep($component, $order);
                        $component = null;
                    }

                    array_pop($stack);
                }
            }
        } finally {
            fclose($order);
        }
    }

    /**
     * @param  array{name: string, raw: string, uid: ?string, summary: ?string, tzid: ?string}  $component
     * @param  resource  $order
     */
    private function keep(array $component, $order): void
    {
        if ($component['name'] === 'VTIMEZONE') {
            if ($component['tzid'] !== null && $component['tzid'] !== '') {
                $this->zones[$component['tzid']] ??= $component['raw'];
            }

            return;
        }

        if (! in_array($component['name'], self::ITEMS, true)) {
            return;
        }

        $position = ++$this->components;
        $label = $component['summary'] === null ? null : self::text($component['summary']);

        if ($component['uid'] === null || $component['uid'] === '') {
            $this->refused[] = ['position' => $position, 'label' => $label, 'reason' => 'The item has no UID.'];

            return;
        }

        $hash = sha1($component['uid']);
        $path = $this->path($hash);

        if (! is_file($path)) {
            @mkdir(dirname($path), 0700);
            fwrite($order, $hash."\t".$position."\n");
        } elseif ((int) filesize($path) + strlen($component['raw']) > ContentLines::MAX_ITEM_BYTES) {
            throw new InvalidItem(ContentLines::ITEM_TOO_LARGE);
        }

        if (@file_put_contents($path, $component['raw'], FILE_APPEND) === false) {
            throw new RuntimeException('Could not write an import.');
        }
    }

    /**
     * The VTIMEZONE components the object's times name, each once.
     */
    private function zonesFor(string $unfolded): string
    {
        if ($this->zones === [] || preg_match_all('/;TZID=("[^"]*"|[^;:\r\n]*)/i', $unfolded, $matches) === 0) {
            return '';
        }

        $text = '';

        foreach (array_unique($matches[1]) as $tzid) {
            $text .= $this->zones[trim($tzid, '"')] ?? '';
        }

        return $text;
    }

    /**
     * A TEXT value as shown: unescaped, at most 100 characters; null when
     * empty.
     */
    private static function text(string $value): ?string
    {
        $text = trim(strtr($value, ['\\n' => ' ', '\\N' => ' ', '\\,' => ',', '\\;' => ';', '\\\\' => '\\']));

        return $text === '' ? null : mb_substr($text, 0, 100);
    }

    private function path(string $hash): string
    {
        return $this->folder.'/'.substr($hash, 0, 2).'/'.$hash;
    }
}
