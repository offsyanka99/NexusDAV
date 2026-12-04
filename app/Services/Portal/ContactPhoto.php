<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use finfo;

/**
 * A photo uploaded in the portal (PR 80), converted before it is stored.
 * CardDAV and import leave a photo as the client sent it; only this path
 * re-encodes.
 *
 * The result is a JPEG: EXIF orientation applied, metadata stripped, scaled
 * to fit 512 by 512 (never upscaled), transparency flattened onto white,
 * quality 85. An animation keeps its first frame, which is all GD decodes.
 * Width times height is read from the file header and refused above 25
 * megapixels before the image is decoded, so a small file cannot expand
 * into a bitmap that exhausts memory_limit of 256M.
 */
final class ContactPhoto
{
    public const MAX_EDGE = 512;

    public const QUALITY = 85;

    public const MAX_BYTES = 6 * 1024 * 1024;

    public const MAX_PIXELS = 25_000_000;

    /** The list and the forms show a picture this size on the long side. */
    public const AVATAR_EDGE = 128;

    public static function prepare(string $bytes): string
    {
        return self::jpeg($bytes, self::MAX_EDGE, true);
    }

    /**
     * A small JPEG for the list and the forms. Null when the bytes are not
     * a displayable image, or the header says the bitmap is too large to decode.
     */
    public static function avatar(string $bytes): ?string
    {
        try {
            return self::jpeg($bytes, self::AVATAR_EDGE, false);
        } catch (InvalidItem) {
            return null;
        }
    }

