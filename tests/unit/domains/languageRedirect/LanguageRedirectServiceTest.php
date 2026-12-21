<?php

namespace pragmatic\webtoolkit\tests\unit\domains\languageRedirect;

use Craft;
use craft\models\Site;
use craft\web\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pragmatic\webtoolkit\domains\languageRedirect\models\LanguageRedirectSettingsModel;
use pragmatic\webtoolkit\domains\languageRedirect\services\LanguageRedirectService;
use ReflectionMethod;
use yii\web\CookieCollection;
use yii\web\HeaderCollection;

/**
 * Checks which requests redirect by language, so language URLs stay reachable for crawlers.
 */
class LanguageRedirectServiceTest extends TestCase
{
    private mixed $previousApp = null;
    /** @var array<string, Site> */
    private array $sites = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Craft::$app ?? null;
        $this->sites = [
            'es' => $this->site(1, 'es', 'https://example.test/'),
            'ca' => $this->site(2, 'ca', 'https://example.test/ca'),
            'en' => $this->site(3, 'en', 'https://example.test/en'),
        ];
        Craft::$app = new LanguageRedirectTestApplication(array_values($this->sites));
    }

    protected function tearDown(): void
    {
        Craft::$app = $this->previousApp;
        parent::tearDown();
    }

    /**
     * @return array<string, array{0:string,1:string,2:array<string,string>,3:?string,4:?string,5?:int}>
     */
    public static function requests(): array
    {
        // current site, URL, request state, expected redirect, expected stored language, expected status
        return [
            'crawler on root' => ['es', 'https://example.test/', [], null, null],
            'crawler on /ca/' => ['ca', 'https://example.test/ca/', [], null, null],
            'crawler on /en/' => ['en', 'https://example.test/en/', [], null, null],
            'wildcard language on /ca/' => ['ca', 'https://example.test/ca/', ['accept' => '*'], null, null],
            'Catalan browser on /en/' => ['en', 'https://example.test/en/', ['accept' => 'ca'], null, null],
            'cookie on another language site' => ['en', 'https://example.test/en/', ['cookie' => 'ca'], null, null],
            'Spanish browser on root' => ['es', 'https://example.test/', ['accept' => 'es-ES,es;q=0.9'], null, null],
            'unknown browser language on root' => ['es', 'https://example.test/', ['accept' => 'de'], null, null],
            'picked Spanish from /ca/' => ['es', 'https://example.test/', ['accept' => 'ca', 'referrer' => 'https://example.test/ca/'], null, 'es'],
            'picked English from root' => ['en', 'https://example.test/en/', ['cookie' => 'ca', 'referrer' => 'https://example.test/'], null, 'en'],
            'old link on own language' => ['ca', 'https://example.test/ca/colleccio?lang=ca', [], 'https://example.test/ca/colleccio', 'ca', 301],
            'old link on language home' => ['ca', 'https://example.test/ca/?lang=ca', [], 'https://example.test/ca/', 'ca', 301],
            'old link keeps encoding, page and other parameters' => ['ca', 'https://example.test/ca/vi-dol%C3%A7/p2?a=1&lang=ca&b=x%20y', [], 'https://example.test/ca/vi-dol%C3%A7/p2?a=1&b=x%20y', 'ca', 301],
            'parameter with an unknown language' => ['ca', 'https://example.test/ca/docs?lang=php', [], null, null],
            'parameter on an excluded path' => ['es', 'https://example.test/api/items?lang=es', [], null, null],
            'inner page with another preference' => ['es', 'https://example.test/coleccion', ['accept' => 'ca'], null, null],
        ];
    }

    /**
     * @param array<string, string> $state
     */
    #[DataProvider('requests')]
    public function testRedirectDecision(string $site, string $url, array $state, ?string $redirect, ?string $persist, int $status = 302): void
    {
        $decision = $this->decide(new LanguageRedirectService(), $site, $url, $state);

        self::assertSame($redirect, $decision['url']);
        self::assertSame($persist, $decision['persist']);
        self::assertSame($status, $decision['status']);
    }

    /**
     * @return array<string, array{0:string,1:array<string,string>,2:string}>
     */
    public static function redirectsToAnotherSite(): array
    {
        return [
            'Catalan browser on root' => ['https://example.test/', ['accept' => 'ca'], 'ca'],
            'cookie wins over browser' => ['https://example.test/', ['accept' => 'ca', 'cookie' => 'en'], 'en'],
            'external referrer' => ['https://example.test/', ['accept' => 'ca', 'referrer' => 'https://www.google.com/'], 'ca'],
            'explicit language on an inner page' => ['https://example.test/coleccion?lang=ca', [], 'ca'],
        ];
    }

    /**
     * @param array<string, string> $state
     */
    #[DataProvider('redirectsToAnotherSite')]
    public function testRedirectsTemporarilyToAnotherSite(string $url, array $state, string $target): void
    {
        $decision = $this->decide(new LanguageRedirectServiceFixture(), 'es', $url, $state);

        self::assertSame('target:' . $target, $decision['url']);
        self::assertSame(302, $decision['status']);
    }

    public function testStaysOnTheCurrentSiteWhenGroupsShareALanguage(): void
    {
        $other = $this->site(4, 'es', 'https://other.test/');
        $this->sites['other'] = $other;
        Craft::$app = new LanguageRedirectTestApplication(array_values($this->sites));

        $decision = $this->decide(new LanguageRedirectService(), 'other', 'https://other.test/page?lang=es', []);

        self::assertSame('https://other.test/page', $decision['url']);
        self::assertSame(301, $decision['status']);
    }

    /**
     * @param array<string, string> $state
     * @return array{source:string,url:?string,status:int,persist:?string}
     */
    private function decide(LanguageRedirectService $service, string $siteKey, string $url, array $state): array
    {
        $site = $this->sites[$siteKey];
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $base = trim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/');
        $path = trim((string)substr(trim((string)parse_url($url, PHP_URL_PATH), '/'), strlen($base)), '/');

        $headers = new HeaderCollection();
        if (isset($state['accept'])) {
            $headers->set('Accept-Language', $state['accept']);
        }
        $cookies = $this->createMock(CookieCollection::class);
        $cookies->method('getValue')->willReturn($state['cookie'] ?? '');

        $request = $this->createMock(Request::class);
        $request->method('getPathInfo')->willReturn($path);
        $request->method('getAbsoluteUrl')->willReturn($url);
        $request->method('getHostName')->willReturn((string)parse_url($url, PHP_URL_HOST));
        $request->method('getReferrer')->willReturn($state['referrer'] ?? null);
        $request->method('getHeaders')->willReturn($headers);
        $request->method('getCookies')->willReturn($cookies);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getQueryParam')->willReturnCallback(
            static fn(string $name, mixed $default = null): mixed => $query[$name] ?? $default
        );

        $method = new ReflectionMethod(LanguageRedirectService::class, 'decideRedirect');
        return $method->invoke($service, $request, $site, new LanguageRedirectTestSettings());
    }

    private function site(int $id, string $language, string $baseUrl): Site
    {
        $site = $this->getMockBuilder(Site::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBaseUrl'])
            ->getMock();
        $site->method('getBaseUrl')->willReturn($baseUrl);
        $site->id = $id;
        $site->language = $language;

        return $site;
    }
}

class LanguageRedirectTestSettings extends LanguageRedirectSettingsModel
{
    public function __construct()
    {
    }
}

/**
 * Names the chosen site instead of building its URL, which needs a full Craft app.
 */
class LanguageRedirectServiceFixture extends LanguageRedirectService
{
    protected function resolveTargetUrl(Request $request, Site $targetSite, array $queryParams): string
    {
        return 'target:' . $targetSite->language;
    }
}

class LanguageRedirectTestApplication
{
    /** @param array<int, Site> $sites */
    public function __construct(private array $sites)
    {
    }

    public function getSites(): self
    {
        return $this;
    }

    /** @return array<int, Site> */
    public function getAllSites(): array
    {
        return $this->sites;
    }

    public function getPrimarySite(): Site
    {
        return $this->sites[0];
    }

    public function getConfig(): self
    {
        return $this;
    }

    public function getGeneral(): object
    {
        return (object)['pathParam' => 'p'];
    }
}
