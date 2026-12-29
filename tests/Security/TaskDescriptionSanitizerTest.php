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

    public function testPreservesUnderlineAndOnlySafeCodeLanguageClass(): void
    {
        $result = $this->sanitizer->sanitize(
            '<p><u onclick="alert(1)">under</u> <code class="language-html other">x</code></p>',
        );

        self::assertSame('<p><u>under</u> <code class="language-html">x</code></p>', $result);
        self::assertSame(
            '<p><code>x</code></p>',
            $this->sanitizer->sanitize('<p><code class="evil language-">x</code></p>'),
        );
    }

    public function testNormalizationIsIdempotentForRichContent(): void
    {
        $html = '<p>One<br />' . "\n" . 'Two</p><ul><li>Item</li></ul><pre><code>a' . "\n" . 'b</code></pre>';

        $first = $this->sanitizer->sanitize($html);
        $second = $this->sanitizer->sanitize($first);

        self::assertSame('<p>One<br>Two</p><ul><li>Item</li></ul><pre><code>a' . "\n" . 'b</code></pre>', $first);
        self::assertSame($first, $second);
    }
}
