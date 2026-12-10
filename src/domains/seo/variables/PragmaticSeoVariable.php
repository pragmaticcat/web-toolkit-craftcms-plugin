<?php

namespace pragmatic\webtoolkit\domains\seo\variables;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use pragmatic\webtoolkit\PragmaticWebToolkit;
use pragmatic\webtoolkit\domains\seo\fields\SeoFieldValue;

class PragmaticSeoVariable
{
    /**
     * Descriptions rendered from a template (e.g. `{{ entry.summary }}`) are cut to this length;
     * hand-written descriptions are left as they are.
     */
    private const DESCRIPTION_MAX_LENGTH = 160;

    public function getSearchPreviewFallbackData(?ElementInterface $element = null, string $fieldHandle = 'seo', ?bool $forceUseSectionSeo = null): array
    {
        if (!$element) {
            return [
                'title' => '',
                'description' => '',
            ];
        }

        $seoValue = $this->elementHasFieldHandle($element, $fieldHandle)
            ? $this->normalizeSeoValue($element->getFieldValue($fieldHandle))
            : [];
        $siteId = (int)($element->siteId ?? Craft::$app->getSites()->getCurrentSite()->id);
        $siteSettings = $this->siteSettings($siteId);
        $entryDefaults = $this->entryDefaults($siteId, $element);
        $site = Craft::$app->getSites()->getSiteById($siteId);
        $siteName = $this->resolveTitleSiteName($siteSettings, $element, $site?->name);
        $defaultEntryTitle = $this->renderDynamicSeoValue($entryDefaults['defaultEntryTitle'] ?? null, $element);
        return [
            'title' => $this->composeTitle(
                $this->firstNonEmptyString($defaultEntryTitle, $element->title ?? null),
                $siteName,
                (string)($entryDefaults['titleSiteNamePosition'] ?? 'after'),
                (string)($entryDefaults['titleSeparator'] ?? '|')
            ) ?? '',
            'description' => $this->firstNonEmptyString(
                $this->renderDynamicSeoValue($entryDefaults['defaultSiteDescription'] ?? null, $element, self::DESCRIPTION_MAX_LENGTH)
            ) ?? '',
        ];
    }

    public function getSearchPreviewData(?ElementInterface $element = null, string $fieldHandle = 'seo', ?bool $forceUseSectionSeo = null): array
    {
        if (!$element) {
            return [
                'title' => '',
                'description' => '',
                'url' => '',
            ];
        }

        $seoValue = $this->elementHasFieldHandle($element, $fieldHandle)
            ? $this->normalizeSeoValue($element->getFieldValue($fieldHandle))
            : [];
        $siteId = (int)($element->siteId ?? Craft::$app->getSites()->getCurrentSite()->id);
        $siteSettings = $this->siteSettings($siteId);
        $entryDefaults = $this->entryDefaults($siteId, $element);
        $entrySeoTitle = $this->renderDynamicSeoValue($seoValue['title'] ?? null, $element);
        $entrySeoDescription = $this->renderDynamicSeoValue($seoValue['description'] ?? null, $element, self::DESCRIPTION_MAX_LENGTH);
        $site = Craft::$app->getSites()->getSiteById($siteId);
        $siteName = $this->resolveTitleSiteName($siteSettings, $element, $site?->name);
        $defaultEntryTitle = $this->renderDynamicSeoValue($entryDefaults['defaultEntryTitle'] ?? null, $element);
        return [
            'title' => $this->composeTitle(
                $this->firstNonEmptyString($entrySeoTitle, $defaultEntryTitle, $element->title ?? null),
                $siteName,
                (string)($entryDefaults['titleSiteNamePosition'] ?? 'after'),
                (string)($entryDefaults['titleSeparator'] ?? '|')
            ) ?? '',
            'description' => $this->firstNonEmptyString(
                $entrySeoDescription,
                $this->renderDynamicSeoValue($entryDefaults['defaultSiteDescription'] ?? null, $element, self::DESCRIPTION_MAX_LENGTH)
            ) ?? '',
            'url' => $this->firstNonEmptyString($element->url ?? null) ?? '',
        ];
    }

