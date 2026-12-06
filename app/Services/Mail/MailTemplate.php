<?php

namespace App\Services\Mail;

use App\Services\Portal\NoteMarkdown;
use InvalidArgumentException;

/**
 * An uploaded email template (PR 114), the only place that fills one.
 * `{{name}}` inserts a value, `{{#list}}…{{/list}}` repeats its inside for
 * each item of the list and `{{^list}}…{{/list}}` shows it when the list is
 * empty. A section whose inside uses none of the item's fields is shown
 * once when the list has items, so a heading can stand above the items.
 * An optional first line `Subject: …` replaces the subject. Anything else
 * between double braces is refused when the template is read.
 *
 * The text part is the filled Markdown. The HTML part is that Markdown with
 * every value escaped, rendered by NoteMarkdown with tables: a value is
 * always text.
 *
 * @phpstan-type Leaf array{0: string, 1: string}
 * @phpstan-type Node array{0: string, 1: string, 2?: bool, 3?: list<Leaf>}
 */
final class MailTemplate
{
    public const MAX_SUBJECT = 200;

    /**
     * @var list<Node>|null
     */
    private ?array $subject = null;

    /**
     * @var list<Node>
     */
    private array $body;

    /**
     * @param  list<string>  $fields  the values of the mail
     * @param  array<string, list<string>>  $sections  each list with the fields of its items
     * @param  list<string>  $multiline  fields that keep their line breaks in the body
     *
     * @throws InvalidArgumentException with the translated reason
     */
    public function __construct(string $source, private array $fields, private array $sections = [], private array $multiline = [])
    {
        $source = str_replace("\r\n", "\n", (string) preg_replace('/^\x{FEFF}/u', '', $source));

        if (preg_match('/^subject:[ \t]*([^\n]*)(?:\n|\z)/i', $source, $match) === 1) {
            $this->subject = $this->parse($match[1], false);
            $source = ltrim(substr($source, strlen($match[0])), "\n");
        }

        $this->body = $this->parse($source, true);
    }

    /**
     * Whether the body, not the subject, inserts the field.
     */
    public function uses(string $field): bool
    {
        foreach ($this->body as $node) {
            if ($node[0] === 'field' && $node[1] === $field) {
                return true;
            }

            foreach ($node[3] ?? [] as $leaf) {
                if ($leaf[0] === 'field' && $leaf[1] === $field) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, string|int>  $values
     * @param  array<string, list<array<string, string>>>  $lists
     * @return array{subject: ?string, text: string, html: string}
     */
    public function fill(array $values, array $lists = []): array
    {
        $subject = null;

        if ($this->subject !== null) {
            $subject = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $this->render($this->subject, $values, $lists, false)));
            $subject = $subject === '' ? null : mb_substr($subject, 0, self::MAX_SUBJECT);
        }

        return [
            'subject' => $subject,
            'text' => $this->render($this->body, $values, $lists, false),
            'html' => (new NoteMarkdown(tables: true))->toHtml($this->render($this->body, $values, $lists, true)),
        ];
    }

    /**
     * @return list<Node>
     */
    private function parse(string $source, bool $allowSections): array
    {
        if (str_contains($source, '{{{') || str_contains($source, '{{&')) {
            throw new InvalidArgumentException(__('Triple braces and {{& are not allowed: every value is inserted as text.'));
        }

        $parts = preg_split('/(\{\{.*?\}\})/s', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
        $parts = $parts === false ? [$source] : $parts;
        $last = count($parts) - 1;
        $tags = [];

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                if (str_contains($part, '{{')) {
                    throw new InvalidArgumentException(__('A {{ is not closed.'));
                }

                continue;
            }

            if (preg_match('/^([#^\/]?)\s*([a-z_]+)$/', trim(substr($part, 2, -2)), $match) !== 1) {
                throw new InvalidArgumentException(__('Only {{name}}, {{#list}}, {{^list}} and {{/list}} may stand between double braces.'));
            }

            $tags[$i] = [$match[1], $match[2]];
        }

        // A section tag alone on its line takes the line with it.
        $standalone = [];

        foreach ($tags as $i => [$sigil]) {
            if ($sigil === '') {
                continue;
            }

            $starts = preg_match($i === 1 ? '/(?:^|\n)[ \t]*\z/' : '/\n[ \t]*\z/', $parts[$i - 1]) === 1;
            $ends = preg_match('/^[ \t]*\n/', $parts[$i + 1]) === 1 || ($i + 1 === $last && preg_match('/^[ \t]*\z/', $parts[$i + 1]) === 1);

            if ($starts && $ends) {
                $standalone[] = $i;
            }
        }

        foreach ($standalone as $i) {
            $parts[$i - 1] = (string) preg_replace('/[ \t]*\z/', '', $parts[$i - 1]);
            $parts[$i + 1] = (string) preg_replace('/^[ \t]*\n?/', '', $parts[$i + 1]);
        }

        $nodes = [];
        $open = null;

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                if ($part === '') {
                    continue;
                }

                if ($open === null) {
                    $nodes[] = ['text', $part];
                } else {
                    $open[2][] = ['text', $part];
                }

                continue;
            }

