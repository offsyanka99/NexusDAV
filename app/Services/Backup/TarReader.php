<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * Reads a gzip-compressed tar archive written by TarWriter, one entry at a
 * time: next() gives the entry, then read() or copyTo() its data. Data not
 * read is skipped by the next call to next().
 */
final class TarReader
{
    private const BLOCK = 512;

    private const CHUNK = 1048576;

    /** @var resource */
    private $handle;

    private int $left = 0;

    private int $padding = 0;

    public function __construct(string $path)
    {
        $handle = is_file($path) ? @gzopen($path, 'rb') : false;

        if ($handle === false) {
            throw new RuntimeException('Could not open the archive.');
        }

        $this->handle = $handle;
    }

    /**
     * The next entry, or null at the end of the archive. The type is "0" for
     * a file and "5" for a directory; other types are given as they are.
     *
     * @return array{name: string, type: string, size: int, mtime: int}|null
     */
    public function next(): ?array
    {
        $this->skip();
        $pax = [];

        while (true) {
            $block = $this->exactly(self::BLOCK, true);

            if ($block === null || $block === str_repeat("\0", self::BLOCK)) {
                $this->drain();

                return null;
            }

            $this->checkSum($block);
            $type = $block[156] === "\0" ? '0' : $block[156];
            $size = isset($pax['size']) && $type !== 'x' ? (int) $pax['size'] : (int) octdec(trim(substr($block, 124, 12), "\0 "));
            $mtime = (int) octdec(trim(substr($block, 136, 12), "\0 "));
            $name = rtrim(substr($block, 0, 100), "\0");
            $prefix = rtrim(substr($block, 345, 155), "\0");

            if ($prefix !== '' && substr($block, 257, 5) === 'ustar') {
                $name = $prefix.'/'.$name;
            }

            $this->left = $size;
            $this->padding = (self::BLOCK - $size % self::BLOCK) % self::BLOCK;

            if ($type === 'x') {
                $pax = $this->paxRecords($this->read(1048576));
                $this->skip();

                continue;
            }

            if ($type === 'g') {
                $this->skip();

                continue;
            }

            return ['name' => $pax['path'] ?? $name, 'type' => $type, 'size' => $size, 'mtime' => $mtime];
        }
    }

    /**
     * The data of the current entry, when it is at most $max bytes.
     */
    public function read(int $max): string
    {
        if ($this->left > $max) {
            throw new RuntimeException('An entry of the archive is larger than expected.');
        }

        $data = $this->left > 0 ? (string) $this->exactly($this->left) : '';
        $this->left = 0;

        return $data;
    }

    /**
     * Writes the data of the current entry to an open file.
     *
     * @param  resource  $target
     */
    public function copyTo($target): void
    {
        while ($this->left > 0) {
            $chunk = (string) $this->exactly(min(self::CHUNK, $this->left));

            if (fwrite($target, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Could not write a file from the archive.');
            }

            $this->left -= strlen($chunk);
        }
    }

    public function close(): void
    {
        @gzclose($this->handle);
    }

    private function skip(): void
    {
        while ($this->left > 0) {
            $this->left -= strlen((string) $this->exactly(min(self::CHUNK, $this->left)));
        }

        if ($this->padding > 0) {
            $this->exactly($this->padding);
            $this->padding = 0;
        }
    }

    /**
     * Reads to the end of the compressed stream, where gzip checks its sum.
     */
    private function drain(): void
    {
        while (true) {
            $chunk = gzread($this->handle, self::CHUNK);

            if ($chunk === false) {
                throw new RuntimeException('The archive could not be read.');
            }

            if ($chunk === '') {
                return;
            }
        }
    }

    private function exactly(int $length, bool $endAllowed = false): ?string
    {
        $data = '';

        while (strlen($data) < $length) {
            $chunk = gzread($this->handle, $length - strlen($data));

            if ($chunk === false) {
                throw new RuntimeException('The archive could not be read.');
            }

            if ($chunk === '') {
                if ($endAllowed && $data === '') {
                    return null;
                }

                throw new RuntimeException('The archive ends too early.');
            }

            $data .= $chunk;
        }

        return $data;
    }

    private function checkSum(string $block): void
    {
        $stored = (int) octdec(trim(substr($block, 148, 8), "\0 "));
        $sum = array_sum(unpack('C*', substr_replace($block, '        ', 148, 8)) ?: []);

        if ($stored !== $sum) {
            throw new RuntimeException('The archive is damaged.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function paxRecords(string $data): array
    {
        $records = [];

        while ($data !== '') {
            $space = strpos($data, ' ');

            if ($space === false) {
                break;
            }

            $length = (int) substr($data, 0, $space);

            if ($length <= $space) {
                throw new RuntimeException('The archive is damaged.');
            }

            $record = substr($data, $space + 1, $length - $space - 2);
            $equals = strpos($record, '=');

            if ($equals !== false) {
                $records[substr($record, 0, $equals)] = substr($record, $equals + 1);
            }

            $data = (string) substr($data, $length);
        }

        return $records;
    }
}
