<?php

namespace pragmatic\webtoolkit\domains\seo;

use pragmatic\webtoolkit\interfaces\FeatureProviderInterface;

class SeoFeature implements FeatureProviderInterface
{
    public static function domainKey(): string { return 'seo'; }
    public static function navLabel(): string { return 'SEO'; }
    public static function cpSubpath(): string { return 'seo'; }
    public function cpRoutes(): array
    {
        return [
            'pragmatic-toolkit/seo' => 'pragmatic-web-toolkit/seo/index',
            'pragmatic-toolkit/seo/general' => 'pragmatic-web-toolkit/seo/general',
            'pragmatic-toolkit/seo/options' => 'pragmatic-web-toolkit/seo/options',
            'pragmatic-toolkit/seo/content' => 'pragmatic-web-toolkit/seo/content',
            'pragmatic-toolkit/seo/slugs' => 'pragmatic-web-toolkit/seo/slugs',
            'pragmatic-toolkit/seo/assets' => 'pragmatic-web-toolkit/seo/assets',
            'pragmatic-toolkit/seo/sections' => 'pragmatic-web-toolkit/seo/sections',
            'pragmatic-toolkit/seo/sitemap' => 'pragmatic-web-toolkit/seo/sitemap',
            'pragmatic-toolkit/seo/strategy' => 'pragmatic-web-toolkit/seo/strategy',
            'pragmatic-toolkit/seo/prompts' => 'pragmatic-web-toolkit/seo/prompts',
            'pragmatic-toolkit/seo/agents' => 'pragmatic-web-toolkit/seo/agents',
        ];
    }
    public function siteRoutes(): array
    {
        return [
            'robots.txt' => 'pragmatic-web-toolkit/seo/robots-txt',
            'llms.txt' => 'pragmatic-web-toolkit/seo/llms-txt',
            'openapi.json' => 'pragmatic-web-toolkit/seo/openapi-json',
            'sitemap.xml' => 'pragmatic-web-toolkit/seo/sitemap-xml',
            'sitemap-<sectionHandle:[a-zA-Z0-9\\-_]+>.xml' => 'pragmatic-web-toolkit/seo/sitemap-section-xml',
        ];
    }
    public function permissions(): array
    {
        return ['pragmatic-toolkit:seo' => ['label' => 'Manage SEO']];
    }
    public function injectFrontendHtml(string $html): string
    {
        return $html;
    }
}