    public function render(?ElementInterface $element = null, string $fieldHandle = 'seo'): string
    {
        if (
            !Craft::$app->getRequest()->getIsCpRequest()
            && !PragmaticWebToolkit::$plugin->domains->isEnabled('seo')
        ) {
            return '';
        }

        if (!$element) {
            return '';
        }
        $seoValue = $this->elementHasFieldHandle($element, $fieldHandle)
            ? $this->normalizeSeoValue($element->getFieldValue($fieldHandle))
            : [];
        $siteId = (int)($element->siteId ?? Craft::$app->getSites()->getCurrentSite()->id);
        $settings = $this->siteSettings($siteId);
        $entryDefaults = $this->entryDefaults($siteId, $element);
        $preview = $this->getSearchPreviewData($element, $fieldHandle);
        $title = $this->firstNonEmptyString($preview['title'] ?? null);
        $description = $this->firstNonEmptyString($preview['description'] ?? null);
        $mainEntityType = $this->firstNonEmptyString($entryDefaults['mainEntityType'] ?? null, $settings['mainEntityType'] ?? null);
        $resolvedImageId = $seoValue['imageId'] ?? null;
        if (!$resolvedImageId) {
            $resolvedImageId = $this->resolveEntryImageFieldId($element, $seoValue['imageFieldHandle'] ?? null);
        }
        if (
            ($resolvedImageId === null || $resolvedImageId === '' || (int)$resolvedImageId <= 0)
            && !Craft::$app->getRequest()->getIsCpRequest()
        ) {
            $resolvedImageId = $this->resolvePrimarySiteEntrySeoImageId($element, $fieldHandle);
        }
        if (!$resolvedImageId && $element instanceof Entry && $element->sectionId) {
            $sectionSettings = PragmaticWebToolkit::$plugin->seoMetaSettings
                ->getSectionSettings($siteId, (int)$element->sectionId);
            if (!empty($sectionSettings['defaultSiteImageId'])) {
                $resolvedImageId = (int)$sectionSettings['defaultSiteImageId'];
            } else {
                $resolvedImageId = $this->resolveEntryImageFieldId($element, $sectionSettings['defaultSiteImageFieldHandle'] ?? null);
            }
        }
        if (!$resolvedImageId && !empty($this->entryDefaults($siteId)['defaultSiteImageId'])) {
            $resolvedImageId = (int)$this->entryDefaults($siteId)['defaultSiteImageId'];
        }
        [$imageUrl, $imageAsset] = $this->resolveImage($element, $resolvedImageId);
        $imageDescription = $this->firstNonEmptyString(
            $this->resolveImageDescriptionFromAsset($imageAsset),
            $this->renderDynamicSeoValue($entryDefaults['defaultSiteImageDescription'] ?? null, $element)
        );
        // Republished content (e.g. on a microsite) points search engines at the original site.
        $crossSiteCanonicalUrl = PragmaticWebToolkit::$plugin->seoMetaSettings->crossSiteCanonicalUrl($element);
        $canonicalUrl = $this->firstNonEmptyString($crossSiteCanonicalUrl, $element->url ?? null);
        $enableHreflang = !empty($settings['enableHreflang']) && $crossSiteCanonicalUrl === null;
        $site = Craft::$app->getSites()->getSiteById($siteId);
        $ogType = $this->resolveOgType($settings['ogType'] ?? 'auto', $element, $mainEntityType);
        $ogLocale = $this->toOgLocale($site?->language);
        $alternateLocales = $enableHreflang ? $this->alternateOgLocales($element, $site?->id, $settings) : [];
        $robots = $this->firstNonEmptyString($settings['robots'] ?? null, $this->robotsContent($element));
        $siteName = $this->resolveSocialSiteName($settings, $element, $site?->name);
        $tags = [];
        if ($title !== null) {
            $tags[] = '<title>' . $this->e($title) . '</title>';
            $tags[] = $this->metaTag('property', 'og:title', $title);
            $tags[] = $this->metaTag('name', 'twitter:title', $title);
        }

        if ($description !== null) {
            $tags[] = $this->metaTag('name', 'description', $description);
            $tags[] = $this->metaTag('property', 'og:description', $description);
            $tags[] = $this->metaTag('name', 'twitter:description', $description);
        }

        $tags[] = $this->metaTag('property', 'og:type', $ogType);
        if ($canonicalUrl !== null) {
            $tags[] = $this->metaTag('property', 'og:url', $canonicalUrl);
        }
        if ($siteName !== null) {
            $tags[] = $this->metaTag('property', 'og:site_name', $siteName);
        }
        if ($ogLocale !== null) {
            $tags[] = $this->metaTag('property', 'og:locale', $ogLocale);
            foreach ($alternateLocales as $locale) {
                $tags[] = $this->metaTag('property', 'og:locale:alternate', $locale);
            }
        }

        if ($imageUrl !== null) {
            $tags[] = $this->metaTag('property', 'og:image', $imageUrl);
            $tags[] = $this->metaTag('name', 'twitter:image', $imageUrl);
            if (!empty($settings['includeImageMeta']) && $imageDescription !== null) {
                $tags[] = $this->metaTag('property', 'og:image:alt', $imageDescription);
            }
            if (!empty($settings['includeImageMeta']) && $imageAsset) {
                $width = $imageAsset->getWidth();
                $height = $imageAsset->getHeight();
                if ($width) {
                    $tags[] = $this->metaTag('property', 'og:image:width', (string)$width);
                }
                if ($height) {
                    $tags[] = $this->metaTag('property', 'og:image:height', (string)$height);
                }
            }
        }

        $tags[] = $this->metaTag('name', 'twitter:card', $imageUrl ? 'summary_large_image' : 'summary');
        if (!empty($settings['twitterSite'])) {
            $tags[] = $this->metaTag('name', 'twitter:site', (string)$settings['twitterSite']);
        }
        if (!empty($settings['twitterCreator'])) {
            $tags[] = $this->metaTag('name', 'twitter:creator', (string)$settings['twitterCreator']);
        }
        if ($robots !== null) {
            $tags[] = $this->metaTag('name', 'robots', $robots);
        }
        if (!empty($settings['googleSiteVerification'])) {
            $tags[] = $this->metaTag('name', 'google-site-verification', (string)$settings['googleSiteVerification']);
        }

        if ($canonicalUrl !== null) {
            $tags[] = '<link rel="canonical" href="' . $this->e($canonicalUrl) . '">';
            if (!empty($settings['markdownResponses']) && !Craft::$app->getRequest()->getIsCpRequest()) {
                // Same URL: agents get the Markdown version by sending Accept: text/markdown.
                $tags[] = '<link rel="alternate" type="text/markdown" href="' . $this->e($canonicalUrl) . '">';
            }
        }
        if ($enableHreflang) {
            foreach ($this->buildHrefLangLinks($element, $settings) as $alt) {
                $tags[] = '<link rel="alternate" hreflang="' . $this->e($alt['hreflang']) . '" href="' . $this->e($alt['url']) . '">';
            }
        }
        if (!empty($settings['enableArticleMeta']) && $ogType === 'article') {
            foreach ($this->articleMetaTags($element) as $tag) {
                $tags[] = $tag;
            }
        }
        foreach ($this->jsonLdTags($element, $title, $description, $canonicalUrl, $imageUrl, $siteName, (string)($settings['schemaMode'] ?? 'auto'), $mainEntityType) as $jsonLd) {
            $tags[] = '<script type="application/ld+json">' . json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
        }

        return implode("\n", $tags);
    }

