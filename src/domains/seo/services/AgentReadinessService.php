<?php

namespace pragmatic\webtoolkit\domains\seo\services;

use Craft;
use craft\elements\Entry;
use craft\models\Site;
use craft\web\Response;
use pragmatic\webtoolkit\domains\seo\fields\SeoFieldValue;
use pragmatic\webtoolkit\PragmaticWebToolkit;
use yii\caching\TagDependency;

/**
 * Prepares the site for AI agents: an llms.txt index, an openapi.json that describes
 * what an agent can request, Markdown versions of pages on the same URL
 * (Accept: text/markdown) and robots.txt rules for AI crawlers.
 */
class AgentReadinessService
{
    public const CACHE_TAG = 'pragmatic-toolkit:seo-agents';

    public const AI_CRAWLERS_ALLOW = 'allow';
    public const AI_CRAWLERS_BLOCK_TRAINING = 'block-training';
    public const AI_CRAWLERS_BLOCK_ALL = 'block-all';

    /** Crawlers that collect content to train models. */
    public const TRAINING_BOTS = [
        'GPTBot',
        'ClaudeBot',
        'Google-Extended',
        'Applebot-Extended',
        'CCBot',
        'meta-externalagent',
        'Bytespider',
    ];

    /** Crawlers for AI search and fetches a user triggers from their assistant. */
    public const SEARCH_AND_USER_BOTS = [
        'OAI-SearchBot',
        'ChatGPT-User',
        'Claude-SearchBot',
        'Claude-User',
        'PerplexityBot',
        'Perplexity-User',
    ];

    private const MARKDOWN_TYPES = ['text/markdown', 'text/x-markdown'];

    /**
     * Whether an Accept header asks for Markdown rather than HTML.
     *
     * Wildcards don't count: an agent has to name text/markdown, and with a higher or equal
     * preference than text/html, so browsers always keep getting HTML.
     */
    public static function prefersMarkdown(?string $accept): bool
    {
        if ($accept === null || trim($accept) === '') {
            return false;
        }

        $markdown = null;
        $html = 0.0;
        $markdownPosition = PHP_INT_MAX;
        $htmlPosition = PHP_INT_MAX;
        foreach (explode(',', strtolower($accept)) as $position => $range) {
            $parts = array_map('trim', explode(';', $range));
            $type = array_shift($parts);
            $q = 1.0;
            foreach ($parts as $param) {
                if (str_starts_with($param, 'q=')) {
                    $q = (float)substr($param, 2);
                }
            }
            if (in_array($type, self::MARKDOWN_TYPES, true) && ($markdown === null || $q > $markdown)) {
                $markdown = $q;
                $markdownPosition = $position;
            } elseif ($type === 'text/html' && $q >= $html) {
                $html = $q;
                $htmlPosition = $position;
            }
        }

        if ($markdown === null || $markdown <= 0.0) {
            return false;
        }

        return $markdown > $html || ($markdown === $html && $markdownPosition < $htmlPosition);
    }

    /**
     * robots.txt groups for AI crawlers, following the site's policy. Empty when every
     * crawler follows the general rules.
     */
    public static function aiCrawlerRules(string $policy): string
    {
        $bots = match ($policy) {
            self::AI_CRAWLERS_BLOCK_TRAINING => self::TRAINING_BOTS,
            self::AI_CRAWLERS_BLOCK_ALL => array_merge(self::TRAINING_BOTS, self::SEARCH_AND_USER_BOTS),
            default => [],
        };
        if ($bots === []) {
            return '';
        }

        $lines = ['# AI crawlers'];
        foreach ($bots as $bot) {
            $lines[] = 'User-agent: ' . $bot;
        }
        $lines[] = 'Disallow: /';

        return implode("\n", $lines);
    }

    public static function sanitizeAiCrawlerPolicy(mixed $value): string
    {
        $value = (string)$value;

        return in_array($value, [self::AI_CRAWLERS_ALLOW, self::AI_CRAWLERS_BLOCK_TRAINING, self::AI_CRAWLERS_BLOCK_ALL], true)
            ? $value
            : self::AI_CRAWLERS_ALLOW;
    }

