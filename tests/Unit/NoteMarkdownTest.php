<?php

namespace Tests\Unit;

use App\Services\Portal\NoteMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * PR 106: the HTML of a note's markdown.
 */
class NoteMarkdownTest extends TestCase
{
    public function test_each_toolbar_mark_renders(): void
    {
        $html = (new NoteMarkdown)->toHtml(implode("\n", [
            '# One',
            '## Two',
            '### Three',
            '',
            '**bold** *italic* ++under++ ~~strike~~ `code`',
            '',
            '- dot',
            '',
            '1. first',
            '',
            '> quoted',
            '',
            '---',
            '',
            '- [ ] open',
            '- [x] done',
            '',
            '[site](https://example.org) [mail](mailto:ada@example.org)',
        ]));

        foreach ([
            '<h1>One</h1>', '<h2>Two</h2>', '<h3>Three</h3>',
            '<strong>bold</strong>', '<em>italic</em>', '<u>under</u>', '<del>strike</del>', '<code>code</code>',
            '<ul>', '<li>dot</li>', '<ol>', '<li>first</li>', "<blockquote>\n<p>quoted</p>", '<hr />',
            '<input disabled="" type="checkbox"> open', '<input checked="" disabled="" type="checkbox"> done',
            '<a href="https://example.org" target="_blank" rel="noopener noreferrer">site</a>',
            '<a href="mailto:ada@example.org" target="_blank" rel="noopener noreferrer">mail</a>',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
    }

    public function test_html_images_unsafe_links_and_marks_outside_the_toolbar_stay_text(): void
    {
        $html = (new NoteMarkdown)->toHtml(implode("\n", [
            '<script>alert(1)</script> <b onclick="x()">b</b>',
            '',
            '![a cat](https://tracker.example/cat.png)',
            '',
            '[bad](javascript:alert(1)) [data](data:text/html,x) [relative](notes/a) <https://auto.example> www.example.org',
            '',
            '#### Four',
            '',
            '| a | b |',
            '|---|---|',
            '',
            '    indented',
        ]));

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &lt;b onclick=&quot;x()&quot;&gt;b&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('<p>a cat</p>', $html);
        $this->assertStringNotContainsString('tracker.example', $html);
        $this->assertStringContainsString('bad data relative &lt;https://auto.example&gt; www.example.org', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('<p>#### Four</p>', $html);
        $this->assertStringNotContainsString('<table', $html);
        $this->assertStringNotContainsString('<pre', $html);
        $this->assertStringContainsString('indented', $html);
    }

    public function test_a_fenced_block_keeps_its_lines_and_indentation_as_escaped_text(): void
    {
        $html = (new NoteMarkdown)->toHtml(implode("\n", [
            'Before',
            '```php" onclick="x',
            '$a = fn () => \'<b>\';',
            '    return **not bold**;',
            '```',
        ]));

        $this->assertStringContainsString("<pre><code class=\"language-php&quot;\">\$a = fn () =&gt; '&lt;b&gt;';\n    return **not bold**;\n</code></pre>", $html);
        $this->assertStringNotContainsString('onclick="', $html);
        $this->assertStringNotContainsString('<strong>', $html);
        $this->assertStringContainsString('<p>Before</p>', $html);
    }

    public function test_a_line_break_is_kept_and_an_empty_note_is_empty(): void
    {
        $markdown = new NoteMarkdown;

        $this->assertStringContainsString('<table>', (new NoteMarkdown(tables: true))->toHtml("| a | b |\n|---|---|\n| 1 | 2 |"));
        $this->assertStringNotContainsString('<table', $markdown->toHtml("| a | b |\n|---|---|\n| 1 | 2 |"));
        $this->assertSame("<p>one<br>\ntwo</p>\n", $markdown->toHtml("one\ntwo"));
        $this->assertSame('', $markdown->toHtml("  \n"));
        $this->assertTrue(NoteMarkdown::allowedUrl('HTTPS://example.org'));
        $this->assertFalse(NoteMarkdown::allowedUrl('javascript:alert(1)'));
        $this->assertFalse(NoteMarkdown::allowedUrl('ftp://example.org'));
    }
}
