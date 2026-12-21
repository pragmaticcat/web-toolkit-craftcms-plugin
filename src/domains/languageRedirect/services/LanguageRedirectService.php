<?php

namespace pragmatic\webtoolkit\domains\languageRedirect\services;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\View;
use pragmatic\webtoolkit\PragmaticWebToolkit;
use pragmatic\webtoolkit\domains\languageRedirect\models\LanguageRedirectSettingsModel;
use yii\web\Cookie;
use yii\web\Response;

class LanguageRedirectService
{
    public function renderFloatingSwitcher(?ElementInterface $element = null, mixed $siteFilter = null): string
    {
        if (!PragmaticWebToolkit::$plugin->domains->isEnabled('languageRedirect')) {
            return '';
        }

        $request = Craft::$app->getRequest();
        if (!$request->getIsSiteRequest()) {
            return '';
        }

        $settings = PragmaticWebToolkit::$plugin->languageRedirectSettings->get();
        if (!$settings->showFloatingButton) {
            return '';
        }

        $path = trim((string)$request->getPathInfo(), '/');
        if ($this->isExcludedPath($path, $settings->excludePathPatterns)) {
            return '';
        }

        if ($siteFilter === null && $settings->floatingSiteScope === 'current-group') {
            $currentSite = Craft::$app->getSites()->getCurrentSite();
            if ($currentSite instanceof Site) {
                $siteFilter = ['siteGroup' => (int)$currentSite->groupId];
            }
        }

        $links = $this->switcherLinks($element, $siteFilter);
        if (count($links) < 2) {
            return '';
        }

        $currentLink = null;
        foreach ($links as $link) {
            if (!empty($link['isCurrent'])) {
                $currentLink = $link;
                break;
            }
        }

        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);