    /**
     * Lines added to robots.txt for agents: rules for AI crawlers and where the
     * llms.txt and openapi.json files live.
     *
     * @param string $customRules The editor's own robots.txt rules, so their own AI rules win.
     */
    public function robotsTxtLines(int $siteId, string $hostInfo, string $customRules): array
    {
        $settings = PragmaticWebToolkit::$plugin->seoMetaSettings->getSiteSettings($siteId);
        $lines = [];

        $hasOwnAiRules = (bool)preg_match('/^\s*user-agent:\s*(' . implode('|', array_map('preg_quote', array_merge(self::TRAINING_BOTS, self::SEARCH_AND_USER_BOTS))) . ')\s*$/mi', $customRules);
        $rules = $hasOwnAiRules ? '' : self::aiCrawlerRules((string)$settings['aiCrawlers']);
        if ($rules !== '') {
            $lines[] = '';
            $lines[] = $rules;
        }

        if (!empty($settings['agentFilesEnabled'])) {
            $hostInfo = rtrim($hostInfo, '/');
            $lines[] = '';
            $lines[] = '# Index for AI agents: ' . $hostInfo . '/llms.txt';
            $lines[] = '# What agents can request: ' . $hostInfo . '/openapi.json';
        }

        return $lines;
    }

    /**
     * Sites whose URLs live on the given host, primary site first.
     *
     * @return Site[]
     */
    public function sitesForHost(?string $host): array
    {
        $host = strtolower((string)$host);
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $baseUrl = $site->hasUrls ? (string)$site->getBaseUrl() : '';
            if ($baseUrl !== '' && strtolower((string)parse_url($baseUrl, PHP_URL_HOST)) === $host) {
                $sites[] = $site;
            }
        }
        usort($sites, static fn(Site $a, Site $b): int => [(int)!$a->primary, $a->sortOrder] <=> [(int)!$b->primary, $b->sortOrder]);

