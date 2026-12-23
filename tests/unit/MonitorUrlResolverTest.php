<?php

namespace pragmatic\webtoolkit\tests\unit;

use Craft;
use craft\elements\Entry;
use PHPUnit\Framework\TestCase;
use pragmatic\webtoolkit\PragmaticWebToolkit;
use pragmatic\webtoolkit\services\DomainManager;
use pragmatic\webtoolkit\services\MonitorService;
use pragmatic\webtoolkit\services\MonitorUrlResolver;
use ReflectionClass;
use ReflectionProperty;

/**
 * Covers how PWM's URLs are matched to a Craft site before they are resolved.
 */
class MonitorUrlResolverTest extends TestCase
{
    private const SITES = [
        ['id' => 1, 'handle' => 'ca', 'base_url' => 'https://www.example.cat/'],
        ['id' => 2, 'handle' => 'es', 'base_url' => 'https://www.example.cat/es/'],
        ['id' => 3, 'handle' => 'en', 'base_url' => 'https://www.example.com'],
    ];

    public function testTheHomepageHasAnEmptyUri(): void
    {
        $match = MonitorUrlResolver::matchSite('https://www.example.cat/', self::SITES);

        self::assertSame('ca', $match['site']['handle']);
        self::assertSame('', $match['uri']);
    }

    public function testTheLongestBasePathWins(): void
    {
        self::assertSame('es', MonitorUrlResolver::matchSite('https://www.example.cat/es/proyectos', self::SITES)['site']['handle']);
        self::assertSame('proyectos', MonitorUrlResolver::matchSite('https://www.example.cat/es/proyectos', self::SITES)['uri']);
        self::assertSame('', MonitorUrlResolver::matchSite('https://www.example.cat/es', self::SITES)['uri']);
        // "/estudi" starts with "/es" but is not inside the Spanish site.
        self::assertSame('ca', MonitorUrlResolver::matchSite('https://www.example.cat/estudi', self::SITES)['site']['handle']);
    }

    public function testAccentsAreDecodedAndHostAndSchemeAreCaseInsensitive(): void
    {
        $match = MonitorUrlResolver::matchSite('HTTP://WWW.Example.cat/pol%C3%ADtica-de-cookies/?a=1#top', self::SITES);

        self::assertSame('ca', $match['site']['handle']);
        self::assertSame('política-de-cookies', $match['uri']);
        self::assertSame('política-de-cookies', MonitorUrlResolver::matchSite('https://www.example.cat/política-de-cookies', self::SITES)['uri']);
    }

    public function testOtherHostsAndSchemesAreExternal(): void
    {
        self::assertNull(MonitorUrlResolver::matchSite('https://example.cat/', self::SITES));
        self::assertNull(MonitorUrlResolver::matchSite('https://www.other.com/', self::SITES));
        self::assertNull(MonitorUrlResolver::matchSite('mailto:hola@example.cat', self::SITES));
        self::assertNull(MonitorUrlResolver::matchSite('/relative', self::SITES));
    }

    public function testRedirectDestinationsBecomeAbsolute(): void
    {
        self::assertSame('https://www.example.cat/nou', MonitorUrlResolver::absoluteUrl('/nou', 'https://www.example.cat/es/'));
        self::assertSame('https://other.com/x', MonitorUrlResolver::absoluteUrl('https://other.com/x', 'https://www.example.cat/'));
    }

    public function testTheTemplatesFingerprintChangesWhenATemplateChanges(): void
    {
        $dir = sys_get_temp_dir().'/pwt-templates-'.uniqid();
        mkdir($dir.'/_partials', 0777, true);
        file_put_contents($dir.'/index.twig', 'a');
        $before = MonitorService::templatesFingerprint($dir);

        self::assertSame($before, MonitorService::templatesFingerprint($dir));
        file_put_contents($dir.'/_partials/footer.twig', 'b');
        self::assertNotSame($before, MonitorService::templatesFingerprint($dir));
        self::assertNull(MonitorService::templatesFingerprint($dir.'/missing'));

        array_map('unlink', [$dir.'/index.twig', $dir.'/_partials/footer.twig']);
        rmdir($dir.'/_partials');
        rmdir($dir);
    }

