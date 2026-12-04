<?php

namespace App\Services\Portal\Markdown;

use App\Services\Portal\NoteMarkdown;
use InvalidArgumentException;
use League\CommonMark\Delimiter\DelimiterInterface;
use League\CommonMark\Delimiter\Processor\DelimiterProcessorInterface;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\CommonMark\Parser\Block\BlockQuoteStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\FencedCodeStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\HeadingStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ListBlockStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ThematicBreakStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BacktickParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BangParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EntityParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EscapableParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\CommonMark\Renderer\Block\BlockQuoteRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\FencedCodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListBlockRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListItemRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ThematicBreakRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\CodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\EmphasisRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\StrongRenderer;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\NewlineParser;
use League\CommonMark\Renderer\Block\DocumentRenderer;
use League\CommonMark\Renderer\Block\ParagraphRenderer;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\Inline\NewlineRenderer;
use League\CommonMark\Renderer\Inline\TextRenderer;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationBuilderInterface;
use Nette\Schema\Expect;

/**
 * The CommonMark subset of a note (PR 106): paragraphs, headings 1 to 3,
 * lists, quotes, horizontal lines, fenced code, emphasis, inline code, links
 * and `++underline++`. Raw HTML, indented code and autolinks are not parsed,
 * so they stay text; an image is its label; a link outside http, https and
 * mailto is its label.
 */
final class NoteMarkdownExtension implements ConfigurableExtensionInterface
{
    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        // The same keys as CommonMarkCoreExtension; its emphasis and list parsers read them.
        $builder->addSchema('commonmark', Expect::structure([
            'use_asterisk' => Expect::bool(true),
            'use_underscore' => Expect::bool(true),
            'enable_strong' => Expect::bool(true),
            'enable_em' => Expect::bool(true),
            'unordered_list_markers' => Expect::listOf('string')->min(1)->default(['*', '+', '-'])->mergeDefaults(false),
        ]));
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment
            ->addBlockStartParser(new BlockQuoteStartParser, 70)
            ->addBlockStartParser(new HeadingStartParser, 60)
            ->addBlockStartParser(new FencedCodeStartParser, 50)
            ->addBlockStartParser(new ThematicBreakStartParser, 20)
            ->addBlockStartParser(new ListBlockStartParser, 10)

            ->addInlineParser(new NewlineParser, 200)
            ->addInlineParser(new BacktickParser, 150)
            ->addInlineParser(new EscapableParser, 80)
            ->addInlineParser(new EntityParser, 70)
            ->addInlineParser(new CloseBracketParser, 30)
            ->addInlineParser(new OpenBracketParser, 20)
            ->addInlineParser(new BangParser, 10)

            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('*'))
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('_'))
            ->addDelimiterProcessor(self::underlineProcessor())

            ->addRenderer(Document::class, new DocumentRenderer)
            ->addRenderer(Paragraph::class, new ParagraphRenderer)
            ->addRenderer(BlockQuote::class, new BlockQuoteRenderer)
            ->addRenderer(FencedCode::class, new FencedCodeRenderer)
            ->addRenderer(ListBlock::class, new ListBlockRenderer)
            ->addRenderer(ListItem::class, new ListItemRenderer)
            ->addRenderer(ThematicBreak::class, new ThematicBreakRenderer)
            ->addRenderer(Heading::class, self::headingRenderer())

            ->addRenderer(Text::class, new TextRenderer)
            ->addRenderer(Newline::class, new NewlineRenderer)
            ->addRenderer(Code::class, new CodeRenderer)
            ->addRenderer(Emphasis::class, new EmphasisRenderer)
            ->addRenderer(Strong::class, new StrongRenderer)
            ->addRenderer(Underline::class, self::underlineRenderer())
            ->addRenderer(Link::class, self::linkRenderer())
            ->addRenderer(Image::class, self::imageRenderer());
    }

    private static function underlineProcessor(): DelimiterProcessorInterface
    {
        return new class implements DelimiterProcessorInterface
        {
            public function getOpeningCharacter(): string
            {
                return '+';
            }

            public function getClosingCharacter(): string
            {
                return '+';
            }

            public function getMinLength(): int
            {
                return 2;
            }

            public function getDelimiterUse(DelimiterInterface $opener, DelimiterInterface $closer): int
            {
                return $opener->getLength() >= 2 && $closer->getLength() >= 2 ? 2 : 0;
            }

            public function process(AbstractStringContainer $opener, AbstractStringContainer $closer, int $delimiterUse): void
            {
                $underline = new Underline;
                $node = $opener->next();

                while ($node !== null && $node !== $closer) {
                    $next = $node->next();
                    $underline->appendChild($node);
                    $node = $next;
                }

                $opener->insertAfter($underline);
            }
        };
    }

    private static function underlineRenderer(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface
        {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
            {
                return new HtmlElement('u', [], $childRenderer->renderNodes($node->children()));
            }
        };
    }

    private static function headingRenderer(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface
        {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
            {
                if (! $node instanceof Heading) {
                    throw new InvalidArgumentException('Not a heading.');
                }

                $level = $node->getLevel();
                $contents = $childRenderer->renderNodes($node->children());

                // Deeper than 3 is not in the toolbar: the marks stay as text.
                return $level <= 3
                    ? new HtmlElement('h'.$level, [], $contents)
                    : new HtmlElement('p', [], str_repeat('#', $level).' '.$contents);
            }
        };
    }

    private static function linkRenderer(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface
        {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string|HtmlElement
            {
                if (! $node instanceof Link) {
                    throw new InvalidArgumentException('Not a link.');
                }

                $label = $childRenderer->renderNodes($node->children());

                if (! NoteMarkdown::allowedUrl($node->getUrl())) {
                    return $label;
                }

                $attributes = ['href' => $node->getUrl(), 'target' => '_blank', 'rel' => 'noopener noreferrer'];

                if (($node->getTitle() ?? '') !== '') {
                    $attributes['title'] = (string) $node->getTitle();
                }

                return new HtmlElement('a', $attributes, $label);
            }
        };
    }

    private static function imageRenderer(): NodeRendererInterface
    {
        return new class implements NodeRendererInterface
        {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                return $childRenderer->renderNodes($node->children());
            }
        };
    }
}