        return $sites;
    }

    /**
     * The llms.txt index for every site on the host: what the site is, which languages
     * it has and a link to each page listed in its sitemaps.
     */
    public function llmsTxt(Site $currentSite, string $hostInfo): string
    {
        $host = (string)parse_url($hostInfo, PHP_URL_HOST);

        return Craft::$app->getCache()->getOrSet(
            ['pragmatic-toolkit-llms-txt', $host, (int)$currentSite->id],
            fn(): string => $this->buildLlmsTxt($currentSite, $hostInfo),
            3600,
            new TagDependency(['tags' => [self::CACHE_TAG, 'element::' . Entry::class]])
        );
    }

    private function buildLlmsTxt(Site $currentSite, string $hostInfo): string
    {
        $settings = PragmaticWebToolkit::$plugin->seoMetaSettings->getSiteSettings((int)$currentSite->id);
        $sites = $this->sitesForHost(parse_url($hostInfo, PHP_URL_HOST));
        if ($sites === []) {
            $sites = [$currentSite];
        }
        $hostInfo = rtrim($hostInfo, '/');

        $name = $settings['siteNameOverride'] !== '' ? $settings['siteNameOverride'] : (string)$currentSite->getName();
        $intro = trim((string)($settings['llmsTxtIntro'] ?: $settings['defaultSiteDescription']));

        $lines = ['# ' . $name, ''];
        if ($intro !== '') {
            $lines[] = '> ' . preg_replace('/\s*\n\s*/', ' ', $intro);
            $lines[] = '';
        }

        if (count($sites) > 1) {
            $lines[] = sprintf(
                'This site is available in %d languages. Each language has its own URL prefix and equivalent content, so use the URLs listed under each language instead of guessing them:',
                count($sites)
            );
            $lines[] = '';
            foreach ($sites as $site) {
                $lines[] = '- ' . $this->languageName($site) . ': ' . rtrim((string)$site->getBaseUrl(), '/') . '/';
            }
            $lines[] = '';
        }

        if (!empty($settings['markdownResponses'])) {
            $lines[] = 'Every page is also available as Markdown on the same URL: send the header `Accept: text/markdown`.';
        }
        $lines[] = 'What an agent can request is described at ' . $hostInfo . '/openapi.json.';

        foreach ($sites as $site) {
            $lines[] = '';
            $lines[] = '## ' . $this->languageName($site) . ' (' . $site->language . ')';
            $lines[] = '';
            $baseUrl = rtrim((string)$site->getBaseUrl(), '/');
            $lines[] = '- [Home](' . $baseUrl . '/)';
            $lines[] = '- [Sitemap](' . $baseUrl . '/sitemap.xml)';

            foreach ($this->sectionsWithEntries((int)$site->id, $baseUrl) as $sectionName => $entries) {
                $lines[] = '';
                $lines[] = '### ' . $sectionName;
                $lines[] = '';
                foreach ($entries as $url => $entry) {
                    $lines[] = '- [' . $this->oneLine($entry['title']) . '](' . $url . ')'
                        . ($entry['description'] !== '' ? ': ' . $this->oneLine($entry['description']) : '');
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Live sitemap entries of a site grouped by section name.
     *
     * @return array<string,array<string,array{title:string,description:string}>>
     */
    private function sectionsWithEntries(int $siteId, string $baseUrl): array
    {
        $sitemap = PragmaticWebToolkit::$plugin->seoSitemap;
        $rows = $sitemap->entryTypeRows($siteId, false);

        $sections = [];
        foreach ($rows as $row) {
            if (!empty($row['settings']['enabled'])) {
                $sections[(int)$row['sectionId']] = (string)$row['sectionName'];
            }
        }

        $grouped = [];
        foreach ($sections as $sectionId => $sectionName) {
            foreach ($sitemap->sectionEntries($siteId, $sectionId, $rows, $baseUrl) as $url => ['entry' => $entry, 'seoValue' => $seoValue]) {
                if (rtrim($url, '/') === $baseUrl) {
                    continue;
                }
                $grouped[$sectionName][$url] = [
                    'title' => (string)$entry->title,
                    'description' => $seoValue instanceof SeoFieldValue ? trim(strip_tags($seoValue->description)) : '',
                ];
            }
        }

        return $grouped;
    }

    /**
     * OpenAPI description of what an agent can request from the site. The site has no
     * data API: it lists the index, robots.txt, the sitemaps and any page as HTML or Markdown.
     *
     * @return array<string,mixed>
     */
    public function openApi(Site $currentSite, string $hostInfo): array
    {
        $settings = PragmaticWebToolkit::$plugin->seoMetaSettings->getSiteSettings((int)$currentSite->id);
        $sites = $this->sitesForHost(parse_url($hostInfo, PHP_URL_HOST)) ?: [$currentSite];
        $hostInfo = rtrim($hostInfo, '/');
        $name = $settings['siteNameOverride'] !== '' ? $settings['siteNameOverride'] : (string)$currentSite->getName();
        $markdown = !empty($settings['markdownResponses']);

        $text = static fn(string $description, string $type = 'text/plain'): array => [
            'description' => $description,
            'content' => [$type => ['schema' => ['type' => 'string']]],
        ];

        $paths = [
            '/llms.txt' => ['get' => [
                'operationId' => 'getIndex',
                'summary' => 'Index of the site for AI agents',
                'description' => 'Markdown list of every language and page, with its exact URL. Start here.',
                'responses' => ['200' => $text('The index.', 'text/markdown')],
            ]],
            '/robots.txt' => ['get' => [
                'operationId' => 'getRobotsTxt',
                'summary' => 'Crawling rules',
                'responses' => ['200' => $text('robots.txt rules.')],
            ]],
        ];

        foreach ($sites as $site) {
            $path = (string)parse_url(rtrim((string)$site->getBaseUrl(), '/') . '/sitemap.xml', PHP_URL_PATH);
            $paths[$path] = ['get' => [
                'operationId' => 'getSitemap' . ucfirst((string)preg_replace('/[^a-z0-9]/i', '', $site->handle)),
                'summary' => 'Sitemap in ' . $this->languageName($site),
                'responses' => ['200' => $text('Sitemap index.', 'application/xml')],
            ]];
        }

        $pageContent = ['text/html' => ['schema' => ['type' => 'string']]];
        if ($markdown) {
            $pageContent['text/markdown'] = ['schema' => ['type' => 'string']];
        }
        $paths['/{page}'] = ['get' => [
            'operationId' => 'getPage',
            'summary' => 'Any page of the site',
            'description' => 'URLs differ by language: take them from /llms.txt or the sitemaps.'
                . ($markdown ? ' Send `Accept: text/markdown` to get the page content as Markdown instead of HTML.' : ''),
            'parameters' => [[
                'name' => 'page',
                'in' => 'path',
                'required' => true,
                'description' => 'Path of the page, which may contain slashes, as listed in /llms.txt.',
                'schema' => ['type' => 'string'],
            ]],
            'responses' => [
                '200' => ['description' => 'The page.', 'content' => $pageContent],
                '404' => $text('The page does not exist. URLs differ by language; see /llms.txt for the list of pages.', $markdown ? 'text/markdown' : 'text/html'),
            ],
        ]];

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $name,
                'version' => '1.0.0',
                'description' => 'Public website of ' . $name . '. There is no data API: this describes what an agent can read.',
            ],
            'servers' => [['url' => $hostInfo]],
            'paths' => $paths,
        ];
    }

    /**
     * Turns an HTML page response into Markdown when the request asks for it. Adds
     * Vary: Accept to every page response so caches keep both versions apart.
     */
    public function handleResponse(Response $response): void
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || $request->getIsCpRequest() || $request->getIsActionRequest()
            || !in_array($request->getMethod(), ['GET', 'HEAD'], true)
            || $request->getIsLivePreview() || $request->getIsPreview()) {
            return;
        }
        if (!PragmaticWebToolkit::$plugin->domains->isEnabled('seo')) {
            return;
        }
        $site = Craft::$app->getSites()->getCurrentSite();
        $settings = PragmaticWebToolkit::$plugin->seoMetaSettings->getSiteSettings((int)$site->id);
        if (empty($settings['markdownResponses'])) {
            return;
        }

        $headers = $response->getHeaders();
        if (!str_starts_with(strtolower((string)$headers->get('Content-Type', '')), 'text/html')
            || !is_string($response->content) || $response->stream !== null) {
            return;
        }

        $vary = array_filter(array_map('trim', explode(',', (string)$headers->get('Vary', ''))));
        if (!in_array('accept', array_map('strtolower', $vary), true)) {
            $vary[] = 'Accept';
            $headers->set('Vary', implode(', ', $vary));
        }

        if (!self::prefersMarkdown($request->getHeaders()->get('Accept'))) {
            return;
        }

        $status = $response->getStatusCode();
        if ($status === 200) {
            $result = (new MarkdownConverter())->convert($response->content, $request->getAbsoluteUrl(), $this->matchedEntryDates());
            $response->content = $result['markdown'];
            $headers->set('Link', '<' . $result['canonical'] . '>; rel="canonical"');
        } elseif ($status === 404) {
            $response->content = $this->notFoundMarkdown($site, $request->getHostInfo());
        } else {
            return;
        }

        $headers->set('Content-Type', 'text/markdown; charset=UTF-8');
        $headers->remove('Content-Length');
    }

    /**
     * Publication and update dates of the entry the request matched, so every page gets
     * them, not only those that publish article meta tags.
     *
     * @return array{published?:string,modified?:string}
     */
    private function matchedEntryDates(): array
    {
        $element = Craft::$app->getUrlManager()->getMatchedElement();
        if (!$element instanceof Entry) {
            return [];
        }

        $dates = [];
        if ($element->postDate) {
            $dates['published'] = $element->postDate->format(DATE_ATOM);
        }
        if ($element->dateUpdated) {
            $dates['modified'] = $element->dateUpdated->format(DATE_ATOM);
        }

        return $dates;
    }

    /**
     * Explains a missing page to an agent and points it to the index.
     */
    public function notFoundMarkdown(Site $currentSite, string $hostInfo): string
    {
        $hostInfo = rtrim($hostInfo, '/');
        $lines = [
            '# Page not found',
            '',
            'This URL does not exist. URLs differ by language, so they cannot be translated by guessing.',
            '',
            'The list of every page, with its exact URL, is at ' . $hostInfo . '/llms.txt.',
            '',
            'Home page of each language:',
            '',
        ];
        foreach ($this->sitesForHost(parse_url($hostInfo, PHP_URL_HOST)) ?: [$currentSite] as $site) {
            $lines[] = '- ' . $this->languageName($site) . ': ' . rtrim((string)$site->getBaseUrl(), '/') . '/';
        }

        return implode("\n", $lines) . "\n";
    }

    public function invalidateCaches(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
    }

    private function languageName(Site $site): string
    {
        try {
            $name = Craft::$app->getI18n()->getLocaleById($site->language)->getDisplayName($site->language);
        } catch (\Throwable) {
            $name = '';
        }

        return $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1) : (string)$site->getName();
    }

    private function oneLine(string $text): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}
