<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Portal\Exceptions\NotFound;
use ZipArchive;

/**
 * Which files the Files app can show (PR 104, 105 and 93, and text files).
 * The name's extension says what kind a file should be, and the content
 * must confirm it, so a renamed file of another kind is not shown. Images,
 * PDF, video and office documents are served by FilePreviewController from
 * the stored bytes (office documents are rendered in the browser); text is
 * read here and shown escaped. Nothing here writes the file.
 */
final class FilePreview
{
    public const IMAGE = 'image';

    public const PDF = 'pdf';

    public const VIDEO = 'video';

    public const TEXT = 'text';

    public const DOCUMENT = 'document';

    public const SHEET = 'sheet';

    /**
     * Images, PDF and office documents larger than this are not shown.
     * Video is streamed and has no limit.
     */
    public const MAX_BYTES = 20 * 1048576;

    public const TEXT_MAX_BYTES = 1048576;

    /**
     * A sheet shows at most this many rows and columns.
     */
    public const SHEET_MAX_ROWS = 1000;

    public const SHEET_MAX_COLUMNS = 100;

    private const HEAD_BYTES = 8192;

    private const CONTENT_TYPES_MAX_BYTES = 65536;

    private const EXTENSIONS = [
        'jpg' => self::IMAGE,
        'jpeg' => self::IMAGE,
        'png' => self::IMAGE,
        'gif' => self::IMAGE,
        'webp' => self::IMAGE,
        'pdf' => self::PDF,
        'mp4' => self::VIDEO,
        'm4v' => self::VIDEO,
        'webm' => self::VIDEO,
        'docx' => self::DOCUMENT,
        'docm' => self::DOCUMENT,
        'xlsx' => self::SHEET,
        'xlsm' => self::SHEET,
        'ods' => self::SHEET,
    ];

    /**
     * The main part's type in [Content_Types].xml, and the type served.
     */
    private const OFFICE_TYPES = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml' => [self::DOCUMENT, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'application/vnd.ms-word.document.macroEnabled.main+xml' => [self::DOCUMENT, 'application/vnd.ms-word.document.macroEnabled.12'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml' => [self::SHEET, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'application/vnd.ms-excel.sheet.macroEnabled.main+xml' => [self::SHEET, 'application/vnd.ms-excel.sheet.macroEnabled.12'],
    ];

    private const ODF_TYPES = [
        'application/vnd.oasis.opendocument.spreadsheet' => self::SHEET,
    ];

    private const TEXT_EXTENSIONS = [
        'txt', 'text', 'log', 'md', 'markdown', 'rst', 'tex', 'csv', 'tsv',
        'json', 'jsonl', 'ndjson', 'xml', 'yaml', 'yml', 'toml', 'ini', 'cfg', 'conf', 'properties', 'env',
        'ics', 'vcf', 'srt', 'vtt', 'diff', 'patch', 'gitignore', 'editorconfig',
        'html', 'htm', 'svg', 'css', 'scss', 'less', 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'vue',
        'php', 'py', 'rb', 'pl', 'lua', 'go', 'rs', 'java', 'kt', 'kts', 'swift', 'dart', 'scala', 'gradle',
        'c', 'h', 'cc', 'cpp', 'hpp', 'cs', 'm', 'sql', 'sh', 'bash', 'zsh', 'fish', 'ps1', 'bat', 'cmd',
    ];

    private const MP4_BRANDS = ['isom', 'iso2', 'mp41', 'mp42', 'avc1'];

    public function __construct(private FileStore $files) {}

    /**
     * The kind and media type of a file the portal can show; null for a
     * folder, a gone file and any other file.
     *
     * @return array{kind: string, type: string}|null
     */
    public function of(User $user, FileEntry $entry): ?array
    {
        $expected = self::expected($entry->name);

        if ($entry->folder || $expected === null) {
            return null;
        }

        try {
            $stream = $this->files->read($user, $entry->path);
        } catch (NotFound) {
            return null;
        }

        try {
            $head = (string) fread($stream, self::HEAD_BYTES);
            $path = stream_get_meta_data($stream)['uri'] ?? '';
        } finally {
            fclose($stream);
        }

        if ($expected === self::DOCUMENT || $expected === self::SHEET) {
            return str_starts_with($head, "PK\x03\x04") ? self::package($path, $expected) : null;
        }

        return self::sniff($head, $expected);
    }

    /**
     * @param  array{kind: string, type: string}  $preview
     */
    public static function tooLarge(array $preview, int $size): bool
    {
        return match ($preview['kind']) {
            self::VIDEO => false,
            self::TEXT => $size > self::TEXT_MAX_BYTES,
            default => $size > self::MAX_BYTES,
        };
    }

