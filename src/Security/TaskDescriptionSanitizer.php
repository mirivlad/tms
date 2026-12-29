<?php

declare(strict_types=1);

namespace Tms\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

final class TaskDescriptionSanitizer
{
    /** @var array<string, true> */
    private const ALLOWED_TAGS = [
        'p' => true,
        'br' => true,
        'strong' => true,
        'b' => true,
        'em' => true,
        'i' => true,
        'u' => true,
        's' => true,
        'blockquote' => true,
        'pre' => true,
        'code' => true,
        'ul' => true,
        'ol' => true,
        'li' => true,
        'a' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
    ];

    /** @var array<string, true> */
    private const DROP_WITH_CONTENT = [
        'script' => true,
        'style' => true,
        'iframe' => true,
        'object' => true,
        'embed' => true,
        'svg' => true,
        'math' => true,
        'form' => true,
        'input' => true,
        'button' => true,
        'textarea' => true,
        'select' => true,
        'option' => true,
        'link' => true,
        'meta' => true,
        'base' => true,
        'video' => true,
        'audio' => true,
        'source' => true,
        'canvas' => true,
    ];

    /** @var array<string, true> */
    private const BLOCK_WRAPPER_TAGS = [
        'div' => true,
        'section' => true,
        'article' => true,
        'header' => true,
        'footer' => true,
        'main' => true,
        'aside' => true,
        'nav' => true,
        'figure' => true,
        'figcaption' => true,
        'table' => true,
        'thead' => true,
        'tbody' => true,
        'tfoot' => true,
        'tr' => true,
    ];

    public function sanitize(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $parsed = $this->parseFragment($html);
        if ($parsed === null) {
            return '';
        }
        [$document, $root] = $parsed;

        $this->sanitizeChildren($root);
        $this->normalizeChildren($root, false);

        $result = '';
        foreach ($root->childNodes as $child) {
            $serialized = $document->saveHTML($child);
            if ($serialized !== false) {
                $result .= $serialized;
            }
        }

        return trim($result);
    }

    /**
     * Convert plain text (MCP/quick-add textarea) into canonical sanitized HTML.
     */
    public function fromPlainText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $escaped = str_replace("\n", '<br>', $escaped);