    private function normalizeSeoValue(mixed $value): array
    {
        if ($value instanceof SeoFieldValue) {
            return [
                'title' => $value->title,
                'description' => $value->description,
                'imageId' => $value->imageId,
                'imageFieldHandle' => $value->imageFieldHandle,
            ];
        }

        if (is_array($value)) {
            $imageId = $value['imageId'] ?? null;
            if (is_array($imageId)) {
                $imageId = reset($imageId);
            }
            return [
                'title' => (string)($value['title'] ?? ''),
                'description' => (string)($value['description'] ?? ''),
                'imageId' => $imageId !== null && $imageId !== '' ? (int)$imageId : null,
                'imageFieldHandle' => trim((string)($value['imageFieldHandle'] ?? '')),
            ];
        }

        return [];
    }

    private function resolveEntryImageFieldId(ElementInterface $element, mixed $fieldHandle): ?int
    {
        $fieldHandle = trim((string)($fieldHandle ?? ''));
        if ($fieldHandle === '' || !$element instanceof Entry || !$this->elementHasFieldHandle($element, $fieldHandle)) {
            return null;
        }

        try {
            $value = $element->getFieldValue($fieldHandle);
            if ($value instanceof Asset) {
                return (int)$value->id;
            }
            if (is_object($value) && method_exists($value, 'one')) {
                $asset = $value->one();
                return $asset instanceof Asset ? (int)$asset->id : null;
            }
            if (is_array($value)) {
                $first = reset($value);
                return $first instanceof Asset ? (int)$first->id : (is_numeric($first) ? (int)$first : null);
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function resolveImage(ElementInterface $element, mixed $imageId): array
    {
        if ($imageId === null || $imageId === '' || !$imageId) {
            return [null, null];
        }

        $siteId = (int)($element->siteId ?? Craft::$app->getSites()->getCurrentSite()->id);
        $asset = Craft::$app->getElements()->getElementById((int)$imageId, Asset::class, $siteId);
        if (!$asset) {
            $asset = Asset::find()->id((int)$imageId)->status(null)->one();
        }

        if (!$asset) {
            return [null, null];
        }

        $url = $asset->getUrl();
        return [$url ? (string)$url : null, $asset];
    }

    private function resolvePrimarySiteEntrySeoImageId(ElementInterface $element, string $fieldHandle): ?int
    {
        if (!$element instanceof Entry) {
            return null;
        }

        $primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
        $elementSiteId = (int)($element->siteId ?? 0);
        if ($primarySiteId <= 0 || $elementSiteId === $primarySiteId) {
            return null;
        }

        $canonicalId = (int)($element->canonicalId ?: $element->id);
        if ($canonicalId <= 0) {
            return null;
        }

        $primaryEntry = Craft::$app->getElements()->getElementById($canonicalId, Entry::class, $primarySiteId);
        if (!$primaryEntry instanceof Entry || !$this->elementHasFieldHandle($primaryEntry, $fieldHandle)) {
            return null;
        }

        $primarySeo = $this->normalizeSeoValue($primaryEntry->getFieldValue($fieldHandle));
        $imageId = $primarySeo['imageId'] ?? null;
        if (!$imageId) {
            $imageId = $this->resolveEntryImageFieldId($primaryEntry, $primarySeo['imageFieldHandle'] ?? null);
        }
        if ($imageId === null || $imageId === '' || (int)$imageId <= 0) {
            return null;
        }

        return (int)$imageId;
    }

    private function resolveImageDescriptionFromAsset(?Asset $asset): ?string
    {
        if (!$asset) {
            return null;
        }

        if (method_exists($asset, 'getAltText')) {
            $alt = trim((string)$asset->getAltText());
            if ($alt !== '') {
                return $alt;
            }
        }

        if ($asset->canGetProperty('alt')) {
            $alt = trim((string)($asset->alt ?? ''));
            if ($alt !== '') {
                return $alt;
            }
        }

        $title = trim((string)$asset->title);
        return $title !== '' ? $title : null;
    }

    private function metaTag(string $kind, string $name, string $content): string
    {
        return '<meta ' . $kind . '="' . $this->e($name) . '" content="' . $this->e($content) . '">';
    }

    private function renderDynamicSeoValue(mixed $value, ElementInterface $element, ?int $maxLength = null): ?string
    {
        $template = trim((string)($value ?? ''));
        if ($template === '') {
            return null;
        }

        if (!str_contains($template, '{{') && !str_contains($template, '{%') && !str_contains($template, '{#')) {
            return $this->toPlainText($template);
        }

        try {
            $rendered = Craft::$app->getView()->renderObjectTemplate($template, $element, [
                'entry' => $element instanceof Entry ? $element : null,
                'element' => $element,
                'site' => Craft::$app->getSites()->getSiteById((int)($element->siteId ?? 0)),
            ]);
        } catch (\Throwable) {
            return $template;
        }

        $rendered = $this->toPlainText((string)$rendered);
        if ($rendered === null) {
            return null;
        }

        return $maxLength !== null ? $this->truncateAtWord($rendered, $maxLength) : $rendered;
    }

    /**
     * Meta values must be plain text: rich text fields render as HTML, and the
     * result is escaped again on output, so tags and entities are removed here.
     */
    private function toPlainText(string $value): ?string
    {
        $value = preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', ' ', $value) ?? $value;
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return $value !== '' ? $value : null;
    }

    private function truncateAtWord(string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $cut = mb_substr($value, 0, $maxLength - 1);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > $maxLength * 0.6) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " \t,.;:-–—") . '…';
    }

    private function firstNonEmptyString(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            $value = trim((string)($value ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function toOgLocale(?string $language): ?string
    {
        $lang = trim((string)($language ?? ''));
        if ($lang === '') {
            return null;
        }

        if (str_contains($lang, '-')) {
            [$a, $b] = explode('-', $lang, 2);
            return strtolower($a) . '_' . strtoupper($b);
        }

        return strtolower($lang);
    }

    private function alternateOgLocales(ElementInterface $element, ?int $currentSiteId, array $settings): array
    {
        $locales = [];
        foreach ($this->buildHrefLangLinks($element, $settings) as $alt) {
            if (($alt['siteId'] ?? null) === $currentSiteId) {
                continue;
            }
            $locale = $this->toOgLocale($alt['language'] ?? null);
            if ($locale) {
                $locales[$locale] = true;
            }
        }

        return array_keys($locales);
    }

    private function buildHrefLangLinks(ElementInterface $element, array $settings): array
    {
        $canonicalId = (int)($element->canonicalId ?? $element->id ?? 0);
        if (!$canonicalId) {
            return [];
        }

        $sites = Craft::$app->getSites();
        $currentSite = $sites->getSiteById((int)($element->siteId ?? 0))
            ?? $sites->getCurrentSite();
        $links = [];
        foreach ($sites->getAllSites() as $site) {
            if (
                !$site->hasUrls
                || $site->groupId !== $currentSite->groupId
                || !empty($this->siteSettings((int)$site->id)['excludeFromHreflang'])
            ) {
                continue;
            }

            $localized = Craft::$app->getElements()->getElementById($canonicalId, $element::class, (int)$site->id);
            if (!$localized || empty($localized->url)) {
                continue;
            }

            $links[] = [
                'siteId' => (int)$site->id,
                'language' => $site->language,
                'hreflang' => strtolower(str_replace('_', '-', $site->language)),
                'url' => (string)$localized->url,
            ];
        }

        $xDefaultSiteId = !empty($settings['xDefaultSiteId']) ? (int)$settings['xDefaultSiteId'] : null;
        $xDefaultSite = $xDefaultSiteId ? $sites->getSiteById($xDefaultSiteId) : $sites->getPrimarySite();
        if (
            $xDefaultSite
            && $xDefaultSite->hasUrls
            && $xDefaultSite->groupId === $currentSite->groupId
            && empty($this->siteSettings((int)$xDefaultSite->id)['excludeFromHreflang'])
        ) {
            $primary = Craft::$app->getElements()->getElementById($canonicalId, $element::class, (int)$xDefaultSite->id);
            if ($primary && !empty($primary->url)) {
                $links[] = [
                    'siteId' => (int)$xDefaultSite->id,
                    'language' => $xDefaultSite->language,
                    'hreflang' => 'x-default',
                    'url' => (string)$primary->url,
                ];
            }
        }

        $dedup = [];
        foreach ($links as $link) {
            $dedup[$link['hreflang'] . '|' . $link['url']] = $link;
        }
        return array_values($dedup);
    }

    private function articleMetaTags(ElementInterface $element): array
    {
        if (!$element instanceof Entry) {
            return [];
        }

        $tags = [];
        if ($element->postDate) {
            $tags[] = $this->metaTag('property', 'article:published_time', $element->postDate->format(DATE_ATOM));
        }
        if ($element->dateUpdated) {
            $tags[] = $this->metaTag('property', 'article:modified_time', $element->dateUpdated->format(DATE_ATOM));
        }
        if ($element->section) {
            $tags[] = $this->metaTag('property', 'article:section', (string)$element->section->name);
        }
        if ($element->author) {
            $authorName = $this->firstNonEmptyString($element->author->fullName, $element->author->username);
            if ($authorName) {
                $tags[] = $this->metaTag('property', 'article:author', $authorName);
            }
        }

        return $tags;
    }

    private function robotsContent(ElementInterface $element): ?string
    {
        if ($element instanceof Entry && $element->enabled === false) {
            return 'noindex,nofollow';
        }

        return 'index,follow';
    }

    private function jsonLdTags(
        ElementInterface $element,
        ?string $title,
        ?string $description,
        ?string $canonicalUrl,
        ?string $imageUrl,
        ?string $siteName,
        string $schemaMode,
        ?string $mainEntityType = null
    ): array {
        if ($schemaMode === 'none') {
            return [];
        }

        $items = [];
        $includeWebPage = $schemaMode === 'auto' || $schemaMode === 'webpage';
        // A page whose main entity is declared (Winery, Product, Event...) is not an article in auto mode.
        $includeArticle = $schemaMode === 'article'
            || ($schemaMode === 'auto' && $element instanceof Entry && $mainEntityType === null);

        if ($canonicalUrl !== null && $includeWebPage) {
            $items[] = array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'url' => $canonicalUrl,
                'name' => $title,
                'description' => $description,
                'inLanguage' => $this->firstNonEmptyString(Craft::$app->getSites()->getSiteById((int)($element->siteId ?? 0))?->language),
                'image' => $imageUrl,
                // Templates can describe the entity in full by emitting JSON-LD with this same @id.
                'mainEntity' => $mainEntityType ? ['@type' => $mainEntityType, '@id' => $canonicalUrl . '#main-entity'] : null,
            ]);
        }

        if ($element instanceof Entry && $includeArticle) {
            $article = [
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                'headline' => $title,
                'description' => $description,
                'mainEntityOfPage' => $canonicalUrl,
                'datePublished' => $element->postDate?->format(DATE_ATOM),
                'dateModified' => $element->dateUpdated?->format(DATE_ATOM),
                'image' => $imageUrl ? [$imageUrl] : null,
                'publisher' => $siteName ? [
                    '@type' => 'Organization',
                    'name' => $siteName,
                ] : null,
                'author' => $element->author ? [
                    '@type' => 'Person',
                    'name' => $this->firstNonEmptyString($element->author->fullName, $element->author->username),
                ] : null,
            ];
            $items[] = array_filter($article, fn($v) => $v !== null && $v !== '');
        }

        return $items;
    }

    private function siteSettings(int $siteId): array
    {
        if (!isset(PragmaticWebToolkit::$plugin)) {
            return [
                'ogType' => 'auto',
                'robots' => '',
                'googleSiteVerification' => '',
                'twitterSite' => '',
                'twitterCreator' => '',
                'siteNameOverride' => '',
                'defaultSiteDescription' => '',
                'defaultSiteImageId' => null,
                'defaultSiteImageDescription' => '',
                'titleSiteName' => '',
                'titleSiteNamePosition' => 'after',
                'titleSeparator' => '|',
                'enableHreflang' => true,
                'excludeFromHreflang' => false,
                'xDefaultSiteId' => null,
                'schemaMode' => 'auto',
                'enableArticleMeta' => true,
                'includeImageMeta' => true,
            ];
        }

        return PragmaticWebToolkit::$plugin->seoMetaSettings->getSiteSettings($siteId);
    }

    private function entryDefaults(int $siteId, ?ElementInterface $element = null): array
    {
        if (!isset(PragmaticWebToolkit::$plugin)) {
            return [
                'defaultEntryTitle' => '',
                'titleSiteNamePosition' => 'after',
                'titleSeparator' => '|',
                'defaultSiteDescription' => '',
                'defaultSiteImageId' => null,
                'defaultSiteImageDescription' => '',
                'mainEntityType' => '',
            ];
        }

        if ($element instanceof Entry && $element->sectionId) {
            return PragmaticWebToolkit::$plugin->seoMetaSettings
                ->resolveEntryDefaultsForSection($siteId, (int)$element->sectionId);
        }

        return PragmaticWebToolkit::$plugin->seoMetaSettings->getEntryDefaults($siteId);
    }

    private function resolveTitleSiteName(array $siteSettings, ElementInterface $element, ?string $craftSiteName): ?string
    {
        return $this->firstNonEmptyString(
            $this->renderDynamicSeoValue($siteSettings['titleSiteName'] ?? null, $element),
            $this->renderDynamicSeoValue($siteSettings['siteNameOverride'] ?? null, $element),
            $craftSiteName,
            Craft::$app->getSystemName()
        );
    }

    private function resolveSocialSiteName(array $siteSettings, ElementInterface $element, ?string $craftSiteName): ?string
    {
        return $this->firstNonEmptyString(
            $this->renderDynamicSeoValue($siteSettings['siteNameOverride'] ?? null, $element),
            $craftSiteName,
            Craft::$app->getSystemName()
        );
    }

    private function resolveOgType(string $configuredType, ElementInterface $element, ?string $mainEntityType = null): string
    {
        if (in_array($configuredType, ['article', 'website'], true)) {
            return $configuredType;
        }

        return $element instanceof Entry && $mainEntityType === null ? 'article' : 'website';
    }

    private function elementHasFieldHandle(ElementInterface $element, string $fieldHandle): bool
    {
        $handle = trim($fieldHandle);
        if ($handle === '') {
            return false;
        }

        $layout = $element->getFieldLayout();
        if ($layout === null) {
            return false;
        }

        return $layout->getFieldByHandle($handle) !== null;
    }

    private function composeTitle(?string $entryTitle, ?string $siteName, string $siteNamePosition, string $separator): ?string
    {
        $base = $this->firstNonEmptyString($entryTitle);
        $site = $this->firstNonEmptyString($siteName);
        $position = strtolower(trim($siteNamePosition));
        $sep = trim($separator);
        if ($sep === '') {
            $sep = '|';
        }

        if ($position === 'never') {
            return $base ?? $site;
        }

        if ($base === null) {
            return $site;
        }

        if ($site === null) {
            return $base;
        }

        return $position === 'before'
            ? sprintf('%s %s %s', $site, $sep, $base)
            : sprintf('%s %s %s', $base, $sep, $site);
    }
}
