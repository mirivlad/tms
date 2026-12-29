<?php

declare(strict_types=1);

namespace Tms\Application;

use DomainException;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use League\CommonMark\CommonMarkConverter;
use League\HTMLToMarkdown\HtmlConverter;
use Tms\Security\TaskDescriptionSanitizer;

/**
 * Converts between the canonical stored task description HTML and the explicit
 * formats exposed by the UI, REST and MCP contracts.
 *
 * Sanitization is intentionally delegated to TaskDescriptionSanitizer; this
 * class only converts formats and always sanitizes conversion output.
 */
final class TaskDescriptionConverter
{
    public const FORMAT_MARKDOWN = 'markdown';
    public const FORMAT_HTML = 'html';
    public const FORMAT_TEXT = 'text';

    /** @var list<string> */
    public const FORMATS = [self::FORMAT_MARKDOWN, self::FORMAT_HTML, self::FORMAT_TEXT];

    private CommonMarkConverter $markdownConverter;

    public function __construct(private readonly TaskDescriptionSanitizer $sanitizer)
    {
        $this->markdownConverter = new CommonMarkConverter([
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
            'renderer' => [
                'soft_break' => "<br>\n",
            ],
        ]);
    }

    /** Canonical stored HTML: sanitize and normalize only. */
    public function canonicalHtml(string $html): string
    {
        return $this->sanitizer->sanitize($html);
    }

    /** HTML input contract: sanitize without Markdown conversion. */
    public function fromHtml(string $html): string
    {
        return $this->sanitizer->sanitize($html);
    }

    /** Plain-text input contract: escape literal text and preserve line breaks. */
    public function fromText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $escaped = str_replace("\n", '<br>', $escaped);

        return $this->sanitizer->sanitize($escaped);
    }

    /** Markdown input contract: CommonMark parsing plus the shared HTML sanitizer. */
    public function fromMarkdown(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }
        $rendered = $this->markdownConverter->convert($markdown);

        return $this->sanitizer->sanitize((string) $rendered);
    }

    public function fromFormat(string $value, string $format): string
    {
        return match ($format) {
            self::FORMAT_MARKDOWN => $this->fromMarkdown($value),
            self::FORMAT_HTML => $this->fromHtml($value),
            self::FORMAT_TEXT => $this->fromText($value),
            default => throw new DomainException('Unsupported task description format.'),
        };
    }

    /** MCP read contract: CommonMark with inline HTML for unsupported formatting such as underline. */
    public function toMarkdown(string $html): string
    {
        $clean = $this->sanitizer->sanitize($html);
        if ($clean === '') {
            return '';
        }
        $converter = new HtmlConverter([
            'header_style' => 'atx',
            'hard_break' => true,
            'use_autolinks' => false,
            'strip_tags' => false,
            'bold_style' => '**',
            'italic_style' => '*',
            'list_item_style' => '-',
        ]);

        return trim($converter->convert($clean));
    }

    /** REST read contract: readable plain text with preserved line breaks. */
    public function toText(string $html): string
    {
        $clean = $this->sanitizer->sanitize($html);
        if ($clean === '') {
            return '';
        }
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8"><!doctype html><html><body><div id="tms-description-text-root">'
                    . $clean
                    . '</div></body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            if ($loaded === false) {
                return '';
            }
            $nodes = (new DOMXPath($document))->query('//*[@id="tms-description-text-root"]');
            if ($nodes === false) {
                return '';
            }
            $root = $nodes->item(0);
            if (!$root instanceof DOMElement) {
                return '';
            }
            $text = $this->plainNodeText($root);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(static fn (string $line): string => rtrim($line), explode("\n", $text));
        $text = implode("\n", $lines);
        while (str_contains($text, "\n\n\n")) {
            $text = str_replace("\n\n\n", "\n\n", $text);
        }

        return trim($text);
    }

    private function plainNodeText(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->nodeValue ?? '';
        }
        if (!$node instanceof DOMElement) {
            $result = '';
            foreach ($node->childNodes as $child) {
                $result .= $this->plainNodeText($child);
            }
            return $result;
        }

        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            return "\n";
        }
        if ($tag === 'pre') {
            return "\n" . ($node->textContent ?? '') . "\n";
        }
        if ($tag === 'ul' || $tag === 'ol') {
            $result = '';
            $index = 0;
            foreach ($node->childNodes as $child) {
                if (!$child instanceof DOMElement || strtolower($child->tagName) !== 'li') {
                    continue;
                }
                $index++;
                $content = trim($this->plainNodeText($child));
                $marker = $tag === 'ol' ? $index . '. ' : '• ';
                $result .= "\n" . $marker . $content;
            }
            return $result === '' ? '' : $result . "\n";
        }

        $result = '';
        foreach ($node->childNodes as $child) {
            $result .= $this->plainNodeText($child);
        }
        if (in_array($tag, ['p', 'h1', 'h2', 'h3', 'blockquote'], true)) {
            return $result === '' ? '' : "\n" . $result . "\n";
        }
        return $result;
    }
}