    public function testALiveEntryWithARouteWorks(): void
    {
        $result = $this->resolveWithEntry(Entry::STATUS_LIVE, ['templates/render', ['template' => 'page']]);

        self::assertSame(MonitorUrlResolver::OK, $result['status']);
        self::assertSame('element', $result['kind']);
    }

    public function testALiveEntryWithoutARouteIsNotFound(): void
    {
        $result = $this->resolveWithEntry(Entry::STATUS_LIVE, null);

        self::assertSame(['status' => MonitorUrlResolver::NOT_FOUND, 'site' => 'ca'], $result);
    }

    public function testATemplateStillAnswersWhenTheEntryHasNoRoute(): void
    {
        $result = $this->resolveWithEntry(Entry::STATUS_LIVE, null, true);

        self::assertSame(MonitorUrlResolver::OK, $result['status']);
        self::assertSame('template', $result['kind']);
    }

    public function testADisabledEntryIsStillReportedAsDisabled(): void
    {
        self::assertSame(MonitorUrlResolver::DISABLED, $this->resolveWithEntry(Entry::STATUS_DISABLED, null)['status']);
    }

    /**
     * Resolves a URL whose URI belongs to an entry, on an install without redirects or custom routes.
     *
     * @param array<mixed>|null $route
     * @return array<string,mixed>
     */
    private function resolveWithEntry(string $status, ?array $route, bool $templateExists = false): array
    {
        $previousApp = Craft::$app ?? null;
        $pluginProperty = new ReflectionProperty(PragmaticWebToolkit::class, 'plugin');
        $previousPlugin = $pluginProperty->isInitialized() ? $pluginProperty->getValue() : null;

        $previousWebroot = Craft::getAlias('@webroot', false);

        try {
            Craft::setAlias('@webroot', __DIR__);
            $app = new MonitorUrlResolverApplication($templateExists);
            Craft::$app = $app;

            $entry = $this->getMockBuilder(Entry::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getStatus', 'getRoute'])
                ->getMock();
            $entry->id = 7;
            $entry->method('getStatus')->willReturn($status);
            $entry->method('getRoute')->willReturn($route);
            $app->entry = $entry;

            $domains = $this->createMock(DomainManager::class);
            $domains->method('isEnabled')->willReturn(false);
            $plugin = (new ReflectionClass(PragmaticWebToolkit::class))->newInstanceWithoutConstructor();
            $plugin->set('domains', $domains);
            PragmaticWebToolkit::$plugin = $plugin;

            return (new MonitorUrlResolver())->resolve('https://www.example.cat/item-de-navegacio/main-menu');
        } finally {
            Craft::setAlias('@webroot', $previousWebroot === false ? null : $previousWebroot);
            Craft::$app = $previousApp;
            if ($previousPlugin !== null) {
                $pluginProperty->setValue(null, $previousPlugin);
            }
        }
    }
}

/**
 * The parts of a Craft application the resolver uses, with one entry behind every URI.
 */
class MonitorUrlResolverApplication
{
    public string $language = 'ca';
    public ?Entry $entry = null;

    /** @var array<int,mixed> */
    public array $rules = [];

    public function __construct(private readonly bool $templateExists) {}

    public function getIsInstalled(): bool
    {
        return false;
    }

    public function getBasePath(): string
    {
        return dirname((string)(new ReflectionClass(Craft::class))->getFileName());
    }

    public function getSites(): self
    {
        return $this;
    }

    /** @return array<int,object> */
    public function getAllSites(): array
    {
        return [new class {
            public int $id = 1;
            public string $handle = 'ca';
            public bool $hasUrls = true;

            public function getBaseUrl(): string
            {
                return 'https://www.example.cat/';
            }
        }];
    }

    public function getElements(): self
    {
        return $this;
    }

    public function getElementByUri(string $uri, int $siteId): ?Entry
    {
        return $this->entry;
    }

    public function getUrlManager(): self
    {
        return $this;
    }

    public function getView(): self
    {
        return $this;
    }

    public function doesTemplateExist(): bool
    {
        return $this->templateExists;
    }

    public function getI18n(): self
    {
        return $this;
    }

    /** @param array<string,mixed> $params */
    public function translate(string $category, string $message, array $params = [], ?string $language = null): string
    {
        return $message;
    }
}
