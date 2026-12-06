<?php

namespace App\Services\Portal;

use App\Services\Portal\Markdown\NoteMarkdownExtension;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\MarkdownConverter;

/**
 * The HTML of a note's markdown (PR 106), the only place that builds it.
 * Text in the source is escaped, a task box is a disabled checkbox, and no
 * part of the result loads anything. Tables are parsed only when asked for
 * (email templates); a note shows them as text.
 */
final class NoteMarkdown
{
    public const MAX_LENGTH = 100000;

    private ?MarkdownConverter $converter = null;

    public function __construct(private bool $tables = false) {}

    public static function allowedUrl(string $url): bool
    {
        return preg_match('~^(https?://|mailto:)~i', $url) === 1;
    }

    public function toHtml(string $source): string
    {
        if (trim($source) === '') {
            return '';
        }

        return $this->converter()->convert(mb_substr($source, 0, self::MAX_LENGTH))->getContent();
    }

    private function converter(): MarkdownConverter
    {
        if ($this->converter === null) {
            $environment = new Environment([
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 20,
                'max_delimiters_per_line' => 1000,
                // A line break in a note is a line break, as in the notes apps.
                'renderer' => ['soft_break' => "<br>\n"],
            ]);
            $environment->addExtension(new NoteMarkdownExtension);
            $environment->addExtension(new StrikethroughExtension);
            $environment->addExtension(new TaskListExtension);

            if ($this->tables) {
                $environment->addExtension(new TableExtension);
            }

            $this->converter = new MarkdownConverter($environment);
        }

        return $this->converter;
    }
}
