<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * TASK-100, ADR-0043: the little HTML the responsible declaration may carry.
 *
 * The result is written again from a closed list (p, br, strong, em, ul, ol,
 * li and absolute links), never copied from the input, so it is safe to print
 * as it is. Omeka's purifier is not used: an administrator can switch it off,
 * and it lets through much more than a declaration needs.
 *
 * `clean()` of a cleaned text gives the same text: the version of the
 * declaration depends on it.
 */
final class DeclarationHtml
{
    /** A text with none of these is plain text, as ADR-0040 stored it. */
    private const HTML =
        '~</?(?:p|br|strong|b|em|i|u|s|ul|ol|li|a|div|span|h[1-6]|blockquote|pre|table)(?:\s[^<>]*)?/?>~i';

    private const BLOCKS = [
        'p', 'div', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'section', 'article',
        'header', 'footer', 'main', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'dl', 'dt', 'dd', 'hr',
    ];

    /** Dropped with everything inside. */
    private const DROPPED = [
        'script', 'style', 'template', 'noscript', 'iframe', 'object', 'embed', 'svg', 'math', 'textarea', 'select',
        'title', 'head',
    ];

    public static function isHtml(string $text): bool
    {
        return 1 === preg_match(self::HTML, $text);
    }

    /** The text to store: plain text as it is, HTML with only what is allowed. */
    public static function clean(string $text): string
    {
        return self::isHtml($text) ? self::render(self::blocks(self::parse($text))) : $text;
    }

    /** What the forms print, already safe; plain text keeps its line breaks. */
    public static function toHtml(string $text): string
    {
        if ('' === $text || self::isHtml($text)) {
            return self::clean($text);
        }
        return '<p>' . str_replace("\n", '<br>', self::escape($text)) . '</p>';
    }

    /** The same words without markup: the numbers of the lists and the address of the links are written out. */
    public static function toText(string $text): string
    {
        return self::isHtml($text)
            ? implode("\n", self::lines(self::parse(self::clean($text))))
            : $text;
    }

