<?php

declare(strict_types=1);

namespace Taketool\Llms\Converter;

final class HtmlToMarkdown
{
    private const DROPPED_TAGS = [
        'script', 'style', 'img', 'iframe', 'nav', 'form', 'button', 'input', 'select', 'textarea',
        'noscript', 'svg', 'template', 'video', 'audio', 'canvas', 'object',
    ];

    /** @var callable(string): ?string|null */
    private $linkResolver = null;
    private int $headingShift = 0;

    /**
     * @param callable(string): ?string|null $linkResolver
     */
    public function convertDocument(string $document, ?callable $linkResolver = null, int $headingShift = 1): string
    {
        $dom = $this->load($document, false);
        $root = $dom->getElementsByTagName('main')->item(0) ?? $dom->getElementsByTagName('body')->item(0);
        if ($root === null) {
            return '';
        }
        $firstHeading = $root->getElementsByTagName('h1')->item(0);
        $firstHeading?->parentNode?->removeChild($firstHeading);
        return $this->render($root, $linkResolver, $headingShift);
    }

    /**
     * @param callable(string): ?string|null $linkResolver
     */
    public function convert(string $html, ?callable $linkResolver = null, int $headingShift = 0): string
    {
        if (trim(strip_tags($html)) === '') {
            return '';
        }
        $document = $this->load('<div>' . $html . '</div>', true);
        $root = $document->getElementsByTagName('div')->item(0);
        if ($root === null) {
            return '';
        }
        return $this->render($root, $linkResolver, $headingShift);
    }

    /**
     * @param callable(string): ?string|null $linkResolver
     */
    private function render(\DOMNode $root, ?callable $linkResolver, int $headingShift): string
    {
        $this->linkResolver = $linkResolver;
        $this->headingShift = max(0, $headingShift);
        $markdown = $this->renderChildren($root, 0);
        $lines = array_map(rtrim(...), explode("\n", $markdown));
        $markdown = preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '';
        return trim($markdown);
    }

    private function load(string $html, bool $fragment): \DOMDocument
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="utf-8"?>' . $html,
            LIBXML_NONET | LIBXML_HTML_NODEFDTD | ($fragment ? LIBXML_HTML_NOIMPLIED : 0)
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $document;
    }

    private function heading(string $tag, string $content, int $listDepth): string
    {
        if ($this->headingShift === 0 || $listDepth > 0) {
            return $this->block($this->wrap('**', $content));
        }
        $level = min(6, max(2, (int)substr($tag, 1)) + $this->headingShift);
        return $content === '' ? '' : $this->block(str_repeat('#', $level) . ' ' . $content);
    }

    private function renderChildren(\DOMNode $node, int $listDepth): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->renderNode($child, $listDepth);
        }
        return $out;
    }

    private function renderNode(\DOMNode $node, int $listDepth): string
    {
        if ($node instanceof \DOMText) {
            return preg_replace('/[\s\x{00A0}]+/u', ' ', $node->nodeValue ?? '') ?? '';
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROPPED_TAGS, true)) {
            return '';
        }
        return match ($tag) {
            'br' => "\n",
            'hr' => "\n\n---\n\n",
            'p', 'div', 'section', 'article', 'figure', 'figcaption', 'address' => $this->block(trim($this->renderChildren($node, $listDepth))),
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->heading($tag, trim($this->renderChildren($node, $listDepth)), $listDepth),
            'strong', 'b' => $this->wrap('**', $this->renderChildren($node, $listDepth)),
            'em', 'i' => $this->wrap('*', $this->renderChildren($node, $listDepth)),
            'code' => $this->wrap('`', $node->textContent),
            'pre' => $this->block("```\n" . trim($node->textContent) . "\n```"),
            'a' => $this->link($node, $listDepth),
            'ul', 'ol' => $listDepth > 0 ? "\n" . $this->renderList($node, $listDepth) : $this->block($this->renderList($node, $listDepth)),
            'blockquote' => $this->block($this->quote(trim($this->renderChildren($node, $listDepth)))),
            'table' => $this->block($this->renderTable($node)),
            default => $this->renderChildren($node, $listDepth),
        };
    }

    private function block(string $content): string
    {
        return $content === '' ? '' : "\n\n" . $content . "\n\n";
    }

    private function wrap(string $marker, string $content): string
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return $content;
        }
        $leading = $content !== ltrim($content) ? ' ' : '';
        $trailing = $content !== rtrim($content) ? ' ' : '';
        return $leading . $marker . $trimmed . $marker . $trailing;
    }

    private function quote(string $content): string
    {
        $content = preg_replace("/\n{2,}/", "\n\n", $content) ?? $content;
        return implode("\n", array_map(
            static fn(string $line): string => rtrim('> ' . $line),
            explode("\n", $content)
        ));
    }

    private function link(\DOMElement $node, int $listDepth): string
    {
        $text = trim($this->renderChildren($node, $listDepth));
        $href = trim($node->getAttribute('href'));
        if ($href === '' || $text === '') {
            return $text;
        }
        $url = $this->linkResolver !== null ? ($this->linkResolver)($href) : $href;
        if ($url === null || $url === '') {
            return $text;
        }
        return '[' . str_replace(['[', ']'], ['\\[', '\\]'], $text) . '](' . str_replace([' ', ')'], ['%20', '%29'], $url) . ')';
    }

    private function renderList(\DOMElement $list, int $listDepth): string
    {
        $ordered = strtolower($list->tagName) === 'ol';
        $indent = str_repeat('  ', $listDepth);
        $childIndent = str_repeat('  ', $listDepth + 1);
        $number = 1;
        $lines = [];
        foreach ($list->childNodes as $item) {
            if (!$item instanceof \DOMElement || strtolower($item->tagName) !== 'li') {
                continue;
            }
            $marker = $ordered ? ($number++) . '.' : '-';
            $content = trim(preg_replace("/\n{2,}/", "\n", $this->renderChildren($item, $listDepth + 1)) ?? '');
            $itemLines = explode("\n", $content);
            $first = trim((string)array_shift($itemLines));
            $lines[] = $indent . $marker . ' ' . $first;
            foreach ($itemLines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $lines[] = str_starts_with($line, $childIndent) ? $line : $childIndent . trim($line);
            }
        }
        return implode("\n", $lines);
    }

    private function renderTable(\DOMElement $table): string
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\\|', trim(preg_replace('/\s+/u', ' ', $this->renderChildren($cell, 0)) ?? ''));
                }
            }
            if ($cells !== []) {
                $rows[] = '| ' . implode(' | ', $cells) . ' |';
            }
        }
        if ($rows === []) {
            return '';
        }
        $columns = substr_count($rows[0], ' | ') + 1;
        array_splice($rows, 1, 0, ['|' . str_repeat(' --- |', $columns)]);
        return implode("\n", $rows);
    }
}
