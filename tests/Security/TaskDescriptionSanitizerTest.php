<?php

declare(strict_types=1);

namespace Tms\Tests\Security;

use PHPUnit\Framework\TestCase;
use Tms\Security\TaskDescriptionSanitizer;

final class TaskDescriptionSanitizerTest extends TestCase
{
    private TaskDescriptionSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new TaskDescriptionSanitizer();
    }

    public function testKeepsSupportedFormattingAndSafeLinks(): void
    {
        $html = '<h2>Heading</h2><p>Hello <strong>world</strong>.</p>'
            . '<ul><li>One</li><li><em>Two</em></li></ul>'
            . '<p><a href="https://t.me/example" title="Channel">Telegram</a></p>';

        $result = $this->sanitizer->sanitize($html);

        self::assertStringContainsString('<h2>Heading</h2>', $result);
        self::assertStringContainsString('<strong>world</strong>', $result);
        self::assertStringContainsString('<ul><li>One</li><li><em>Two</em></li></ul>', $result);
        self::assertStringContainsString('href="https://t.me/example"', $result);
        self::assertStringContainsString('rel="noopener noreferrer"', $result);
    }

    public function testPreservesUtf8Content(): void
    {
        $result = $this->sanitizer->sanitize(
            '<p>Привет, <strong>мир</strong> — задача №42</p>',
        );

        self::assertSame('<p>Привет, <strong>мир</strong> — задача №42</p>', $result);
    }

    public function testDropsExecutableElementsAndEventHandlers(): void
    {
        $html = '<p onclick="alert(1)">safe<script>alert(2)</script>'
            . '<img src=x onerror="alert(3)"><span onmouseover="alert(4)">text</span></p>'
            . '<svg onload="alert(5)"><circle></circle></svg>';

        $result = $this->sanitizer->sanitize($html);

        self::assertSame('<p>safetext</p>', $result);
        self::assertStringNotContainsString('alert', $result);
        self::assertStringNotContainsString('onerror', $result);
        self::assertStringNotContainsString('<svg', $result);
    }

    public function testRejectsJavascriptAndDataLinks(): void
    {
        $html = '<p><a href="javascript:alert(1)">bad</a> '
            . '<a href="data:text/html;base64,AAAA">also bad</a> '
            . '<a href="mailto:test@example.com">mail</a></p>';

        $result = $this->sanitizer->sanitize($html);

        self::assertStringNotContainsString('javascript:', $result);
        self::assertStringNotContainsString('data:', $result);
        self::assertStringContainsString('<a>bad</a>', $result);
        self::assertStringContainsString('<a>also bad</a>', $result);
        self::assertStringContainsString('href="mailto:test@example.com"', $result);
    }

    public function testRejectsEncodedControlCharactersInLinks(): void
    {
        $result = $this->sanitizer->sanitize(
            '<a href="java&#x0A;script:alert(1)">bad</a>',
        );

        self::assertSame('<a>bad</a>', $result);
    }

    public function testUnknownPresentationWrappersAreUnwrapped(): void
    {
        $result = $this->sanitizer->sanitize(
            '<div class="editor"><span style="color:red">Hello <b>there</b></span></div>',
        );

        self::assertSame('Hello <b>there</b>', $result);
    }

    public function testEmptyInputStaysEmpty(): void
    {
        self::assertSame('', $this->sanitizer->sanitize("  \n  "));
    }

    public function testNormalizesLegacyBrAndNewlinesIdempotently(): void
    {
        $legacy = 'Line1<br />' . "\n" . '<br />' . "\n" . 'Line2';

        $result = $this->sanitizer->sanitize($legacy);

        self::assertSame('Line1<br><br>Line2', $result);
        self::assertSame($result, $this->sanitizer->sanitize($result));
        self::assertStringNotContainsString("\n", $result);
    }

    public function testNormalizesPlainTextLineBreaksAndBlockWrappers(): void
    {
        self::assertSame('One<br>Two', $this->sanitizer->sanitize("One\nTwo"));
        self::assertSame('line1<br>line2<br>line3', $this->sanitizer->sanitize('line1<div>line2</div><div>line3</div>'));
        self::assertSame(
            "<pre><code>a\nb &amp; c</code></pre>",
            $this->sanitizer->sanitize("<pre><code>a\nb &amp; c</code></pre>"),
        );
    }

    public function testPlainTextCodecPreservesSpecialCharactersAndLineBreaks(): void
    {
        $html = $this->sanitizer->fromPlainText("Line 1\n\nLine <2> & \"three\" <script>x</script>");

        self::assertStringContainsString('Line 1<br><br>Line', $html);
        self::assertStringContainsString('&lt;2&gt;', $html);
        self::assertStringContainsString('&amp;', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertSame(
            "Line 1\n\nLine <2> & \"three\" <script>x</script>",
            $this->sanitizer->toPlainText($html),
        );
    }

    public function testMarkdownAndHtmlRoundTripWithoutTagAccumulation(): void
    {
        $markdown = "Paragraph one with **bold**, *italic*, ~~strike~~ and `code`.\n\n"
            . "- One\n- Two\n\n"
            . "1. First\n2. Second\n\n"
            . "[Site](https://example.com/a?b=1&c=2)\n\n"
            . "```\ncode <x> & y\n```\n\n"
            . "# Heading";

        $html = $this->sanitizer->normalizeInput($markdown);
        self::assertStringContainsString('<strong>bold</strong>', $html);
        self::assertStringContainsString('<em>italic</em>', $html);
        self::assertStringContainsString('<s>strike</s>', $html);
        self::assertStringContainsString('<code>code</code>', $html);
        self::assertStringContainsString('<ul><li>One</li><li>Two</li></ul>', $html);
        self::assertStringContainsString('<ol><li>First</li><li>Second</li></ol>', $html);
        self::assertStringContainsString('href="https://example.com/a?b=1&amp;c=2"', $html);
        self::assertStringContainsString('<h1>Heading</h1>', $html);

        $roundTrip = $this->sanitizer->toMarkdown($html);
        self::assertStringNotContainsString('<strong>', $roundTrip);
        self::assertStringNotContainsString('<br>', $roundTrip);
        self::assertStringContainsString('**bold**', $roundTrip);
        self::assertStringContainsString('- One', $roundTrip);
        self::assertStringContainsString('[Site](https://example.com/a?b=1&c=2)', $roundTrip);
        self::assertStringContainsString("```\ncode <x> & y\n```", $roundTrip);

        $again = $this->sanitizer->normalizeInput($roundTrip);
        self::assertSame($html, $again);
        self::assertSame($again, $this->sanitizer->normalizeInput($this->sanitizer->toMarkdown($again)));
    }

    public function testNormalizeInputAcceptsHtmlWithoutDoubleEscaping(): void
    {
        $html = '<p>Hello <strong>world</strong> &amp; <a href="https://example.com">link</a></p>';

        $first = $this->sanitizer->normalizeInput($html);
        $second = $this->sanitizer->normalizeInput($first);

        self::assertSame($first, $second);
        self::assertStringContainsString('<strong>world</strong>', $second);
        self::assertStringContainsString('href="https://example.com"', $second);
        self::assertStringNotContainsString('&amp;lt;', $second);
        self::assertStringNotContainsString('&lt;p&gt;', $second);
    }

    public function testMarkdownCodecNeutralizesDangerousLinksAndHtml(): void
    {
        $markdown = $this->sanitizer->normalizeInput('[bad](javascript:alert)');
        self::assertStringNotContainsString('javascript:', $markdown);
        self::assertStringContainsString('bad', $markdown);

        $html = $this->sanitizer->normalizeInput('<p>safe</p><img src=x onerror=alert(2)><script>alert(3)</script>');
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('onerror', $html);
        self::assertStringContainsString('safe', $html);
    }
}
