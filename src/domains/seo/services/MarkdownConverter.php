<?php

namespace pragmatic\webtoolkit\domains\seo\services;

/**
 * Turns a rendered HTML page into compact Markdown for AI agents: the page's own
 * content (title, text, links, images with their descriptions, tables), without
 * menus, scripts, styles or layout code.
 */
class MarkdownConverter
{
    /** Elements that never carry page content. */
    private const SKIPPED_TAGS = [
        'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'embed',
        'nav', 'form', 'button', 'select', 'input', 'textarea', 'dialog', 'link', 'meta', 'head',
    ];

    /** Page chrome, skipped only when the whole body is converted (no main or article element). */
    private const CHROME_TAGS = ['header', 'footer'];

    private const BLOCK_TAGS = [
        'div', 'section', 'article', 'main', 'aside', 'figure', 'figcaption', 'address', 'details',
        'summary', 'dl', 'dt', 'dd', 'body', 'header', 'footer', 'picture', 'video', 'audio',
    ];

    private string $baseUrl = '';
    private bool $skipChrome = false;

    /**
     * Converts a full HTML document.
     *
     * @param string $html The rendered page.
     * @param string $pageUrl Absolute URL of the page, used to make links and images absolute.
     * @param array{published?:string,modified?:string} $dates Dates known from the page's element,
     *     which take precedence over the article meta tags.
     * @return array{markdown:string,title:string,description:string,canonical:string,language:string,alternates:array<string,string>}
     */
    public function convert(string $html, string $pageUrl, array $dates = []): array
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($doc);
        $canonical = $this->attr($xpath, '//link[@rel="canonical"]/@href');
        $this->baseUrl = $canonical !== '' ? $canonical : $pageUrl;
        $canonical = $canonical !== '' ? $this->absolutize($canonical) : $pageUrl;

        $title = $this->attr($xpath, '//meta[@property="og:title"]/@content');
        if ($title === '') {
            $title = trim((string)($xpath->query('//title')->item(0)?->textContent ?? ''));
        }
        $description = $this->attr($xpath, '//meta[@name="description"]/@content');
        $language = $this->attr($xpath, '//html/@lang');
        $published = ($dates['published'] ?? '') ?: $this->attr($xpath, '//meta[@property="article:published_time"]/@content');
        $modified = ($dates['modified'] ?? '') ?: $this->attr($xpath, '//meta[@property="article:modified_time"]/@content');
        $author = $this->attr($xpath, '//meta[@property="article:author"]/@content')
            ?: $this->attr($xpath, '//meta[@name="author"]/@content');

        // Other language versions, as the page announces them with hreflang.
        $alternates = [];
        foreach ($xpath->query('//link[@rel="alternate"][@hreflang][@href]') ?: [] as $link) {
            if (!$link instanceof \DOMElement) {
                continue;
            }
            $hreflang = trim($link->getAttribute('hreflang'));
            $href = $this->absolutize(trim($link->getAttribute('href')));
            if ($hreflang !== '' && $href !== '' && $href !== $canonical && !isset($alternates[$hreflang])) {
                $alternates[$hreflang] = $href;
            }
        }

        $root = $xpath->query('//main')->item(0)
            ?? $xpath->query('//*[@role="main"]')->item(0)
            ?? $xpath->query('//article')->item(0);
        $this->skipChrome = $root === null;
        $root ??= $xpath->query('//body')->item(0);

        $body = $root instanceof \DOMNode ? $this->normalize($this->renderChildren($root)) : '';

        $front = ["---"];
        $fields = [
            'title' => $title,
            'url' => $canonical,
            'description' => $description,
            'language' => $language,
            'published' => $published,
            'modified' => $modified,
            'author' => $author,
        ];
        foreach ($fields as $key => $value) {
            if ($value !== '') {
                $front[] = $key . ': ' . $this->yamlScalar($value);
            }
        }
        if ($alternates !== []) {
            $front[] = 'alternates:';
            foreach ($alternates as $hreflang => $href) {
                $front[] = '  ' . $this->yamlScalar($hreflang) . ': ' . $this->yamlScalar($href);
            }
        }
        $front[] = '---';