            [$sigil, $name] = $tags[$i];

            if ($sigil === '#' || $sigil === '^') {
                if (! $allowSections) {
                    throw new InvalidArgumentException(__('The subject line cannot have a section.'));
                }

                if ($open !== null) {
                    throw new InvalidArgumentException(__('Sections cannot be nested.'));
                }

                if (! isset($this->sections[$name])) {
                    throw new InvalidArgumentException(__('{{:name}} is not a placeholder of this email.', ['name' => $name]));
                }

                $open = [$name, $sigil === '^', []];

                continue;
            }

            if ($sigil === '/') {
                if ($open === null || $open[0] !== $name) {
                    throw new InvalidArgumentException(__('{{/:name}} closes no open section.', ['name' => $name]));
                }

                $nodes[] = ['section', $name, $open[1], $open[2]];
                $open = null;

                continue;
            }

            $inItem = $open !== null && ! $open[1] && in_array($name, $this->sections[$open[0]], true);

            if (! $inItem && ! in_array($name, $this->fields, true)) {
                throw new InvalidArgumentException(__('{{:name}} is not a placeholder of this email.', ['name' => $name]));
            }

            if ($open === null) {
                $nodes[] = ['field', $name];
            } else {
                $open[2][] = ['field', $name];
            }
        }

        if ($open !== null) {
            throw new InvalidArgumentException(__('{{#:name}} is not closed.', ['name' => $open[0]]));
        }

        return $nodes;
    }

    /**
     * @param  list<Node>|list<Leaf>  $nodes
     * @param  array<string, string|int>  $values
     * @param  array<string, list<array<string, string>>>  $lists
     * @param  array<string, string>|null  $item
     */
    private function render(array $nodes, array $values, array $lists, bool $html, ?string $list = null, ?array $item = null): string
    {
        $out = '';

        foreach ($nodes as $node) {
            if ($node[0] === 'text') {
                $out .= $node[1];

                continue;
            }

            if ($node[0] === 'field') {
                $value = $item !== null && $list !== null && in_array($node[1], $this->sections[$list], true)
                    ? ($item[$node[1]] ?? '')
                    : ($values[$node[1]] ?? '');
                $out .= $this->value($node[1], (string) $value, $html, $out);

                continue;
            }

            $name = $node[1];
            $items = $lists[$name] ?? [];
            $children = $node[3] ?? [];

            if ($node[2] ?? false) {
                $out .= $items === [] ? $this->render($children, $values, $lists, $html) : '';

                continue;
            }

            if ($items === []) {
                continue;
            }

            $perItem = false;

            foreach ($children as $leaf) {
                $perItem = $perItem || ($leaf[0] === 'field' && in_array($leaf[1], $this->sections[$name], true));
            }

            if (! $perItem) {
                $out .= $this->render($children, $values, $lists, $html);

                continue;
            }

            foreach ($items as $entry) {
                $out .= $this->render($children, $values, $lists, $html, $name, $entry);
            }
        }

        return $out;
    }

    private function value(string $field, string $value, bool $html, string $before): string
    {
        if (! in_array($field, $this->multiline, true)) {
            $value = (string) preg_replace('/\s*\R\s*/u', ' ', $value);
        }

        if (! $html) {
            return $value;
        }

        if ($field === 'url') {
            return str_ends_with($before, '](') ? '<'.$value.'>' : '['.self::escape($value).'](<'.$value.'>)';
        }

        return self::escape($value);
    }

    private static function escape(string $value): string
    {
        return (string) preg_replace('/[!-\/:-@\[-`{-~]/', '\\\\$0', $value);
    }
}