    private static function parse(string $html): \DOMNode
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Control characters have no use here, and a NUL would cut the text.
        $html = (string) preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F]~', '', mb_scrub($html, 'UTF-8'));
        $document->loadHTML('<?xml encoding="UTF-8"><html><body><div>' . $html . '</div></body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        // Not the body: what follows a stray closing tag is left outside it.
        return $document->documentElement ?? $document;
    }

    /**
     * The paragraphs and lists of a node, in order. Text outside a block makes its own paragraph.
     *
     * @return list<array{0:'p'|'list', 1:string}>
     */
    private static function blocks(\DOMNode $node): array
    {
        $blocks = [];
        $inline = '';
        $flush = static function () use (&$blocks, &$inline): void {
            $html = self::tidy($inline);
            if ('' !== $html) {
                $blocks[] = ['p', $html];
            }
            $inline = '';
        };
        foreach ($node->childNodes as $child) {
            if (!self::hasBlock($child)) {
                $inline .= self::inline($child);
                continue;
            }
            $flush();
            if (in_array($child->nodeName, ['ul', 'ol'], true)) {
                $list = self::list($child);
                if ('' !== $list) {
                    $blocks[] = ['list', $list];
                }
            } else {
                array_push($blocks, ...self::blocks($child));
            }
        }
        $flush();
        return $blocks;
    }

    /** @param list<array{0:'p'|'list', 1:string}> $blocks */
    private static function render(array $blocks): string
    {
        return implode('', array_map(
            static fn (array $block): string => 'p' === $block[0] ? "<p>{$block[1]}</p>" : $block[1],
            $blocks
        ));
    }

    private static function list(\DOMNode $list): string
    {
        $items = '';
        foreach ($list->childNodes as $child) {
            if ($child instanceof \DOMElement && 'li' !== $child->nodeName) {
                // A list directly inside a list: it goes in an item of its own.
                $holder = $child->ownerDocument->createElement('div');
                $holder->appendChild($child->cloneNode(true));
                $child = $holder;
            }
            $item = '';
            $last = null;
            foreach (self::blocks($child) as [$kind, $html]) {
                $item .= ('p' === $kind && 'p' === $last ? '<br>' : '') . $html;
                $last = $kind;
            }
            $items .= '' === $item ? '' : "<li>{$item}</li>";
        }
        if ('' === $items) {
            return '';
        }
        $start = 'ol' === $list->nodeName ? self::start($list) : 1;
        return "<{$list->nodeName}" . (1 === $start ? '' : " start=\"{$start}\"") . ">{$items}</{$list->nodeName}>";
    }

    private static function start(\DOMNode $list): int
    {
        $start = $list instanceof \DOMElement ? $list->getAttribute('start') : '';
        return 1 === preg_match('~^[1-9]\d{0,3}$~', $start) ? (int) $start : 1;
    }

    private static function inline(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return self::escape((string) preg_replace('~[ \t\r\n]+~', ' ', $node->data));
        }
        if (!$node instanceof \DOMElement || in_array($node->nodeName, self::DROPPED, true)) {
            return '';
        }
        if ('br' === $node->nodeName) {
            return '<br>';
        }
        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= self::inline($child);
        }
        if ('' === self::tidy($inner)) {
            return $inner;
        }
        switch ($node->nodeName) {
            case 'strong':
            case 'b':
                return "<strong>{$inner}</strong>";
            case 'em':
            case 'i':
                return "<em>{$inner}</em>";
            case 'a':
                $href = trim($node->getAttribute('href'));
                if (1 !== preg_match('~^(?:https?://|mailto:)[^\s]+$~iu', $href)) {
                    return $inner;
                }
                $href = self::escape($href);
                return "<a href=\"{$href}\" target=\"_blank\" rel=\"noopener noreferrer\">{$inner}</a>";
            default:
                return $inner;
        }
    }

    /** Spaces and line breaks at the ends say nothing; a paragraph with only those is not one. */
    private static function tidy(string $html): string
    {
        $html = (string) preg_replace(['~ *<br> *~', '~ {2,}~'], ['<br>', ' '], $html);
        $html = (string) preg_replace('~^(?: |<br>|\x{A0})+|(?: |<br>|\x{A0})+$~u', '', $html);
        return $html;
    }

    private static function hasBlock(\DOMNode $node): bool
    {
        if (!$node instanceof \DOMElement || in_array($node->nodeName, self::DROPPED, true)) {
            return false;
        }
        if (in_array($node->nodeName, self::BLOCKS, true)) {
            return true;
        }
        foreach ($node->childNodes as $child) {
            if (self::hasBlock($child)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> the lines of a node that clean() wrote */
    private static function lines(\DOMNode $node): array
    {
        $lines = [];
        $text = '';
        foreach ($node->childNodes as $child) {
            if (!self::hasBlock($child)) {
                $text .= self::words($child);
                continue;
            }
            if ('' !== $text) {
                array_push($lines, ...explode("\n", $text));
                $text = '';
            }
            if (!in_array($child->nodeName, ['ul', 'ol'], true)) {
                array_push($lines, ...self::lines($child));
                continue;
            }
            $number = self::start($child);
            foreach ($child->childNodes as $item) {
                $mark = 'ol' === $child->nodeName ? $number++ . '. ' : '- ';
                foreach (self::lines($item) as $index => $line) {
                    $lines[] = (0 === $index ? $mark : str_repeat(' ', strlen($mark))) . $line;
                }
            }
        }
        return '' === $text ? $lines : [...$lines, ...explode("\n", $text)];
    }

    private static function words(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return $node->data;
        }
        if ('br' === $node->nodeName) {
            return "\n";
        }
        $words = '';
        foreach ($node->childNodes as $child) {
            $words .= self::words($child);
        }
        $href = $node instanceof \DOMElement ? $node->getAttribute('href') : '';
        return in_array($href, ['', $words, 'mailto:' . $words], true) ? $words : "{$words} ({$href})";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
