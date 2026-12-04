<?php

namespace Tests\Unit;

use App\Services\Portal\ContactPhoto;
use App\Services\Portal\Exceptions\InvalidItem;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PR 80: a portal upload is oriented, stripped, fitted inside 512 by 512
 * and stored as a JPEG. The pixel limit is read from the header.
 */
class ContactPhotoTest extends TestCase
{
    public function test_an_avatar_is_a_small_jpeg_and_a_non_image_is_null(): void
    {
        $jpeg = ContactPhoto::avatar(self::png(400, 200));
        $this->assertIsString($jpeg);
        $this->assertSame([128, 64], self::jpegSize($jpeg));
        $this->assertNull(ContactPhoto::avatar('not-a-photo'));
    }

    public function test_a_large_image_is_scaled_down_and_a_small_one_is_not(): void
    {
        $large = ContactPhoto::prepare(self::png(1024, 512));
        $this->assertSame([512, 256], self::jpegSize($large));
        $this->assertStringStartsWith("\xFF\xD8\xFF", $large);

        $small = ContactPhoto::prepare(self::png(100, 80));
        $this->assertSame([100, 80], self::jpegSize($small));
        $this->assertNotSame(self::png(100, 80), $small);
    }

    public function test_a_gif_and_a_webp_become_a_jpeg_of_the_same_size(): void
    {
        foreach ([self::gif(40, 30), self::webp(40, 30)] as $bytes) {
            $jpeg = ContactPhoto::prepare($bytes);
            $this->assertSame([40, 30], self::jpegSize($jpeg));
            $this->assertStringStartsWith("\xFF\xD8\xFF", $jpeg);
        }
    }

    public function test_a_transparent_png_is_flattened_onto_white(): void
    {
        $image = imagecreatetruecolor(32, 16);
        imagealphablending($image, false);
        $clear = imagecolorallocatealpha($image, 0, 0, 0, 127);
        $red = imagecolorallocatealpha($image, 255, 0, 0, 0);
        imagefilledrectangle($image, 0, 0, 15, 15, $clear === false ? 0 : $clear);
        imagefilledrectangle($image, 16, 0, 31, 15, $red === false ? 0 : $red);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        imagedestroy($image);
        $png = (string) ob_get_clean();

        $jpeg = ContactPhoto::prepare($png);
        $this->assertColor($jpeg, 8, 8, [255, 255, 255]);
        $this->assertColor($jpeg, 24, 8, [255, 0, 0]);
    }

    #[DataProvider('orientations')]
    public function test_exif_orientation_turns_the_pixels_upright_and_strips_metadata(int $orientation, string $expected): void
    {
        $jpeg = self::withOrientation(self::quadrants(), $orientation);
        $temporary = tempnam(sys_get_temp_dir(), 'photo-');
        $this->assertIsString($temporary);

        try {
            file_put_contents($temporary, $jpeg);
            $exif = @exif_read_data($temporary);
            $this->assertSame($orientation, (int) (is_array($exif) ? ($exif['Orientation'] ?? 0) : 0));
        } finally {
            @unlink($temporary);
        }

        $upright = ContactPhoto::prepare($jpeg);
        $this->assertStringNotContainsString('Exif', $upright);
        $this->assertSame($expected, self::quadrantLetters($upright));
    }

    public function test_orientation_6_puts_the_left_side_on_top(): void
    {
        $jpeg = ContactPhoto::prepare(self::withOrientation(self::jpeg(64, 32, [
            [0, 0, 31, 31, [255, 0, 0]],
            [32, 0, 63, 31, [0, 0, 255]],
        ]), 6));

        $this->assertSame([32, 64], self::jpegSize($jpeg));
        $this->assertColor($jpeg, 16, 8, [255, 0, 0]);
        $this->assertColor($jpeg, 16, 48, [0, 0, 255]);
        $this->assertStringNotContainsString('Exif', $jpeg);
    }

    public function test_a_refused_type_and_a_refused_size_name_the_reason(): void
    {
        $this->assertSame(
            'The photo must be a JPEG, PNG, GIF or WebP image.',
            $this->refused('%PDF-1.4')->getMessage(),
        );
        $this->assertSame(
            'The photo must be a JPEG, PNG, GIF or WebP image.',
            $this->refused('hello')->getMessage(),
        );
        $this->assertSame(
            'The photo is larger than 6 MB.',
            $this->refused("\xFF\xD8\xFF".str_repeat('a', ContactPhoto::MAX_BYTES - 2))->getMessage(),
        );
    }

    public function test_huge_pixel_dimensions_are_refused_before_the_image_is_decoded(): void
    {
        foreach ([[6000, 6000], [5001, 5000], [25_000_001, 1]] as [$width, $height]) {
            $refused = $this->refused(self::pngHeader($width, $height));
            $this->assertSame('The photo is larger than 25 megapixels. Choose a smaller image.', $refused->getMessage());
            $this->assertStringNotContainsString('not a valid image', $refused->getMessage());
        }

        // Exactly 25 megapixels is inside the limit, so a header with no
        // pixels fails as an image, not as too many pixels.
        $edge = $this->refused(self::pngHeader(5000, 5000));
        $this->assertStringNotContainsString('25 megapixels', $edge->getMessage());
    }