    /**
     * A text file's content to show, at most TEXT_MAX_BYTES, as valid
     * UTF-8. A JSON file is indented; the stored file is unchanged.
     */
    public function text(User $user, FileEntry $entry): string
    {
        $stream = $this->files->read($user, $entry->path);

        try {
            $text = (string) stream_get_contents($stream, self::TEXT_MAX_BYTES);
        } finally {
            fclose($stream);
        }

        $text = mb_scrub($text, 'UTF-8');

        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }

        return strtolower(pathinfo($entry->name, PATHINFO_EXTENSION)) === 'json' && json_validate($text) ? self::indentJson($text) : $text;
    }

    private static function expected(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return self::EXTENSIONS[$extension] ?? (in_array($extension, self::TEXT_EXTENSIONS, true) ? self::TEXT : null);
    }

    /**
     * @return array{kind: string, type: string}|null
     */
    private static function sniff(string $head, string $expected): ?array
    {
        if ($expected === self::TEXT) {
            return self::isText($head) ? ['kind' => self::TEXT, 'type' => 'text/plain'] : null;
        }

        [$kind, $type] = match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => [self::IMAGE, 'image/jpeg'],
            str_starts_with($head, "\x89PNG") => [self::IMAGE, 'image/png'],
            str_starts_with($head, 'GIF8') => [self::IMAGE, 'image/gif'],
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => [self::IMAGE, 'image/webp'],
            str_starts_with($head, '%PDF-') => [self::PDF, 'application/pdf'],
            substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), self::MP4_BRANDS, true) => [self::VIDEO, 'video/mp4'],
            // The EBML header's DocType element (42 82), with a one-byte or an eight-byte size.
            str_starts_with($head, "\x1A\x45\xDF\xA3") && preg_match('/\x42\x82(?:\x84|\x01\x00{6}\x04)webm/', substr($head, 4, 64)) === 1 => [self::VIDEO, 'video/webm'],
            default => [null, null],
        };

        return $kind === $expected ? ['kind' => $kind, 'type' => $type] : null;
    }

    /**
     * An Office Open XML package whose main part is a Word document or a
     * workbook, or an OpenDocument spreadsheet. Only the type entry is read:
     * [Content_Types].xml, which LibreOffice does not write first, or ODF's
     * mimetype.
     *
     * @return array{kind: string, type: string}|null
     */
    private static function package(string $path, string $expected): ?array
    {
        $zip = new ZipArchive;

        if ($path === '' || $zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $mimetype = $zip->getFromName('mimetype', 128);

            if (is_string($mimetype)) {
                $kind = self::ODF_TYPES[trim($mimetype)] ?? null;

                return $kind === $expected ? ['kind' => $kind, 'type' => trim($mimetype)] : null;
            }

            $types = (string) $zip->getFromName('[Content_Types].xml', self::CONTENT_TYPES_MAX_BYTES);
        } finally {
            $zip->close();
        }

        foreach (self::OFFICE_TYPES as $main => [$kind, $type]) {
            if ($kind === $expected && preg_match('/ContentType\s*=\s*(["\'])'.preg_quote($main, '/').'\1/i', $types) === 1) {
                return ['kind' => $kind, 'type' => $type];
            }
        }

        return null;
    }

    /**
     * No NUL byte, and valid UTF-8 apart from a character cut at the end of
     * a full head.
     */
    private static function isText(string $head): bool
    {
        if (str_contains($head, "\0")) {
            return false;
        }

        $cuts = strlen($head) === self::HEAD_BYTES ? 3 : 0;

        for ($cut = 0; $cut <= $cuts; $cut++) {
            if (mb_check_encoding(substr($head, 0, strlen($head) - $cut), 'UTF-8')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Valid JSON, two spaces per level, every value kept as written.
     */
    private static function indentJson(string $json): string
    {
        $out = '';
        $depth = 0;
        $length = strlen($json);

        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];

            if ($char === '"') {
                $end = $i + 1 + strcspn($json, '"\\', $i + 1);

                while ($json[$end] === '\\') {
                    $end += 2 + strcspn($json, '"\\', $end + 2);
                }

                $out .= substr($json, $i, $end - $i + 1);
                $i = $end;

                continue;
            }

            if ($char === '{' || $char === '[') {
                $next = $i + 1;

                while (ctype_space($json[$next])) {
                    $next++;
                }

                if ($json[$next] === '}' || $json[$next] === ']') {
                    $out .= $char.$json[$next];
                    $i = $next;

                    continue;
                }

                $out .= $char."\n".str_repeat('  ', ++$depth);
            } elseif ($char === '}' || $char === ']') {
                $out .= "\n".str_repeat('  ', --$depth).$char;
            } elseif ($char === ',') {
                $out .= ",\n".str_repeat('  ', $depth);
            } elseif ($char === ':') {
                $out .= ': ';
            } elseif (! ctype_space($char)) {
                $span = strcspn($json, "{}[],:\" \t\r\n", $i);
                $out .= substr($json, $i, $span);
                $i += $span - 1;
            }
        }

        return $out;
    }
}