        return [
            'markdown' => implode("\n", $front) . "\n\n" . $body . "\n",
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'language' => $language,
            'alternates' => $alternates,
        ];
    }

    private function renderChildren(\DOMNode $node, bool $pre = false): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->render($child, $pre);
        }

        return $out;
    }

    private function render(\DOMNode $node, bool $pre = false): string
    {
        if ($node instanceof \DOMText) {
            $text = (string)$node->nodeValue;
            return $pre ? $text : (string)preg_replace('/\s+/u', ' ', $text);
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if ($this->isSkipped($node, $tag)) {
            return '';
        }

        switch ($tag) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $text = $this->inline($node);
                return $text === '' ? '' : "\n\n" . str_repeat('#', (int)$tag[1]) . ' ' . $text . "\n\n";
            case 'p':
                $text = trim($this->renderChildren($node));
                return $text === '' ? '' : "\n\n" . $text . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'strong':
            case 'b':
                return $this->wrap($this->renderChildren($node), '**');
            case 'em':
            case 'i':
                return $this->wrap($this->renderChildren($node), '_');
            case 'code':
                return $this->wrap($node->textContent, '`');
            case 'pre':
                return "\n\n```\n" . rtrim($node->textContent) . "\n```\n\n";
            case 'a':
                return $this->link($node);
            case 'img':
                return $this->image($node);
            case 'ul':
            case 'ol':
                return $this->listBlock($node, $tag === 'ol');
            case 'blockquote':
                $text = $this->normalize($this->renderChildren($node));
                return $text === '' ? '' : "\n\n" . preg_replace('/^/m', '> ', $text) . "\n\n";
            case 'table':
                return $this->table($node);
        }

        $content = $this->renderChildren($node);
        if (in_array($tag, self::BLOCK_TAGS, true)) {
            $content = trim($content);
            return $content === '' ? '' : "\n\n" . $content . "\n\n";
        }

        return $content;
    }

    private function isSkipped(\DOMElement $node, string $tag): bool
    {
        if (in_array($tag, self::SKIPPED_TAGS, true)) {
            return true;
        }
        if ($this->skipChrome && in_array($tag, self::CHROME_TAGS, true)) {
            return true;
        }
        if ($node->hasAttribute('hidden') || strtolower($node->getAttribute('aria-hidden')) === 'true') {
            return true;
        }
        $role = strtolower($node->getAttribute('role'));
        if (in_array($role, ['navigation', 'dialog', 'alertdialog', 'banner', 'contentinfo', 'search'], true)) {
            return true;
        }
        if ($this->skipChrome && preg_match('/cookie|consent/i', $node->getAttribute('id') . ' ' . $node->getAttribute('class'))) {
            return true;
        }

        return (bool)preg_match('/display\s*:\s*none/i', $node->getAttribute('style'));
    }

    private function inline(\DOMNode $node): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $this->renderChildren($node)));
    }

    private function wrap(string $text, string $marker): string
    {
        $trimmed = trim((string)preg_replace('/\s+/u', ' ', $text));
        if ($trimmed === '') {
            return $text;
        }
        $lead = preg_match('/^\s/u', $text) ? ' ' : '';
        $trail = preg_match('/\s$/u', $text) ? ' ' : '';

        return $lead . $marker . $trimmed . $marker . $trail;
    }

    private function link(\DOMElement $node): string
    {
        $text = $this->inline($node);
        $href = trim($node->getAttribute('href'));
        if ($text === '') {
            return '';
        }
        if ($href === '' || str_starts_with($href, '#') || preg_match('/^javascript:/i', $href)) {
            return $text;
        }

        return '[' . $text . '](' . $this->absolutize($href) . ')';
    }

    private function image(\DOMElement $node): string
    {
        $src = trim($node->getAttribute('src'));
        if ($src === '' || str_starts_with($src, 'data:')) {
            $src = trim($node->getAttribute('data-src'));
        }
        if ($src === '' || str_starts_with($src, 'data:')) {
            return '';
        }
        $alt = trim((string)preg_replace('/\s+/u', ' ', $node->getAttribute('alt')));

        return '![' . str_replace(['[', ']'], ['(', ')'], $alt) . '](' . $this->absolutize($src) . ')';
    }

    private function listBlock(\DOMElement $node, bool $ordered): string
    {
        $items = [];
        $index = 1;
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement || strtolower($child->tagName) !== 'li' || $this->isSkipped($child, 'li')) {
                continue;
            }
            $text = $this->normalize($this->renderChildren($child));
            if ($text === '') {
                continue;
            }
            // Nested lists sit right under their item.
            $text = (string)preg_replace('/\n\n(?=(?:- |\d+\. ))/', "\n", $text);
            $marker = $ordered ? ($index++) . '. ' : '- ';
            $indent = str_repeat(' ', strlen($marker));
            $lines = explode("\n", $text);
            $first = array_shift($lines);
            $rest = array_map(static fn(string $line): string => $line === '' ? '' : $indent . $line, $lines);
            $items[] = $marker . $first . ($rest !== [] ? "\n" . implode("\n", $rest) : '');
        }

        return $items === [] ? '' : "\n\n" . implode("\n", $items) . "\n\n";
    }

    private function table(\DOMElement $node): string
    {
        $rows = [];
        foreach ((new \DOMXPath($node->ownerDocument))->query('.//tr', $node) as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\|', $this->inline($cell));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            return '';
        }

        $width = max(array_map('count', $rows));
        $lines = [];
        foreach ($rows as $i => $cells) {
            $cells = array_pad($cells, $width, '');
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
            if ($i === 0) {
                $lines[] = '|' . str_repeat(' --- |', $width);
            }
        }

        return "\n\n" . implode("\n", $lines) . "\n\n";
    }

    /**
     * Tidies whitespace outside code blocks: no indentation left over from the HTML source,
     * no trailing spaces and at most one blank line in a row.
     */
    private function normalize(string $markdown): string
    {
        $lines = explode("\n", $markdown);
        $inFence = false;
        foreach ($lines as $i => $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $inFence = !$inFence;
                $lines[$i] = ltrim($line);
                continue;
            }
            if ($inFence) {
                continue;
            }
            $line = rtrim($line);
            // Keep indentation of nested list items and their continuation lines.
            if (!(preg_match('/^ {2,}\S/', $line) && $this->followsListItem($lines, $i))) {
                $line = ltrim($line);
            }
            $lines[$i] = $line;
        }

        return trim((string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * @param string[] $lines
     */
    private function followsListItem(array $lines, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $line = $lines[$i];
            if (trim($line) === '') {
                return false;
            }
            if (preg_match('/^\s*(?:- |\d+\. )/', $line)) {
                return true;
            }
        }

        return false;
    }

    private function absolutize(string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $url;
        }
        $base = parse_url($this->baseUrl);
        $scheme = $base['scheme'] ?? 'https';
        $host = isset($base['host']) ? $scheme . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') : '';
        if (str_starts_with($url, '//')) {
            return $scheme . ':' . $url;
        }
        if (str_starts_with($url, '/')) {
            return $host . $url;
        }
        $path = $base['path'] ?? '/';
        $dir = str_ends_with($path, '/') ? $path : (dirname($path) === '/' || dirname($path) === '\\' ? '/' : dirname($path) . '/');

        return $host . $dir . $url;
    }

    private function attr(\DOMXPath $xpath, string $query): string
    {
        return trim((string)($xpath->query($query)->item(0)?->nodeValue ?? ''));
    }

    private function yamlScalar(string $value): string
    {
        return '"' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', ' '], $value) . '"';
    }
}