    public function test_a_25_megapixel_jpeg_is_scaled_with_a_256m_memory_limit(): void
    {
        $jpeg = self::jpeg(5000, 5000, [[0, 0, 4999, 4999, [20, 40, 80]]]);
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', '256M');

        try {
            $out = ContactPhoto::prepare($jpeg);
        } finally {
            ini_set('memory_limit', (string) $limit);
        }

        $this->assertSame([512, 512], self::jpegSize($out));
        $this->assertStringStartsWith("\xFF\xD8\xFF", $out);
    }

    /**
     * Stored quadrants are red, green / blue, yellow. The letters are the
     * upright image: top left, top right, bottom left, bottom right.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public static function orientations(): array
    {
        return [
            '1 unchanged' => [1, 'RGBY'],
            '2 flip horizontal' => [2, 'GRYB'],
            '3 rotate 180' => [3, 'YBGR'],
            '4 flip vertical' => [4, 'BYRG'],
            '5 transpose' => [5, 'RBGY'],
            '6 rotate 90 clockwise' => [6, 'BRYG'],
            '7 transverse' => [7, 'YGBR'],
            '8 rotate 90 counter-clockwise' => [8, 'GYRB'],
        ];
    }

    private function refused(string $bytes): InvalidItem
    {
        try {
            ContactPhoto::prepare($bytes);
        } catch (InvalidItem $exception) {
            return $exception;
        }

        $this->fail('The photo was accepted.');
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int, 3: int, 4: array{0: int, 1: int, 2: int}}>  $blocks
     */
    private static function jpeg(int $width, int $height, array $blocks): string
    {
        $image = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $white === false ? 0 : $white);

        foreach ($blocks as [$x1, $y1, $x2, $y2, $rgb]) {
            $color = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]);
            imagefilledrectangle($image, $x1, $y1, $x2, $y2, $color === false ? 0 : $color);
        }

        ob_start();
        imagejpeg($image, null, 90);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private static function quadrants(): string
    {
        return self::jpeg(64, 64, [
            [0, 0, 31, 31, [255, 0, 0]],
            [32, 0, 63, 31, [0, 255, 0]],
            [0, 32, 31, 63, [0, 0, 255]],
            [32, 32, 63, 63, [255, 255, 0]],
        ]);
    }

    private static function withOrientation(string $jpeg, int $orientation): string
    {
        $entry = pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', $orientation).pack('v', 0);
        $tiff = "II\x2A\x00".pack('V', 8).pack('v', 1).$entry.pack('V', 0);
        $exif = "Exif\x00\x00".$tiff;

        return "\xFF\xD8"."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 20, 80, 160);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color === false ? 0 : $color);
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private static function gif(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 20, 160, 80);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color === false ? 0 : $color);
        ob_start();
        imagegif($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private static function webp(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 160, 80, 20);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color === false ? 0 : $color);
        ob_start();
        imagewebp($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private static function pngHeader(int $width, int $height): string
    {
        $chunk = 'IHDR'.pack('N', $width).pack('N', $height)."\x08\x02\x00\x00\x00";

        return "\x89PNG\r\n\x1A\n".pack('N', 13).$chunk.pack('N', crc32($chunk));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function jpegSize(string $jpeg): array
    {
        $image = imagecreatefromstring($jpeg);
        $thisSize = $image instanceof \GdImage ? [imagesx($image), imagesy($image)] : [0, 0];

        if ($image instanceof \GdImage) {
            imagedestroy($image);
        }

        return $thisSize;
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function assertColor(string $jpeg, int $x, int $y, array $rgb): void
    {
        $image = imagecreatefromstring($jpeg);
        $this->assertInstanceOf(\GdImage::class, $image);
        $pixel = imagecolorat($image, $x, $y);
        imagedestroy($image);
        $this->assertLessThanOrEqual(20, abs((($pixel >> 16) & 255) - $rgb[0]));
        $this->assertLessThanOrEqual(20, abs((($pixel >> 8) & 255) - $rgb[1]));
        $this->assertLessThanOrEqual(20, abs(($pixel & 255) - $rgb[2]));
    }

    private static function quadrantLetters(string $jpeg): string
    {
        $image = imagecreatefromstring($jpeg);

        if (! $image instanceof \GdImage) {
            return '';
        }

        $letters = '';

        foreach ([[16, 16], [48, 16], [16, 48], [48, 48]] as [$x, $y]) {
            $pixel = imagecolorat($image, $x, $y);
            $red = ($pixel >> 16) & 255;
            $green = ($pixel >> 8) & 255;
            $blue = $pixel & 255;
            $letters .= match (true) {
                $red > 200 && $green > 200 => 'Y',
                $red > 200 => 'R',
                $green > 200 => 'G',
                $blue > 200 => 'B',
                default => '?',
            };
        }

        imagedestroy($image);

        return $letters;
    }
}
