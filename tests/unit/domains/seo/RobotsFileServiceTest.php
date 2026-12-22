<?php

namespace pragmatic\webtoolkit\tests\unit\domains\seo;

use PHPUnit\Framework\TestCase;
use pragmatic\webtoolkit\domains\seo\services\RobotsFileService;

/**
 * Covers when robots.txt is published as a file, and that other people's files are left alone.
 */
class RobotsFileServiceTest extends TestCase
{
    private const RULES = "User-agent: *\nDisallow:\n\nSitemap: https://example.com/sitemap.xml\n";
    private const HOST_RULES = "User-agent: Googlebot\nDisallow:\nCrawl-delay: 300\n\nUser-agent: *\nDisallow: /\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pwt-robots-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @chmod($this->dir, 0755);
        @unlink($this->dir . '/robots.txt');
        rmdir($this->dir);
    }

    public function testNoFileIsWrittenWhenCraftAnswers(): void
    {
        $service = $this->service('served');

        self::assertSame('served', $service->sync(true));
        self::assertFileDoesNotExist($this->dir . '/robots.txt');
    }

    public function testAnUnclearAnswerWritesNothing(): void
    {
        self::assertSame('unknown', $this->service('unknown')->sync(true));
        self::assertFileDoesNotExist($this->dir . '/robots.txt');
    }

    public function testTheFileIsPublishedWhenTheServerAnswers(): void
    {
        $service = $this->service('foreign');

        self::assertSame('unknown', $service->sync(false), 'Without asking the server nothing is written.');
        self::assertFileDoesNotExist($this->dir . '/robots.txt');

        self::assertSame('published', $service->sync(true));
        self::assertSame(RobotsFileService::MARKER . "\n" . self::RULES, $this->contents());
    }

    public function testThePublishedFileFollowsTheRulesAndSurvivesDeploysWithoutAskingAgain(): void
    {
        $service = $this->service('foreign');
        $service->sync(true);
        $service->rules = "User-agent: *\nDisallow: /private\n";

        self::assertSame('published', $service->sync(false));
        self::assertStringContainsString('Disallow: /private', $this->contents());

        unlink($this->dir . '/robots.txt');
        self::assertSame('published', $service->sync(false));
        self::assertStringContainsString('Disallow: /private', $this->contents());
        self::assertSame(1, $service->probes);
    }

    public function testSomeoneElsesFileIsNeverChanged(): void
    {
        $service = $this->service('foreign');
        file_put_contents($this->dir . '/robots.txt', "User-agent: *\nDisallow: /old\n");

        self::assertSame('foreign', $service->sync(true));
        $service->rules = null;
        $service->sync(true);
        self::assertSame("User-agent: *\nDisallow: /old\n", $this->contents());
    }

    public function testRemovingTheMarkerHandsTheFileOver(): void
    {
        $service = $this->service('foreign');
        $service->sync(true);
        file_put_contents($this->dir . '/robots.txt', "User-agent: *\nDisallow: /mine\n");

        self::assertSame('foreign', $service->sync(true));
        self::assertSame("User-agent: *\nDisallow: /mine\n", $this->contents());
    }

    public function testAHandmadeFileWithTheSameRulesIsTakenOver(): void
    {
        $service = $this->service('served');
        file_put_contents($this->dir . '/robots.txt', str_replace("\n", "\r\n", rtrim(self::RULES)));

        self::assertSame('published', $service->sync(false));
        self::assertTrue(RobotsFileService::isManaged($this->contents()));
        self::assertSame(0, $service->probes);
    }

    public function testOneFileIsNotPublishedForSeveralDomains(): void
    {
        $service = $this->service('foreign');
        $service->multipleHosts = true;

        self::assertSame('multiple_hosts', $service->sync(true));
        self::assertFileDoesNotExist($this->dir . '/robots.txt');

        $service->answer = 'served';
        self::assertSame('served', $service->sync(true), 'Several domains are fine when Craft answers.');
    }

    public function testNothingHappensWhenItIsOff(): void
    {
        $service = $this->service('foreign');
        $service->enabled = false;

        self::assertSame('off', $service->sync(true));
        self::assertFileDoesNotExist($this->dir . '/robots.txt');
    }

    public function testTheManagedFileIsRemovedWhenThereAreNoRules(): void
    {
        $service = $this->service('foreign');
        $service->sync(true);
        $service->rules = null;

        self::assertSame('off', $service->sync(false));
        self::assertFileDoesNotExist($this->dir . '/robots.txt');
    }

    public function testAnUnwritableWebRootIsReportedAndRetried(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores permissions.');
        }
        $service = $this->service('foreign');
        chmod($this->dir, 0555);
        self::assertSame('unwritable', $service->sync(true));

        chmod($this->dir, 0755);
        self::assertSame('published', $service->sync(false));
    }

    public function testClassifiesWhoAnswered(): void
    {
        $classify = [RobotsFileService::class, 'classifyAnswer'];

        self::assertSame('served', $classify(200, true, 'anything', self::RULES));
        self::assertSame('served', $classify(200, false, self::RULES, self::RULES));
        self::assertSame('foreign', $classify(200, false, self::HOST_RULES, self::RULES));
        self::assertSame('foreign', $classify(404, false, '<h1>Not Found</h1>', self::RULES));
        self::assertSame('unknown', $classify(200, false, '<html>User-agent: check</html>', self::RULES));
        self::assertSame('unknown', $classify(200, false, '', self::RULES));
        foreach ([401, 403, 429, 500, 503] as $status) {
            self::assertSame('unknown', $classify($status, false, '', self::RULES));
        }
    }

    private function contents(): string
    {
        return (string)file_get_contents($this->dir . '/robots.txt');
    }

    private function service(string $answer): RobotsFileService
    {
        $service = new class extends RobotsFileService {
            public string $dir = '';
            public string $answer = '';
            public ?string $rules = null;
            public bool $enabled = true;
            public bool $multipleHosts = false;
            public int $probes = 0;
            /** @var array{status: string, managed: bool} */
            public array $state = ['status' => 'unknown', 'managed' => false];

            protected function isEnabled(): bool
            {
                return $this->enabled;
            }

            protected function filePath(): ?string
            {
                return $this->dir . '/robots.txt';
            }

            protected function rules(): ?string
            {
                return $this->rules;
            }

            protected function hasMultipleHosts(): bool
            {
                return $this->multipleHosts;
            }

            protected function probe(string $rules): string
            {
                $this->probes++;

                return $this->answer;
            }

            protected function loadState(): array
            {
                return $this->state;
            }

            protected function saveState(array $state): void
            {
                $this->state = $state;
            }
        };
        $service->dir = $this->dir;
        $service->answer = $answer;
        $service->rules = self::RULES;

        return $service;
    }
}
