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
        $languageClass = $tag === 'code' ? $this->safeLanguageClass($element->getAttribute('class')) : '';

        while ($element->attributes->length > 0) {
            $attribute = $element->attributes->item(0);
            if ($attribute === null) {
                break;
            }
            $element->removeAttributeNode($attribute);
        }

        if ($tag === 'code' && $languageClass !== '') {
            $element->setAttribute('class', $languageClass);
            return;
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

    private function safeLanguageClass(string $value): string
    {
        $value = str_replace(["\t", "\n", "\r"], ' ', $value);
        foreach (explode(' ', $value) as $class) {
            if (!str_starts_with($class, 'language-')) {
                continue;
            }
            $suffix = substr($class, 9);
            $allowed = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_+-';
            if ($suffix !== '' && strlen($suffix) <= 40 && strspn($suffix, $allowed) === strlen($suffix)) {
                return $class;
            }
        }
        return '';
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
}