        try {
            return $view->renderTemplate('pragmatic-web-toolkit/language-redirect/frontend/_floating-switcher', [
                'settings' => $settings,
                'links' => $links,
                'currentLink' => $currentLink,
            ]);
        } finally {
            $view->setTemplateMode($oldTemplateMode);
        }
    }

    public function injectFloatingSwitcherIntoHtml(string $html): string
    {
        $switcher = $this->renderFloatingSwitcher();
        if ($switcher === '') {
            return $html;
        }

        $bodyClosePos = strripos($html, '</body>');
        if ($bodyClosePos === false) {
            return $html . $switcher;
        }

        return substr($html, 0, $bodyClosePos) . $switcher . substr($html, $bodyClosePos);
    }

    public function handleCurrentRequest(): void
    {
        if (!PragmaticWebToolkit::$plugin->domains->isEnabled('languageRedirect')) {
            return;
        }

        $request = Craft::$app->getRequest();
        if (!$this->shouldHandle($request)) {
            return;
        }

        $settings = PragmaticWebToolkit::$plugin->languageRedirectSettings->get();
        if (!$settings->enabled) {
            return;
        }

        $currentSite = Craft::$app->getSites()->getCurrentSite();
        if (!$currentSite instanceof Site) {
            return;
        }

        $decision = $this->decideRedirect($request, $currentSite, $settings);
        $this->debugLog($settings->debugLogging, $decision + [
            'requestUrl' => $request->getAbsoluteUrl(),
            'currentSite' => (string)$currentSite->handle,
        ]);

        if ($decision['persist'] !== null) {
            $this->persistLanguagePreference($decision['persist'], $settings->cookieName, $settings->cookieDurationDays);
        }

        if ($decision['url'] === null) {
            return;
        }

        $response = Craft::$app->getResponse();
        // The redirect depends on the visitor and may set a cookie, so no cache should keep it.
        $response->setNoCacheHeaders();
        $response->redirect($decision['url'], $decision['status'])->send();
        Craft::$app->end();
    }

    /**
     * Decides whether a request redirects, and which language preference to store.
     *
     * An explicit `?lang=` always ends on a URL without the parameter. Automatic
     * redirects only leave the entry site (the one at the root of the host), so
     * each language's own URLs stay reachable for crawlers and shared links.
     *
     * @return array{source:string,url:?string,status:int,persist:?string}
     */
    private function decideRedirect(Request $request, Site $currentSite, LanguageRedirectSettingsModel $settings): array
    {
        $decision = ['source' => 'none', 'url' => null, 'status' => (int)$settings->redirectStatusCode, 'persist' => null];
        $path = trim((string)$request->getPathInfo(), '/');
        $queryParam = $settings->persistQueryParam;
        $requested = $queryParam !== '' ? $request->getQueryParam($queryParam) : null;
        $requestedSite = is_string($requested) ? $this->resolveSiteForLanguage($requested) : null;
        // Several site groups can share a language: stay on the current site when it already matches.
        if ($requestedSite instanceof Site && $this->normalizeLanguage($requested) === $this->normalizeLanguage((string)$currentSite->language)) {
            $requestedSite = $currentSite;
        }

        if (
            $requestedSite instanceof Site
            && !$this->isExcludedPath($path, $this->withoutCatchAllPatterns($settings->excludePathPatterns))
        ) {
            $decision['source'] = 'query-param';
            $decision['persist'] = (string)$requestedSite->language;
            if ((int)$requestedSite->id === (int)$currentSite->id) {
                $decision['url'] = $this->urlWithoutQueryParam($request->getAbsoluteUrl(), $queryParam);
                $decision['status'] = 301;
            } else {
                $decision['url'] = $this->resolveTargetUrl(
                    $request,
                    $requestedSite,
                    $this->publicQueryParams($request->getQueryParams(), $queryParam)
                );
            }

            return $decision;
        }

        if ($this->isExcludedPath($path, $settings->excludePathPatterns)) {
            return $decision;
        }

        [$targetSite, $decision['source']] = $this->preferredSite($request, $settings);
        if (!$targetSite instanceof Site || (int)$targetSite->id === (int)$currentSite->id) {
            return $decision;
        }

        // Coming from another page of the website means the visitor picked this language.
        if ($this->isInternalNavigation($request)) {
            $decision['source'] = 'internal-navigation';
            $decision['persist'] = (string)$currentSite->language;
            return $decision;
        }

        if (!$this->isEntrySite($currentSite)) {
            $decision['source'] = 'language-site';
            return $decision;
        }

        $targetUrl = $this->resolveTargetUrl(
            $request,
            $targetSite,
            $this->publicQueryParams($request->getQueryParams(), $queryParam)
        );
        if (!$this->sameUrl($targetUrl, $request->getAbsoluteUrl())) {
            $decision['url'] = $targetUrl;
        }

        return $decision;
    }

    /**
     * The site that suits the visitor: stored preference, browser languages, then
     * the fallback site. Requests that state no language, such as most crawlers,
     * have no preferred site.
     *
     * @return array{0:?Site,1:string}
     */
    private function preferredSite(Request $request, LanguageRedirectSettingsModel $settings): array
    {
        $cookieSite = $this->resolveSiteForLanguage((string)$request->getCookies()->getValue($settings->cookieName, ''));
        if ($cookieSite instanceof Site) {
            return [$cookieSite, 'cookie'];
        }

        $acceptLanguage = (string)$request->getHeaders()->get('Accept-Language', '');
        if ($this->parseAcceptLanguageHeader($acceptLanguage) === []) {
            return [null, 'none'];
        }

        $headerSite = $this->resolvePreferredSiteFromHeader($acceptLanguage);
        return $headerSite instanceof Site
            ? [$headerSite, 'accept-language']
            : [$this->fallbackSite((int)$settings->fallbackSiteId), 'fallback'];
    }

    /**
     * Whether no other site on the same host sits above this one, as `/` does for `/ca`.
     */
    private function isEntrySite(Site $site): bool
    {
        $host = $this->siteHost($site);
        $basePath = $this->siteBasePath($site);
        foreach (Craft::$app->getSites()->getAllSites() as $other) {
            if ((int)$other->id === (int)$site->id || !$other->getBaseUrl() || $this->siteHost($other) !== $host) {
                continue;
            }

            $otherPath = $this->siteBasePath($other);
            if ($basePath !== $otherPath && ($otherPath === '' || str_starts_with($basePath, $otherPath . '/'))) {
                return false;
            }
        }

        return true;
    }

    private function isInternalNavigation(Request $request): bool
    {
        $refererHost = strtolower((string)parse_url((string)$request->getReferrer(), PHP_URL_HOST));
        if ($refererHost === '') {
            return false;
        }

        if ($refererHost === strtolower((string)$request->getHostName())) {
            return true;
        }

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($this->siteHost($site) === $refererHost) {
                return true;
            }
        }

        return false;
    }

    private function siteHost(Site $site): string
    {
        return strtolower((string)parse_url((string)$site->getBaseUrl(), PHP_URL_HOST));
    }

    /**
     * Patterns that exclude every path only switch off automatic redirects; an
     * explicit language in the URL still has to be handled.
     *
     * @param array<int, string> $patterns
     * @return array<int, string>
     */
    private function withoutCatchAllPatterns(array $patterns): array
    {
        return array_values(array_filter(
            $patterns,
            static fn(string $pattern): bool => !in_array(trim($pattern, '^$'), ['.+', '.*', '.'], true)
        ));
    }

    /**
     * Removes one query parameter and leaves the rest of the URL as it was requested.
     */
    private function urlWithoutQueryParam(string $url, string $param): string
    {
        [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
        $pairs = array_filter(
            explode('&', $query),
            static fn(string $pair): bool => $pair !== '' && urldecode(explode('=', $pair, 2)[0]) !== $param
        );

        return $pairs === [] ? $base : $base . '?' . implode('&', $pairs);
    }

    public function persistPreferenceAndRedirect(string $language, ?string $returnUrl = null): Response
    {
        $settings = PragmaticWebToolkit::$plugin->languageRedirectSettings->get();
        $site = $this->resolveSiteForLanguage($language) ?? $this->fallbackSite((int)$settings->fallbackSiteId);

        if ($site instanceof Site) {
            $this->persistLanguagePreference($site->language, $settings->cookieName, $settings->cookieDurationDays);
        }

        $sourceSite = Craft::$app->getSites()->getCurrentSite();
        $targetUrl = $this->sanitizeReturnUrl($returnUrl);
        if ($site instanceof Site) {
            $targetUrl = $this->resolveRedirectUrlForReturn(
                $targetUrl,
                $site,
                $sourceSite instanceof Site ? $sourceSite : $site,
                $settings->persistQueryParam
            );
        }

        if ($targetUrl === null || $targetUrl === '') {
            $fallbackSite = $site instanceof Site ? $site : $this->fallbackSite((int)$settings->fallbackSiteId);
            $targetUrl = $fallbackSite instanceof Site
                ? UrlHelper::siteUrl('', null, null, (int)$fallbackSite->id)
                : UrlHelper::siteUrl('');
        }

        return Craft::$app->getResponse()->redirect($targetUrl, (int)$settings->redirectStatusCode);
    }

    public function switcherUrlForSite(int|string|Site $site, ?ElementInterface $element = null): string
    {
        $targetSite = $this->resolveSite($site);
        if (!$targetSite instanceof Site) {
            return '#';
        }

        return $this->returnUrlForSite($targetSite, $element);
    }

    /**
     * @return array<int, array{site:Site,url:string,isCurrent:bool,language:string}>
     */
    public function switcherLinks(?ElementInterface $element = null, mixed $siteFilter = null): array
    {
        $currentSite = Craft::$app->getSites()->getCurrentSite();
        $links = [];

        foreach ($this->sitesForSwitcher($siteFilter) as $site) {
            $links[] = [
                'site' => $site,
                'url' => $this->switcherUrlForSite($site, $element),
                'isCurrent' => $currentSite instanceof Site && (int)$currentSite->id === (int)$site->id,
                'language' => $this->normalizeLanguage((string)$site->language),
            ];
        }

        return $links;
    }

    /**
     * @return array<int, Site>
     */
    private function sitesForSwitcher(mixed $siteFilter = null): array
    {
        $allSites = Craft::$app->getSites()->getAllSites();

        if ($siteFilter === null || $siteFilter === '' || $siteFilter === []) {
            return $allSites;
        }

        if (is_array($siteFilter) && $this->isAssoc($siteFilter)) {
            $groupFilter = $siteFilter['siteGroup'] ?? $siteFilter['group'] ?? null;
            $sitesFilter = $siteFilter['sites'] ?? $siteFilter['siteIds'] ?? $siteFilter['siteHandles'] ?? null;

            if ($sitesFilter !== null) {
                $resolvedSites = $this->resolveSitesList(is_array($sitesFilter) ? $sitesFilter : [$sitesFilter]);
                if ($groupFilter === null || $groupFilter === '') {
                    return $resolvedSites;
                }

                return array_values(array_filter(
                    $resolvedSites,
                    fn(Site $site): bool => $this->siteMatchesGroup($site, $groupFilter)
                ));
            }

            if ($groupFilter !== null && $groupFilter !== '') {
                return array_values(array_filter(
                    $allSites,
                    fn(Site $site): bool => $this->siteMatchesGroup($site, $groupFilter)
                ));
            }
        }

        if (is_array($siteFilter)) {
            return $this->resolveSitesList($siteFilter);
        }

        return array_values(array_filter(
            $allSites,
            fn(Site $site): bool => $this->siteMatchesGroup($site, $siteFilter)
        ));
    }

    private function shouldHandle(Request $request): bool
    {
        return $request->getIsSiteRequest()
            && !$request->getIsActionRequest()
            && $request->getIsGet()
            && !$request->getAcceptsJson()
            && !$request->getIsAjax()
            && !$request->getIsPreview()
            && !$request->getIsLivePreview();
    }

    /**
     * @param array<int, string> $patterns
     */
    private function isExcludedPath(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $regex = '~' . str_replace('~', '\~', $pattern) . '~i';
            $matched = @preg_match($regex, $path);
            if ($matched === 1) {
                return true;
            }
        }

        return false;
    }

    private function resolvePreferredSiteFromHeader(string $header): ?Site
    {
        foreach ($this->parseAcceptLanguageHeader($header) as $language) {
            $site = $this->resolveSiteForLanguage($language);
            if ($site instanceof Site) {
                return $site;
            }
        }

        return null;
    }

    private function resolveSiteForLanguage(string $language): ?Site
    {
        $normalized = $this->normalizeLanguage($language);
        if ($normalized === '') {
            return null;
        }

        $sites = Craft::$app->getSites()->getAllSites();
        foreach ($sites as $site) {
            if ($this->normalizeLanguage((string)$site->language) === $normalized) {
                return $site;
            }
        }

        $base = $this->baseLanguage($normalized);
        foreach ($sites as $site) {
            if ($this->baseLanguage((string)$site->language) === $base) {
                return $site;
            }
        }

        return null;
    }

    private function fallbackSite(int $fallbackSiteId): ?Site
    {
        if ($fallbackSiteId > 0) {
            $fallbackSite = Craft::$app->getSites()->getSiteById($fallbackSiteId);
            if ($fallbackSite instanceof Site) {
                return $fallbackSite;
            }
        }

        $primarySite = Craft::$app->getSites()->getPrimarySite();
        return $primarySite instanceof Site ? $primarySite : null;
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    protected function resolveTargetUrl(Request $request, Site $targetSite, array $queryParams): string
    {
        $path = trim((string)$request->getPathInfo(), '/');
        if ($path === '') {
            return UrlHelper::siteUrl('', $queryParams, null, (int)$targetSite->id);
        }

        $localizedElementUrl = $this->localizedElementUrl($targetSite);
        if ($localizedElementUrl !== null) {
            return $this->appendQueryParams($localizedElementUrl, $queryParams);
        }

        return UrlHelper::siteUrl('', $queryParams, null, (int)$targetSite->id);
    }

    private function localizedElementUrl(Site $targetSite): ?string
    {
        $urlManager = Craft::$app->getUrlManager();
        if (!method_exists($urlManager, 'getMatchedElement')) {
            return null;
        }

        $matchedElement = $urlManager->getMatchedElement();
        if (!$matchedElement instanceof ElementInterface) {
            return null;
        }

        $canonicalId = (int)($matchedElement->canonicalId ?? $matchedElement->id ?? 0);
        if ($canonicalId <= 0) {
            return null;
        }

        $localized = Craft::$app->getElements()->getElementById($canonicalId, $matchedElement::class, (int)$targetSite->id);
        if (!$localized instanceof ElementInterface) {
            return null;
        }

        $url = (string)($localized->getUrl() ?? '');
        return $url !== '' ? $url : null;
    }

    private function persistLanguagePreference(string $language, string $cookieName, int $days): void
    {
        Craft::$app->getResponse()->getCookies()->add(new Cookie([
            'name' => $cookieName,
            'value' => $this->normalizeLanguage($language),
            'expire' => time() + (86400 * max(1, $days)),
            'httpOnly' => false,
            'sameSite' => Cookie::SAME_SITE_LAX,
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function parseAcceptLanguageHeader(string $header): array
    {
        $languages = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            [$code, $params] = array_pad(explode(';', $part, 2), 2, '');
            $q = 1.0;
            if ($params !== '' && preg_match('/q=([0-9.]+)/i', $params, $matches)) {
                $q = (float)$matches[1];
            }

            $normalized = $this->normalizeLanguage($code);
            if ($normalized === '') {
                continue;
            }

            $languages[] = ['code' => $normalized, 'q' => $q];
        }

        usort(
            $languages,
            static fn(array $a, array $b): int => $b['q'] <=> $a['q']
        );

        return array_values(array_unique(array_map(static fn(array $item): string => $item['code'], $languages)));
    }

    private function normalizeLanguage(string $language): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($language)));
        return preg_replace('/[^a-z0-9-]/', '', $normalized) ?? '';
    }

    private function baseLanguage(string $language): string
    {
        return explode('-', $this->normalizeLanguage($language))[0] ?? '';
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    private function appendQueryParams(string $url, array $queryParams): string
    {
        if ($queryParams === []) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';
        return $url . $separator . http_build_query($queryParams);
    }

    private function sanitizeReturnUrl(?string $returnUrl): ?string
    {
        $returnUrl = trim((string)$returnUrl);
        if ($returnUrl === '') {
            return null;
        }

        if (UrlHelper::isAbsoluteUrl($returnUrl)) {
            return $returnUrl;
        }

        return UrlHelper::siteUrl(ltrim($returnUrl, '/'));
    }

    private function resolveRedirectUrlForReturn(?string $returnUrl, Site $site, Site $sourceSite, string $queryParam): ?string
    {
        if ($returnUrl === null || $returnUrl === '') {
            return null;
        }

        $parsed = parse_url($returnUrl);
        if ($parsed === false) {
            return null;
        }

        $path = $this->normalizeReturnPathForSite((string)($parsed['path'] ?? ''), $sourceSite);
        parse_str((string)($parsed['query'] ?? ''), $queryParams);
        $queryParams = $this->publicQueryParams($queryParams, $queryParam);

        if ($path === '') {
            return UrlHelper::siteUrl('', $queryParams, null, (int)$site->id);
        }

        return UrlHelper::siteUrl($path, $queryParams, null, (int)$site->id);
    }

    private function normalizeReturnPathForSite(string $path, Site $sourceSite): string
    {
        $trimmedPath = ltrim($path, '/');
        $basePath = $this->siteBasePath($sourceSite);
        if ($basePath !== '' && str_starts_with($trimmedPath, $basePath . '/')) {
            $trimmedPath = substr($trimmedPath, strlen($basePath) + 1);
        } elseif ($trimmedPath === $basePath) {
            $trimmedPath = '';
        }

        return trim($trimmedPath, '/');
    }

    private function siteBasePath(Site $site): string
    {
        $baseUrl = (string)($site->getBaseUrl() ?? '');
        if ($baseUrl === '') {
            return '';
        }

        $path = trim((string)(parse_url($baseUrl, PHP_URL_PATH) ?? ''), '/');
        return $path;
    }

    private function resolveSite(int|string|Site $site): ?Site
    {
        if ($site instanceof Site) {
            return $site;
        }

        if (is_int($site) || ctype_digit((string)$site)) {
            $resolved = Craft::$app->getSites()->getSiteById((int)$site);
            return $resolved instanceof Site ? $resolved : null;
        }

        $resolved = Craft::$app->getSites()->getSiteByHandle((string)$site);
        return $resolved instanceof Site ? $resolved : null;
    }

    /**
     * @param array<int|string, mixed> $sites
     * @return array<int, Site>
     */
    private function resolveSitesList(array $sites): array
    {
        $resolvedSites = [];
        $seen = [];

        foreach ($sites as $siteRef) {
            $site = $this->resolveSite($siteRef);
            if (!$site instanceof Site) {
                continue;
            }

            if (isset($seen[$site->id])) {
                continue;
            }

            $seen[$site->id] = true;
            $resolvedSites[] = $site;
        }

        return $resolvedSites;
    }

    private function siteMatchesGroup(Site $site, mixed $groupFilter): bool
    {
        $groupId = (int)($site->groupId ?? 0);
        if ($groupId > 0 && (is_int($groupFilter) || ctype_digit((string)$groupFilter))) {
            return $groupId === (int)$groupFilter;
        }

        $sitesService = Craft::$app->getSites();
        if (!method_exists($sitesService, 'getAllGroups')) {
            return false;
        }

        $normalizedFilter = trim(strtolower((string)$groupFilter));
        if ($normalizedFilter === '') {
            return false;
        }

        foreach ((array)$sitesService->getAllGroups() as $group) {
            $candidateId = (int)($group->id ?? 0);
            if ($candidateId !== $groupId) {
                continue;
            }

            $groupUid = trim(strtolower((string)($group->uid ?? '')));
            $groupName = trim(strtolower((string)($group->name ?? '')));
            $groupHandle = trim(strtolower((string)($group->handle ?? '')));

            return $normalizedFilter === (string)$candidateId
                || ($groupUid !== '' && $normalizedFilter === $groupUid)
                || ($groupName !== '' && $normalizedFilter === $groupName)
                || ($groupHandle !== '' && $normalizedFilter === $groupHandle);
        }

        return false;
    }

    private function isAssoc(array $array): bool
    {
        return array_keys($array) !== range(0, count($array) - 1);
    }

    private function returnUrlForSite(Site $targetSite, ?ElementInterface $element = null): string
    {
        $request = Craft::$app->getRequest();
        $settings = PragmaticWebToolkit::$plugin->languageRedirectSettings->get();
        $queryParams = $this->publicQueryParams($request->getQueryParams(), $settings->persistQueryParam);

        $referenceElement = $element ?? $this->matchedElement();
        if ($referenceElement instanceof ElementInterface) {
            $localized = $this->localizedElementForSite($referenceElement, $targetSite);
            $localizedUrl = $localized instanceof ElementInterface ? (string)($localized->getUrl() ?? '') : '';
            if ($localizedUrl !== '') {
                return $this->appendQueryParams($localizedUrl, $queryParams);
            }
        }

        $path = trim((string)$request->getPathInfo(), '/');
        return $this->sitePathUrl($targetSite, $path, $queryParams);
    }

    private function matchedElement(): ?ElementInterface
    {
        $urlManager = Craft::$app->getUrlManager();
        if (!method_exists($urlManager, 'getMatchedElement')) {
            return null;
        }

        $matchedElement = $urlManager->getMatchedElement();
        return $matchedElement instanceof ElementInterface ? $matchedElement : null;
    }

    private function localizedElementForSite(ElementInterface $element, Site $targetSite): ?ElementInterface
    {
        $canonicalId = (int)($element->canonicalId ?? $element->id ?? 0);
        if ($canonicalId <= 0) {
            return null;
        }

        $localized = Craft::$app->getElements()->getElementById($canonicalId, $element::class, (int)$targetSite->id);
        return $localized instanceof ElementInterface ? $localized : null;
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    private function publicQueryParams(array $queryParams, string $languageParam): array
    {
        unset($queryParams[$languageParam], $queryParams['returnUrl']);

        $pathParam = trim((string)(Craft::$app->getConfig()->getGeneral()->pathParam ?? 'p'));
        if ($pathParam !== '') {
            unset($queryParams[$pathParam]);
        }

        return $queryParams;
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    private function sitePathUrl(Site $site, string $path, array $queryParams = []): string
    {
        $baseUrl = trim((string)($site->getBaseUrl() ?? ''));
        if ($baseUrl === '') {
            return UrlHelper::siteUrl($path, $queryParams, null, (int)$site->id);
        }

        $url = rtrim($baseUrl, '/');
        $normalizedPath = trim($path, '/');
        if ($normalizedPath !== '') {
            $url .= '/' . $normalizedPath;
        }

        return $this->appendQueryParams($url, $queryParams);
    }

    private function sameUrl(string $a, string $b): bool
    {
        return rtrim($a, '/') === rtrim($b, '/');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function debugLog(bool $enabled, array $payload): void
    {
        if (!$enabled) {
            return;
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        Craft::info('Language redirect debug: ' . ($json ?: '[unserializable payload]'), __METHOD__);
    }
}