    private static function jpeg(string $bytes, int $edge, bool $limitBytes): string
    {
        if ($limitBytes && strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidItem('The photo is larger than 6 MB.');
        }

        $kind = self::kind($bytes);
        [$width, $height] = self::dimensions($bytes, $kind);

        if ($width < 1 || $height < 1) {
            throw new InvalidItem('The photo is not a valid image.');
        }

        if ($width > self::MAX_PIXELS || $height > self::MAX_PIXELS || $width * $height > self::MAX_PIXELS) {
            throw new InvalidItem('The photo is larger than 25 megapixels. Choose a smaller image.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if ($mime === 'image/x-webp') {
            $mime = 'image/webp';
        }

        $expected = ['jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][$kind];

        if ($mime !== $expected) {
            throw new InvalidItem('The photo must be a JPEG, PNG, GIF or WebP image.');
        }

        $orientation = $kind === 'jpeg' ? self::orientation($bytes) : 1;
        $source = @imagecreatefromstring($bytes);

        if (! $source instanceof \GdImage) {
            throw new InvalidItem('The photo is not a valid image.');
        }

        $current = null;

        try {
            if (! imageistruecolor($source)) {
                imagepalettetotruecolor($source);
            }

            $storedWidth = imagesx($source);
            $storedHeight = imagesy($source);

            if ($storedWidth > self::MAX_PIXELS || $storedHeight > self::MAX_PIXELS || $storedWidth * $storedHeight > self::MAX_PIXELS) {
                throw new InvalidItem('The photo is larger than 25 megapixels. Choose a smaller image.');
            }

            $swap = in_array($orientation, [5, 6, 7, 8], true);
            $orientedWidth = $swap ? $storedHeight : $storedWidth;
            $orientedHeight = $swap ? $storedWidth : $storedHeight;
            $scale = min(1.0, $edge / $orientedWidth, $edge / $orientedHeight);
            $destWidth = max(1, (int) round($storedWidth * $scale));
            $destHeight = max(1, (int) round($storedHeight * $scale));

            $current = imagecreatetruecolor($destWidth, $destHeight);

            if (! $current instanceof \GdImage) {
                throw new InvalidItem('The photo is not a valid image.');
            }

            $white = imagecolorallocate($current, 255, 255, 255);
            imagefilledrectangle($current, 0, 0, $destWidth - 1, $destHeight - 1, $white === false ? 0 : $white);
            imagealphablending($current, true);
            imagecopyresampled($current, $source, 0, 0, 0, 0, $destWidth, $destHeight, $storedWidth, $storedHeight);
            imagedestroy($source);
            $source = null;

            $current = self::orient($current, $orientation);
            ob_start();
            $wrote = imagejpeg($current, null, self::QUALITY);
            $jpeg = ob_get_clean();

            if ($wrote !== true || ! is_string($jpeg) || $jpeg === '') {
                throw new InvalidItem('The photo is not a valid image.');
            }

            return $jpeg;
        } finally {
            if ($source instanceof \GdImage) {
                imagedestroy($source);
            }

            if ($current instanceof \GdImage) {
                imagedestroy($current);
            }
        }
    }

    private static function kind(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }

        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }

        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'gif';
        }

        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }

        throw new InvalidItem('The photo must be a JPEG, PNG, GIF or WebP image.');
    }

    /**
     * Width and height from the file header. The bitmap is not decoded.
     *
     * @return array{0: int, 1: int}
     */
    private static function dimensions(string $bytes, string $kind): array
    {
        return match ($kind) {
            'jpeg' => self::jpegSize($bytes),
            'png' => self::pngSize($bytes),
            'gif' => self::gifSize($bytes),
            default => self::webpSize($bytes),
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function jpegSize(string $bytes): array
    {
        $length = strlen($bytes);
        $offset = 2;

        while ($offset + 1 < $length) {
            if ($bytes[$offset] !== "\xFF") {
                break;
            }

            $offset++;

            while ($offset < $length && $bytes[$offset] === "\xFF") {
                $offset++;
            }

            if ($offset >= $length) {
                break;
            }

            $marker = ord($bytes[$offset]);
            $offset++;

            if ($marker === 0xD9 || $marker === 0xDA) {
                break;
            }

            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }

            if ($offset + 1 >= $length) {
                break;
            }

            $segment = (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);

            if ($segment < 2 || $offset + $segment > $length) {
                break;
            }

            // SOF, except DHT (C4) and the differential/arithmetic markers.
            if (in_array($marker, [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF], true)) {
                if ($segment < 7) {
                    break;
                }

                $height = (ord($bytes[$offset + 3]) << 8) | ord($bytes[$offset + 4]);
                $width = (ord($bytes[$offset + 5]) << 8) | ord($bytes[$offset + 6]);

                return [$width, $height];
            }

            $offset += $segment;
        }

        throw new InvalidItem('The photo is not a valid image.');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function pngSize(string $bytes): array
    {
        if (strlen($bytes) < 24 || substr($bytes, 12, 4) !== 'IHDR') {
            throw new InvalidItem('The photo is not a valid image.');
        }

        return [self::u32($bytes, 16), self::u32($bytes, 20)];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function gifSize(string $bytes): array
    {
        if (strlen($bytes) < 10) {
            throw new InvalidItem('The photo is not a valid image.');
        }

        return [self::u16($bytes, 6), self::u16($bytes, 8)];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function webpSize(string $bytes): array
    {
        $length = strlen($bytes);
        $offset = 12;

        while ($offset + 8 <= $length) {
            $type = substr($bytes, $offset, 4);
            $size = unpack('V', substr($bytes, $offset + 4, 4));
            $chunk = is_array($size) ? (int) $size[1] : 0;
            $data = $offset + 8;

            if ($chunk < 0 || $data + $chunk > $length) {
                break;
            }

            if ($type === 'VP8X' && $chunk >= 10) {
                $width = (ord($bytes[$data + 4]) | (ord($bytes[$data + 5]) << 8) | (ord($bytes[$data + 6]) << 16)) + 1;
                $height = (ord($bytes[$data + 7]) | (ord($bytes[$data + 8]) << 8) | (ord($bytes[$data + 9]) << 16)) + 1;

                return [$width, $height];
            }

            if ($type === 'VP8 ' && $chunk >= 10) {
                $start = strpos($bytes, "\x9d\x01\x2a", $data);

                if ($start !== false && $start + 7 <= $data + $chunk) {
                    return [self::u16($bytes, $start + 3) & 0x3FFF, self::u16($bytes, $start + 5) & 0x3FFF];
                }
            }

            if ($type === 'VP8L' && $chunk >= 5 && $bytes[$data] === "\x2f") {
                $bits = unpack('V', substr($bytes, $data + 1, 4));
                $value = is_array($bits) ? (int) $bits[1] : 0;

                return [($value & 0x3FFF) + 1, (($value >> 14) & 0x3FFF) + 1];
            }

            $offset = $data + $chunk + ($chunk & 1);
        }

        throw new InvalidItem('The photo is not a valid image.');
    }

    /**
     * EXIF orientation (1 when there is none), read from the header.
     */
    private static function orientation(string $bytes): int
    {
        $temporary = tempnam(sys_get_temp_dir(), 'photo-');

        if (! is_string($temporary)) {
            return 1;
        }

        try {
            if (file_put_contents($temporary, $bytes) === false) {
                return 1;
            }

            $exif = @exif_read_data($temporary);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

            return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Turns the stored pixels upright. The image handed back is the one to
     * free. A failed turn leaves $image open for the caller.
     */
    private static function orient(\GdImage $image, int $orientation): \GdImage
    {
        if ($orientation === 5 || $orientation === 7) {
            $turned = self::rotate($image, $orientation === 5 ? -90 : 90);

            try {
                $flipped = self::flip($turned, IMG_FLIP_HORIZONTAL);
            } catch (InvalidItem $exception) {
                imagedestroy($turned);

                throw $exception;
            }

            imagedestroy($image);

            return $flipped;
        }

        $result = match ($orientation) {
            2 => self::flip($image, IMG_FLIP_HORIZONTAL),
            3 => self::rotate($image, 180),
            4 => self::flip($image, IMG_FLIP_VERTICAL),
            6 => self::rotate($image, -90),
            8 => self::rotate($image, 90),
            default => $image,
        };

        if ($result !== $image) {
            imagedestroy($image);
        }

        return $result;
    }

    private static function rotate(\GdImage $image, float $angle): \GdImage
    {
        $white = imagecolorallocate($image, 255, 255, 255);
        $turned = imagerotate($image, $angle, $white === false ? 0xFFFFFF : $white);

        if (! $turned instanceof \GdImage) {
            throw new InvalidItem('The photo is not a valid image.');
        }

        return $turned;
    }

    private static function flip(\GdImage $image, int $mode): \GdImage
    {
        if (! imageflip($image, $mode)) {
            throw new InvalidItem('The photo is not a valid image.');
        }

        return $image;
    }

    private static function u32(string $bytes, int $offset): int
    {
        $value = unpack('N', substr($bytes, $offset, 4));

        return is_array($value) ? (int) $value[1] : 0;
    }

    private static function u16(string $bytes, int $offset): int
    {
        $value = unpack('v', substr($bytes, $offset, 2));

        return is_array($value) ? (int) $value[1] : 0;
    }
}
