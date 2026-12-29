<?php

declare(strict_types=1);

namespace Tms\Tests\Application;

use DomainException;
use PHPUnit\Framework\TestCase;
use Tms\Application\TaskDescriptionConverter;
use Tms\Security\TaskDescriptionSanitizer;

final class TaskDescriptionConverterTest extends TestCase
{
    private TaskDescriptionConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new TaskDescriptionConverter(new TaskDescriptionSanitizer());
    }

    public function testMarkdownFencedCodeContainingHtmlKeepsCodeStructure(): void
    {
        $markdown = "```html\n<div>Hello</div>\n```";

        $html = $this->converter->fromMarkdown($markdown);

        self::assertSame(
            "<pre><code class=\"language-html\">&lt;div&gt;Hello&lt;/div&gt;\n</code></pre>",
            $html,
        );
        self::assertSame($markdown, $this->converter->toMarkdown($html));
        self::assertSame($html, $this->converter->fromMarkdown($this->converter->toMarkdown($html)));
    }

    public function testInlineCodeContainingScriptTagIsPreservedAsText(): void
    {
        $markdown = 'Use `<script>` as text';

        $html = $this->converter->fromMarkdown($markdown);

        self::assertSame('<p>Use <code>&lt;script&gt;</code> as text</p>', $html);
        self::assertSame($markdown, $this->converter->toMarkdown($html));
        self::assertSame('Use <script> as text', $this->converter->toText($html));
        self::assertStringNotContainsString('<script>', $html);
        self::assertSame($html, $this->converter->fromMarkdown($this->converter->toMarkdown($html)));
    }

    public function testNestedMarkdownListKeepsHierarchy(): void
    {
        $markdown = "- parent\n  - child\n  - child2\n- next";

        $html = $this->converter->fromMarkdown($markdown);

        self::assertSame(
            '<ul><li>parent<ul><li>child</li><li>child2</li></ul></li><li>next</li></ul>',
            $html,
        );
        $converted = $this->converter->toMarkdown($html);
        self::assertStringContainsString('- parent', $converted);
        self::assertStringContainsString('    - child', $converted);
        self::assertStringContainsString('    - child2', $converted);
        self::assertSame($html, $this->converter->fromMarkdown($converted));
    }

    public function testMarkdownLinkWithBalancedParenthesesKeepsWholeUrl(): void
    {
        $markdown = '[link](https://example.org/a_(b))';

        $html = $this->converter->fromMarkdown($markdown);

        self::assertStringContainsString('href="https://example.org/a_(b)"', $html);
        self::assertSame($markdown, $this->converter->toMarkdown($html));
        self::assertSame($html, $this->converter->fromMarkdown($markdown));
    }

    public function testUnderlineHtmlRoundTripsThroughMarkdown(): void
    {
        $html = '<p><u>under</u></p>';

        $markdown = $this->converter->toMarkdown($html);

        self::assertSame('<u>under</u>', $markdown);
        self::assertSame($html, $this->converter->fromMarkdown($markdown));
        self::assertSame('<u>under</u>', $this->converter->fromHtml($markdown));
    }

    public function testRichDescriptionSurvivesSeveralMarkdownAndHtmlEditCycles(): void
    {
        $markdown = "## Heading\n\nParagraph with **bold**, *italic*, `code` and "
            . "[a link](https://example.org/a_(b)).\n\n"
            . "- parent\n  - nested\n\n"
            . "```html\n<div class=\"x\">code</div>\n```\n\n"
            . '<u>underlined</u> & special <3';

        $html = $this->converter->fromMarkdown($markdown);
        $expectedHtml = $html;

        for ($cycle = 0; $cycle < 4; $cycle++) {
            $text = $this->converter->toMarkdown($expectedHtml);
            $expectedHtml = $this->converter->fromMarkdown($text);
            self::assertStringNotContainsString('&amp;lt;', $expectedHtml);
            self::assertStringNotContainsString('&amp;amp;', $expectedHtml);
            self::assertStringNotContainsString('&lt;p&gt;', $expectedHtml);
        }

        self::assertSame($expectedHtml, $html);
        self::assertStringContainsString('<h2>Heading</h2>', $expectedHtml);
        self::assertStringContainsString('<strong>bold</strong>', $expectedHtml);
        self::assertStringContainsString('<em>italic</em>', $expectedHtml);
        self::assertStringContainsString('<code>code</code>', $expectedHtml);
        self::assertStringContainsString('href="https://example.org/a_(b)"', $expectedHtml);
        self::assertStringContainsString('<li>parent<ul><li>nested</li></ul></li>', $expectedHtml);
        self::assertStringContainsString('<pre><code class="language-html">&lt;div class="x"&gt;code&lt;/div&gt;' . "\n" . '</code></pre>', $expectedHtml);
        self::assertStringContainsString('<u>underlined</u>', $expectedHtml);
    }

    public function testHtmlAndTextContractsAreExplicit(): void
    {
        $html = '<p>Hello <strong>bold</strong> &amp; <a href="https://example.org/a_(b)">link</a></p>';
        self::assertSame(
            '<p>Hello <strong>bold</strong> &amp; <a href="https://example.org/a_(b)" rel="noopener noreferrer">link</a></p>',
            $this->converter->fromFormat($html, TaskDescriptionConverter::FORMAT_HTML),
        );

        $literal = "<b>literal</b> & line one\n\nline two";
        $fromText = $this->converter->fromFormat($literal, TaskDescriptionConverter::FORMAT_TEXT);
        self::assertSame(
            '&lt;b&gt;literal&lt;/b&gt; &amp; line one<br><br>line two',
            $fromText,
        );
        self::assertSame($literal, $this->converter->toText($fromText));
        self::assertSame($fromText, $this->converter->fromFormat($literal, 'text'));

        $markdown = '**bold** <u>under</u>';
        self::assertSame('<p><strong>bold</strong> <u>under</u></p>', $this->converter->fromFormat($markdown, 'markdown'));
    }

    public function testUnsupportedDescriptionFormatIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Unsupported task description format.');
        $this->converter->fromFormat('text', 'unknown');
    }

    public function testLegacyMixedBrAndNewlinesNormalizeWithoutDatabaseRewrite(): void
    {
        $legacy = 'Legacy line 1<br />' . "\n" . '<br />' . "\n" . 'Legacy &amp; &lt;safe&gt;';

        $html = $this->converter->canonicalHtml($legacy);

        self::assertSame('Legacy line 1<br><br>Legacy &amp; &lt;safe&gt;', $html);
        self::assertSame("Legacy line 1\n\nLegacy & <safe>", $this->converter->toText($html));
        self::assertSame("Legacy line 1\n\nLegacy &amp; &lt;safe&gt;", $this->converter->toMarkdown($html));
        self::assertSame($html, $this->converter->canonicalHtml($html));
        self::assertStringContainsString('<br />' . "\n", $legacy);
    }

    public function testXssIsNeutralizedInEveryInputFormat(): void
    {
        $markdown = "[bad](javascript:alert(1)) <script>alert(2)</script>\n\n"
            . "```\n<script>code()</script>\n```";
        $html = $this->converter->fromMarkdown($markdown);
        self::assertStringNotContainsString('href="javascript:', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('<pre><code>&lt;script&gt;code()&lt;/script&gt;' . "\n" . '</code></pre>', $html);

        $raw = $this->converter->fromHtml('<p onclick="x">safe<img src=x onerror=alert(3)></p><svg onload=alert(4)></svg>');
        self::assertSame('<p>safe</p>', $raw);

        $plain = $this->converter->fromText('<script>alert(5)</script>');
        self::assertSame('&lt;script&gt;alert(5)&lt;/script&gt;', $plain);
        self::assertStringNotContainsString('<script>', $plain);
    }
}
