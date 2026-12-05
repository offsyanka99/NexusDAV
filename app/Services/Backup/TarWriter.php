<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * Writes a gzip-compressed tar archive (POSIX ustar, with a pax header for a
 * long name or a large file) one entry at a time, so a file of any size is
 * streamed and never held in memory. Any tar tool can read the result.
 */
final class TarWriter
{
    private const BLOCK = 512;

    private const CHUNK = 1048576;

    /** @var resource */
    private $handle;

    private int $written = 0;

    /**
     * @param  (callable(int): void)|null  $progress  called with the bytes written so far, about every CHUNK
     */
    public function __construct(string $path, private $progress = null)
    {
        $handle = @gzopen($path, 'wb1');

        if ($handle === false) {
            throw new RuntimeException('Could not create the archive.');
        }

        $this->handle = $handle;
    }

    public function addString(string $name, string $contents, int $mtime): void
    {
        $this->header($name, strlen($contents), 0o600, $mtime, '0');
        $this->write($contents);
        $this->pad(strlen($contents));
    }

    public function addDirectory(string $name, int $mtime): void
    {
        $this->header(rtrim($name, '/').'/', 0, 0o700, $mtime, '5');
    }

    /**
     * Copies the file as it is now. False when it cannot be read (it was
     * removed meanwhile); nothing is written then. A file that shrinks while
     * it is copied is padded with zero bytes to the size in its header.
     */
    public function addFile(string $name, string $path): bool
    {
        $source = @fopen($path, 'rb');

        if ($source === false) {
            return false;
        }

        try {
            $stat = fstat($source);

            if ($stat === false) {
                return false;
            }

            $size = (int) $stat['size'];
            $this->header($name, $size, 0o600, (int) $stat['mtime'], '0');
            $left = $size;

            while ($left > 0) {
                $chunk = fread($source, min(self::CHUNK, $left));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $this->write($chunk);
                $left -= strlen($chunk);
            }

            while ($left > 0) {
                $zeros = min(self::CHUNK, $left);
                $this->write(str_repeat("\0", $zeros));
                $left -= $zeros;
            }

            $this->pad($size);
        } finally {
            fclose($source);
        }

        return true;
    }

    public function close(): void
    {
        $this->write(str_repeat("\0", self::BLOCK * 2));

        if (! gzclose($this->handle)) {
            throw new RuntimeException('Could not finish the archive.');
        }
    }

    /**
     * Closes the file without the end blocks, after a failure.
     */
    public function abandon(): void
    {
        @gzclose($this->handle);
    }

    private function header(string $name, int $size, int $mode, int $mtime, string $type): void
    {
        $pax = '';

        if (strlen($name) > 100) {
            $pax .= self::paxRecord('path', $name);
        }

        if ($size > 0o77777777777) {
            $pax .= self::paxRecord('size', (string) $size);
        }

        if ($pax !== '') {
            $this->write(self::block('PaxHeader', strlen($pax), 0o600, $mtime, 'x'));
            $this->write($pax);
            $this->pad(strlen($pax));
        }

        $this->write(self::block(strlen($name) > 100 ? substr($name, 0, 100) : $name, min($size, 0o77777777777), $mode, $mtime, $type));
    }

    private static function block(string $name, int $size, int $mode, int $mtime, string $type): string
    {
        $header = str_pad($name, 100, "\0")
            .sprintf('%07o', $mode)."\0"
            .sprintf('%07o', 0)."\0"
            .sprintf('%07o', 0)."\0"
            .sprintf('%011o', $size)."\0"
            .sprintf('%011o', max(0, min($mtime, 0o77777777777)))."\0"
            .'        '
            .$type
            .str_repeat("\0", 100)
            ."ustar\0".'00'
            .str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);

        $checksum = array_sum(unpack('C*', $header) ?: []);

        return substr_replace($header, sprintf('%06o', $checksum)."\0 ", 148, 8);
    }

    /**
     * One "<length> <key>=<value>\n" record; the length counts itself.
     */
    private static function paxRecord(string $key, string $value): string
    {
        $body = ' '.$key.'='.$value."\n";
        $length = strlen($body) + 1;

        while (strlen($body) + strlen((string) $length) !== $length) {
            $length = strlen($body) + strlen((string) $length);
        }

        return $length.$body;
    }

    private function pad(int $size): void
    {
        $rest = $size % self::BLOCK;

        if ($rest !== 0) {
            $this->write(str_repeat("\0", self::BLOCK - $rest));
        }
    }

    private function write(string $data): void
    {
        $length = strlen($data);

        if ($length === 0) {
            return;
        }

        $result = gzwrite($this->handle, $data);

        if ($result === false || $result !== $length) {
            throw new RuntimeException('Could not write the archive.');
        }

        $before = intdiv($this->written, self::CHUNK);
        $this->written += $length;

        if ($this->progress !== null && intdiv($this->written, self::CHUNK) !== $before) {
            ($this->progress)($this->written);
        }
    }
}