        return $this->sanitize($escaped);
    }

    /**
     * Normalize MCP/API input that may be HTML, Markdown or plain text.
     */
    public function normalizeInput(string $value): string
    {
        if (trim($value) === '') {
            return '';
        }
        if (preg_match(
            '/<(?:p|br|strong|b|em|i|u|s|blockquote|pre|code|ul|ol|li|a|h[1-3]|script|style|iframe|object|embed|svg|math|form|input|button|textarea|select|option|link|meta|base|video|audio|source|canvas)(?:\s[^>]*|\/?)>/i',
            $value,
        ) === 1) {
            return $this->sanitize($value);
        }
        if ($this->looksLikeMarkdown($value)) {
            return $this->fromMarkdown($value);
        }

        return $this->fromPlainText($value);
    }

    /**
     * @return array{0:DOMDocument,1:DOMElement}|null
     */
    private function parseFragment(string $html): ?array
    {
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8"><!doctype html><html><body><div id="tms-description-root">'
                    . $html
                    . '</div></body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            if ($loaded === false) {
                return null;
            }

            $nodes = (new DOMXPath($document))->query('//*[@id="tms-description-root"]');
            if ($nodes === false) {
                return null;
            }
            $root = $nodes->item(0);
            if (!$root instanceof DOMElement) {
                return null;
            }
            return [$document, $root];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }

    private function sanitizeChildren(DOMNode $parent): void
    {
        $child = $parent->firstChild;
        while ($child !== null) {
            $next = $child->nextSibling;
            $this->sanitizeNode($child);
            $child = $next;
        }
    }

    private function sanitizeNode(DOMNode $node): void
    {
        if (!$node instanceof DOMElement) {
            return;
        }

        $tag = strtolower($node->tagName);
        if (isset(self::DROP_WITH_CONTENT[$tag])) {
            $node->parentNode?->removeChild($node);
            return;
        }

        if (!isset(self::ALLOWED_TAGS[$tag])) {
            $this->sanitizeChildren($node);
            if (isset(self::BLOCK_WRAPPER_TAGS[$tag])) {
                $this->unwrapBlock($node);
            } else {
                $this->unwrap($node);
            }
            return;
        }

        $this->sanitizeAttributes($node, $tag);
        $this->sanitizeChildren($node);
    }

    private function sanitizeAttributes(DOMElement $element, string $tag): void
    {
        $href = $tag === 'a' ? trim($element->getAttribute('href')) : '';
        $title = $tag === 'a' ? trim($element->getAttribute('title')) : '';

        while ($element->attributes->length > 0) {
            $attribute = $element->attributes->item(0);
            if ($attribute === null) {
                break;
            }
            $element->removeAttributeNode($attribute);
        }

        if ($tag !== 'a') {
            return;
        }

        if ($this->isSafeLink($href)) {
            $element->setAttribute('href', $href);
            $element->setAttribute('rel', 'noopener noreferrer');
        }
        if ($title !== '') {
            $element->setAttribute('title', $this->cleanAttributeText($title));
        }
    }

    private function isSafeLink(string $href): bool
    {
        if ($href === '' || preg_match('/[\x00-\x1F\x7F]/', $href) === 1) {
            return false;
        }

        $decoded = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($decoded === '' || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
            return false;
        }

        $scheme = parse_url($decoded, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return false;
        }

        return in_array(strtolower($scheme), ['http', 'https', 'mailto'], true);
    }

    private function cleanAttributeText(string $value): string
    {
        return preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
    }

    private function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }
        $parent->removeChild($element);
    }

    private function unwrapBlock(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $document = $element->ownerDocument;
        if ($document === null) {
            $this->unwrap($element);
            return;
        }

        if ($this->hasMeaningfulSibling($element, true)) {
            $parent->insertBefore($document->createElement('br'), $element);
        }
        if ($this->hasMeaningfulSibling($element, false)) {
            $next = $element->nextSibling;
            if ($next !== null) {
                $parent->insertBefore($document->createElement('br'), $next);
            } else {
                $parent->appendChild($document->createElement('br'));
            }
        }
        $this->unwrap($element);
    }

    private function hasMeaningfulSibling(DOMNode $node, bool $before): bool
    {
        $sibling = $before ? $node->previousSibling : $node->nextSibling;
        while ($sibling !== null) {
            if ($sibling instanceof DOMText) {
                if (trim($sibling->nodeValue ?? '') !== '') {
                    return true;
                }
                $sibling = $before ? $sibling->previousSibling : $sibling->nextSibling;
                continue;
            }
            if ($sibling instanceof DOMElement) {
                return strtolower($sibling->tagName) !== 'br';
            }
            $sibling = $before ? $sibling->previousSibling : $sibling->nextSibling;
        }
        return false;
    }

    private function normalizeChildren(DOMNode $parent, bool $preserveWhitespace): void
    {
        $child = $parent->firstChild;
        while ($child !== null) {
            $next = $child->nextSibling;
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                $childPreserve = $preserveWhitespace || $tag === 'pre' || $tag === 'code';
                $this->normalizeChildren($child, $childPreserve);
            } elseif ($child instanceof DOMText) {
                $this->normalizeTextNode($child, $parent, $preserveWhitespace);
            }
            $child = $next;
        }
    }

    private function normalizeTextNode(DOMText $node, DOMNode $parent, bool $preserveWhitespace): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $node->nodeValue ?? '');
        if ($preserveWhitespace) {
            if ($text !== ($node->nodeValue ?? '')) {
                $node->nodeValue = $text;
            }
            return;
        }

        $previous = $node->previousSibling;
        $next = $node->nextSibling;
        $afterBr = $previous instanceof DOMElement && strtolower($previous->tagName) === 'br';
        $beforeBr = $next instanceof DOMElement && strtolower($next->tagName) === 'br';

        if ($afterBr) {
            $text = ltrim($text, "\n");
        }
        if ($beforeBr) {
            $text = rtrim($text, "\n");
        }
        if ($text === '') {
            $parent->removeChild($node);
            return;
        }

        if (trim($text) === '') {
            if ($afterBr || $beforeBr || $this->isAtBlockBoundary($node)) {
                $parent->removeChild($node);
                return;
            }
            $node->nodeValue = preg_match('/\n/', $text) === 1 ? ' ' : $text;
            return;
        }

        if (!str_contains($text, "\n")) {
            $node->nodeValue = $text;
            return;
        }

        $text = trim($text, "\n");
        if ($text === '') {
            $parent->removeChild($node);
            return;
        }
        $lines = explode("\n", $text);
        $node->nodeValue = $lines[0];
        $anchor = $node;
        $document = $node->ownerDocument;
        if ($document === null) {
            return;
        }
        for ($index = 1, $count = count($lines); $index < $count; $index++) {
            $br = $document->createElement('br');
            if ($anchor->nextSibling !== null) {
                $parent->insertBefore($br, $anchor->nextSibling);
            } else {
                $parent->appendChild($br);
            }
            $anchor = $br;
            if ($lines[$index] !== '') {
                $line = $document->createTextNode($lines[$index]);
                if ($anchor->nextSibling !== null) {
                    $parent->insertBefore($line, $anchor->nextSibling);
                } else {
                    $parent->appendChild($line);
                }
                $anchor = $line;
            }
        }
    }

    private function isAtBlockBoundary(DOMNode $node): bool
    {
        $parent = $node->parentNode;
        if ($parent instanceof DOMElement) {
            $parentTag = strtolower($parent->tagName);
            if ($parentTag === 'ul' || $parentTag === 'ol') {
                return true;
            }
        }
        $previous = $node->previousSibling;
        $next = $node->nextSibling;
        $previousBlock = $previous === null || ($previous instanceof DOMElement && $this->isBlockTag(strtolower($previous->tagName)));
        $nextBlock = $next === null || ($next instanceof DOMElement && $this->isBlockTag(strtolower($next->tagName)));
        return $previousBlock && $nextBlock;
    }

    private function isBlockTag(string $tag): bool
    {
        return in_array($tag, ['p', 'ul', 'ol', 'li', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'br'], true);
    }

    /**
     * Convert sanitized rich HTML into readable plain text with preserved line breaks.
     */
    public function toPlainText(string $html): string
    {
        $clean = $this->sanitize($html);
        if ($clean === '') {
            return '';
        }
        $parsed = $this->parseFragment($clean);
        if ($parsed === null) {
            return '';
        }
        [, $root] = $parsed;
        $text = $this->plainTextChildren($root);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function plainTextChildren(DOMNode $parent): string
    {
        $result = '';
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText) {
                $result .= $child->nodeValue ?? '';
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'br') {
                $result .= "\n";
            } elseif ($tag === 'pre') {
                $result .= "\n" . ($child->textContent ?? '') . "\n";
            } elseif (in_array($tag, ['p', 'h1', 'h2', 'h3', 'blockquote'], true)) {
                $content = $this->plainTextChildren($child);
                if ($content !== '') {
                    $result .= "\n" . $content . "\n";
                }
            } elseif ($tag === 'ul' || $tag === 'ol') {
                $index = 0;
                $lines = '';
                foreach ($child->childNodes as $item) {
                    if (!$item instanceof DOMElement || strtolower($item->tagName) !== 'li') {
                        continue;
                    }
                    $index++;
                    $content = trim($this->plainTextChildren($item));
                    $marker = $tag === 'ol' ? $index . '. ' : '• ';
                    $lines .= "\n" . $marker . $content;
                }
                if ($lines !== '') {
                    $result .= $lines . "\n";
                }
            } else {
                $result .= $this->plainTextChildren($child);
            }
        }
        return $result;
    }

    /**
     * Convert sanitized rich HTML into readable Markdown/plain text for MCP.
     */
    public function toMarkdown(string $html): string
    {
        $clean = $this->sanitize($html);
        if ($clean === '') {
            return '';
        }
        $parsed = $this->parseFragment($clean);
        if ($parsed === null) {
            return '';
        }
        [, $root] = $parsed;
        $markdown = $this->markdownBlocks($root);
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = preg_replace('/[ \t]+\n/', "\n", $markdown) ?? $markdown;
        $markdown = preg_replace('/\n{3,}/', "\n\n", $markdown) ?? $markdown;

        return trim($markdown);
    }

    private function markdownBlocks(DOMNode $parent): string
    {
        $parts = [];
        $inline = '';
        $flush = function () use (&$parts, &$inline): void {
            $trimmed = trim($inline, "\n");
            if (trim($trimmed) !== '') {
                $parts[] = $trimmed;
            }
            $inline = '';
        };

        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText) {
                $inline .= $this->escapeMarkdownText($child->nodeValue ?? '');
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['p', 'h1', 'h2', 'h3', 'blockquote', 'pre', 'ul', 'ol'], true)) {
                $flush();
                $block = $this->markdownBlockElement($child, $tag);
                if ($block !== '') {
                    $parts[] = $block;
                }
                continue;
            }
            $inline .= $this->markdownInlineElement($child, $tag);
        }
        $flush();

        return implode("\n\n", $parts);
    }

    private function markdownBlockElement(DOMElement $element, string $tag): string
    {
        if ($tag === 'p') {
            return trim($this->markdownInlineChildren($element), "\n");
        }
        if (in_array($tag, ['h1', 'h2', 'h3'], true)) {
            $content = trim($this->markdownInlineChildren($element), "\n");
            return $content === '' ? '' : str_repeat('#', (int) substr($tag, 1)) . ' ' . $content;
        }
        if ($tag === 'blockquote') {
            $content = $this->markdownBlocks($element);
            if ($content === '') {
                return '';
            }
            $lines = explode("\n", $content);
            return implode("\n", array_map(
                static fn (string $line): string => $line === '' ? '>' : '> ' . $line,
                $lines,
            ));
        }
        if ($tag === 'pre') {
            $content = $element->textContent ?? '';
            $longest = 0;
            if (preg_match_all('/`+/', $content, $matches) !== false) {
                foreach ($matches[0] as $run) {
                    $longest = max($longest, strlen($run));
                }
            }
            $fence = str_repeat('`', max(3, $longest + 1));
            return $fence . "\n" . $content . "\n" . $fence;
        }
        if ($tag === 'ul' || $tag === 'ol') {
            $lines = [];
            $index = 0;
            foreach ($element->childNodes as $child) {
                if (!$child instanceof DOMElement || strtolower($child->tagName) !== 'li') {
                    continue;
                }
                $index++;
                $content = trim($this->markdownBlocks($child));
                if ($content === '') {
                    continue;
                }
                $content = str_replace("\n", "\n  ", $content);
                $prefix = $tag === 'ol' ? $index . '. ' : '- ';
                $lines[] = $prefix . $content;
            }
            return implode("\n", $lines);
        }
        return '';
    }

    private function markdownInlineChildren(DOMNode $parent): string
    {
        $result = '';
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText) {
                $result .= $this->escapeMarkdownText($child->nodeValue ?? '');
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            $result .= $this->markdownInlineElement($child, $tag);
        }
        return $result;
    }

    private function markdownInlineElement(DOMElement $element, string $tag): string
    {
        if ($tag === 'br') {
            return "\n";
        }
        if ($tag === 'strong' || $tag === 'b') {
            $inner = $this->markdownInlineChildren($element);
            return $inner === '' ? '' : '**' . $inner . '**';
        }
        if ($tag === 'em' || $tag === 'i') {
            $inner = $this->markdownInlineChildren($element);
            return $inner === '' ? '' : '*' . $inner . '*';
        }
        if ($tag === 's') {
            $inner = $this->markdownInlineChildren($element);
            return $inner === '' ? '' : '~~' . $inner . '~~';
        }
        if ($tag === 'u') {
            return $this->markdownInlineChildren($element);
        }
        if ($tag === 'code') {
            $content = $element->textContent ?? '';
            if ($content === '') {
                return '';
            }
            $longest = 0;
            if (preg_match_all('/`+/', $content, $matches) !== false) {
                foreach ($matches[0] as $run) {
                    $longest = max($longest, strlen($run));
                }
            }
            $ticks = str_repeat('`', $longest + 1);
            return $ticks . $content . $ticks;
        }
        if ($tag === 'a') {
            $inner = $this->markdownInlineChildren($element);
            $href = trim($element->getAttribute('href'));
            if ($inner === '') {
                return '';
            }
            if ($href === '' || !$this->isSafeLink($href)) {
                return $inner;
            }
            return '[' . $inner . '](' . $this->escapeMarkdownUrl($href) . ')';
        }
        if (in_array($tag, ['p', 'h1', 'h2', 'h3', 'blockquote', 'pre', 'ul', 'ol'], true)) {
            return $this->markdownBlockElement($element, $tag);
        }
        return $this->markdownInlineChildren($element);
    }

    private function escapeMarkdownUrl(string $url): string
    {
        return str_replace([' ', "\n", "\r", "\t", '(', ')'], ['%20', '', '', '', '%28', '%29'], $url);
    }

    private function escapeMarkdownText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace('`', '\\`', $text);
        $text = str_replace('*', '\\*', $text);
        $text = str_replace('~~', '\\~\\~', $text);
        $text = preg_replace_callback('/\[(?=[^\]]*\]\()/', static fn (): string => '\\[', $text) ?? $text;
        $text = preg_replace_callback(
            '/^([ \t]*)(#{1,3})(?=\s)/m',
            static fn (array $match): string => $match[1] . '\\' . $match[2],
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/^([ \t]*)([-+])(?=\s)/m',
            static fn (array $match): string => $match[1] . '\\' . $match[2],
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/^([ \t]*)(\d+)([.)])(?=\s)/m',
            static fn (array $match): string => $match[1] . $match[2] . '\\' . $match[3],
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/^([ \t]*)>/m',
            static fn (array $match): string => $match[1] . '\\>',
            $text,
        ) ?? $text;
        return preg_replace_callback(
            '/<(?=(?:p|br|strong|b|em|i|u|s|blockquote|pre|code|ul|ol|li|a|h[1-3]|script|style|iframe|object|embed|svg|math|form|input|button|textarea|select|option|link|meta|base|video|audio|source|canvas)\b)/i',
            static fn (): string => '\\<',
            $text,
        ) ?? $text;
    }

    private function looksLikeMarkdown(string $value): bool
    {
        foreach ([
            '/^(`{3,}|~{3,})/m',
            '/^#{1,3}\s+\S/m',
            '/^[-*+]\s+\S/m',
            '/^\d+[.)]\s+\S/m',
            '/^>\s?\S/m',
            '/\*\*(?=\S).+?(?<=\S)\*\*/s',
            '/(?<!\*)\*(?!\s)[^*\n]+?(?<!\s)\*(?!\*)/',
            '/~~(?=\S).+?(?<=\S)~~/s',
            '/(?<!`)`[^`\n]+`(?!`)/',
            '/\[[^\]]+\]\([^)\s]+\)/',
            '/\\\\(?:[\\\\`*_{}\[\]()#+\-.!~<>])/',
        ] as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }
        return false;
    }

    public function fromMarkdown(string $markdown): string
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = trim($markdown);
        if ($markdown === '') {
            return '';
        }
        $lines = explode("\n", $markdown);
        $blocks = [];
        $paragraph = [];

        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if (preg_match('/^(`{3,}|~{3,})/', $line, $fenceMatch) === 1) {
                $this->flushMarkdownParagraph($blocks, $paragraph);
                $fence = $fenceMatch[1];
                $fenceChar = $fence[0];
                $fenceLength = strlen($fence);
                $code = [];
                $i++;
                while ($i < $count) {
                    if (preg_match('/^' . preg_quote($fenceChar, '/') . '{' . $fenceLength . ',}\s*$/D', $lines[$i]) === 1) {
                        $i++;
                        break;
                    }
                    $code[] = $lines[$i];
                    $i++;
                }
                $i--;
                $blocks[] = '<pre><code>' . $this->escapeHtmlText(implode("\n", $code)) . '</code></pre>';
                continue;
            }
            if (trim($line) === '') {
                $this->flushMarkdownParagraph($blocks, $paragraph);
                continue;
            }
            if (preg_match('/^(#{1,3})\s+(.+)$/D', $line, $match) === 1) {
                $this->flushMarkdownParagraph($blocks, $paragraph);
                $level = strlen($match[1]);
                $blocks[] = '<h' . $level . '>' . $this->inlineMarkdown($match[2]) . '</h' . $level . '>';
                continue;
            }
            if (preg_match('/^>\s?(.*)$/D', $line, $match) === 1) {
                $this->flushMarkdownParagraph($blocks, $paragraph);
                $quote = [];
                while ($i < $count && preg_match('/^>\s?(.*)$/D', $lines[$i], $quoteMatch) === 1) {
                    $quote[] = $this->inlineMarkdown($quoteMatch[1]);
                    $i++;
                }
                $i--;
                $blocks[] = '<blockquote><p>' . implode('<br>', $quote) . '</p></blockquote>';
                continue;
            }
            if (preg_match('/^[-*+]\s+(.*)$/D', $line, $match) === 1) {
                $this->flushMarkdownParagraph($blocks, $paragraph);
                $items = [];
                while ($i < $count && preg_match('/^[-*+]\s+(.*)$/D', $lines[$i], $itemMatch) === 1) {
                    $items[] = '<li>' . $this->inlineMarkdown($itemMatch[1]) . '</li>';
                    $i++;
                }
                $i--;
                $blocks[] = '<ul>' . implode('', $items) . '</ul>';
                continue;
            }
            if (preg_match('/^\d+[.)]\s+(.*)$/D', $line, $match) === 1) {
                $this->flushMarkdownParagraph($blocks, $paragraph);
                $items = [];
                while ($i < $count && preg_match('/^\d+[.)]\s+(.*)$/D', $lines[$i], $itemMatch) === 1) {
                    $items[] = '<li>' . $this->inlineMarkdown($itemMatch[1]) . '</li>';
                    $i++;
                }
                $i--;
                $blocks[] = '<ol>' . implode('', $items) . '</ol>';
                continue;
            }
            $paragraph[] = $line;
        }
        $this->flushMarkdownParagraph($blocks, $paragraph);

        return $this->sanitize(implode('', $blocks));
    }

    /**
     * @param list<string> $blocks
     * @param list<string> $paragraph
     */
    private function flushMarkdownParagraph(array &$blocks, array &$paragraph): void
    {
        if ($paragraph === []) {
            return;
        }
        $rendered = array_map(fn (string $line): string => $this->inlineMarkdown($line), $paragraph);
        $blocks[] = '<p>' . implode('<br>', $rendered) . '</p>';
        $paragraph = [];
    }

    private function inlineMarkdown(string $text, bool $allowLinks = true): string
    {
        if ($text === '') {
            return '';
        }
        $tokens = [];
        $store = function (string $html) use (&$tokens): string {
            $key = "\x1A" . count($tokens) . "\x1A";
            $tokens[$key] = $html;
            return $key;
        };

        $text = preg_replace_callback(
            '/\\\\([\\\\`*_{}\[\]()#+\-.!~<>])/',
            fn (array $match): string => $store($this->escapeHtmlText($match[1])),
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/(?<!`)`([^`\n]+)`(?!`)/',
            fn (array $match): string => $store('<code>' . $this->escapeHtmlText($match[1]) . '</code>'),
            $text,
        ) ?? $text;
        if ($allowLinks) {
            $text = preg_replace_callback(
                '/\[([^\]]+)\]\(([^)\s]+)\)/',
                function (array $match) use ($store): string {
                    $label = $this->inlineMarkdown($match[1], false);
                    return $store('<a href="' . $this->escapeHtmlText($match[2]) . '">' . $label . '</a>');
                },
                $text,
            ) ?? $text;
        }

        $text = $this->escapeHtmlText($text);
        $text = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/su', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<!\*)\*(?!\s)([^*\n]+?)(?<!\s)\*(?!\*)/u', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/u', '<s>$1</s>', $text) ?? $text;

        return $tokens === [] ? $text : strtr($text, $tokens);
    }

    private function escapeHtmlText(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
