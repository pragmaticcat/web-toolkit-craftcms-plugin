<?php

namespace pragmatic\webtoolkit\domains\seo\services;

use Craft;
use craft\helpers\App;
use craft\models\Site;
use pragmatic\webtoolkit\jobs\CheckRobotsFileJob;
use pragmatic\webtoolkit\PragmaticWebToolkit;

/**
 * Publishes robots.txt as a file in the web root when the server doesn't let Craft answer
 * /robots.txt. Some hosts serve their own restrictive robots.txt to any site without that
 * file, so the plugin's route never runs. Where the route works, no file is written.
 *
 * Only files that start with the plugin's marker, or that already say the same, are changed.
 */
class RobotsFileService
{
    public const MARKER = '# Managed by Pragmatic Web Toolkit. Edit these rules in Craft, or delete this line to edit the file by hand.';
    /** Sent with the robots.txt that Craft serves, so a check can tell who answered. */
    public const HEADER = 'X-PWT-Robots';

    public const STATUS_OFF = 'off';
    /** Craft answers /robots.txt, so no file is needed. */
    public const STATUS_SERVED = 'served';
    /** The plugin keeps the file up to date. */
    public const STATUS_PUBLISHED = 'published';
    /** Someone else's file is in the web root and is left alone. */
    public const STATUS_FOREIGN = 'foreign';
    /** The server hides Craft's robots.txt, but the file can't be written. */
    public const STATUS_UNWRITABLE = 'unwritable';
    /** The server hides Craft's robots.txt, but one file can't serve several domains. */
    public const STATUS_MULTIPLE_HOSTS = 'multiple_hosts';
    /** There is no file and nobody has asked the server yet, or its answer was unclear. */
    public const STATUS_UNKNOWN = 'unknown';

    private const STORE_KEY = 'seo.robots_file';
    private const CHECK_SECONDS = 600;
    private const PROBE_SECONDS = 21600;

    /**
     * Checks the file at most once every ten minutes. Restores a file lost in a deploy, and
     * every six hours asks the server who answers /robots.txt, in a queue job. Never throws.
     */
    public function check(): void
    {
        try {
            if (!Craft::$app->getCache()->add('pwt-robots-file-check', true, self::CHECK_SECONDS)) {
                return;
            }
            $this->refresh();
        } catch (\Throwable $e) {
            Craft::warning('Could not check robots.txt: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Updates the file right away, such as after its rules change. Never throws.
     */
    public function refresh(): void
    {
        try {
            if ($this->sync(false) !== self::STATUS_UNKNOWN) {
                return;
            }
            $key = ['pwt-robots-file-probe', $this->hostInfo()];
            if (Craft::$app->getCache()->add($key, true, self::PROBE_SECONDS)) {
                Craft::$app->getQueue()->push(new CheckRobotsFileJob());
            }
        } catch (\Throwable $e) {
            Craft::warning('Could not update robots.txt: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Brings the file in line with the rules and returns the resulting status.
     *
     * @param bool $probe Whether to request /robots.txt when only the server's answer can tell.
     */
    public function sync(bool $probe): string
    {
        $path = $this->isEnabled() ? $this->filePath() : null;
        if ($path === null) {
            return self::STATUS_OFF;
        }

        $state = $this->loadState();
        $rules = $this->rules();
        $existing = is_file($path) ? (string)@file_get_contents($path) : null;

        if ($rules === null) {
            // The SEO domain is off or no site has URLs, so the plugin has nothing to publish.
            $this->removeFile();
            return $this->remember($state, self::STATUS_OFF, false);
        }

        if ($existing !== null) {
            if (!self::isManaged($existing) && !self::sameRules($existing, $rules)) {
                return $this->remember($state, self::STATUS_FOREIGN, false);
            }
            if ($this->hasMultipleHosts()) {
                $this->removeFile();
                return $this->remember($state, self::STATUS_MULTIPLE_HOSTS, false);
            }

            return $this->publish($path, $existing, $rules, $state);
        }

        // A file that was published here and is gone was lost in a deploy: no need to ask again.
        if (!$state['managed']) {
            if (!$probe) {
                // The last answer stands until the next request; the caller queues it.
                return self::STATUS_UNKNOWN;
            }
            $answer = $this->probe($rules);
            if ($answer !== self::STATUS_FOREIGN) {
                return $this->remember($state, $answer, false);
            }
        }

        if ($this->hasMultipleHosts()) {
            return $this->remember($state, self::STATUS_MULTIPLE_HOSTS, false);
        }

        return $this->publish($path, null, $rules, $state);
    }

    /**
     * The status found by the last check.
     */
    public function status(): string
    {
        return $this->loadState()['status'];
    }

    /**
     * Deletes the file if the plugin manages it.
     */
    public function removeFile(): void
    {
        $path = $this->filePath();
        if ($path !== null && is_file($path) && self::isManaged((string)@file_get_contents($path))) {
            @unlink($path);
        }
    }

    public static function isManaged(string $contents): bool
    {
        return str_starts_with(ltrim($contents, "\xEF\xBB\xBF \t\r\n"), self::MARKER);
    }

    /**
     * Whether two robots.txt say the same, ignoring the marker, line endings and outer blank space.
     */
    public static function sameRules(string $a, string $b): bool
    {
        $normalize = static function(string $rules): string {
            $lines = array_map('rtrim', preg_split('/\r\n|\r|\n/', str_replace(self::MARKER, '', $rules)) ?: []);

            return trim(implode("\n", $lines), "\xEF\xBB\xBF \t\n");
        };

        return $normalize($a) === $normalize($b);
    }

    /**
     * Who answered /robots.txt: Craft (served), the server (foreign) or unclear (unknown).
     * A 404 also means the server: Craft always has a robots.txt while the SEO domain is on.
     */
    public static function classifyAnswer(int $statusCode, bool $hasHeader, string $body, string $rules): string
    {
        if ($hasHeader || ($statusCode === 200 && self::sameRules($body, $rules))) {
            return self::STATUS_SERVED;
        }
        if ($statusCode === 404) {
            return self::STATUS_FOREIGN;
        }
        $looksLikeRobots = !str_contains($body, '<') && preg_match('/^\s*(user-agent|disallow|sitemap)\s*:/mi', $body);

        return $statusCode === 200 && $looksLikeRobots ? self::STATUS_FOREIGN : self::STATUS_UNKNOWN;
    }

    /**
     * Off in devMode, so a local copy never writes its own URLs into the project, and with
     * PWT_ROBOTS_FILE=false.
     */
    protected function isEnabled(): bool
    {
        $setting = App::env('PWT_ROBOTS_FILE');

        return !Craft::$app->getConfig()->getGeneral()->devMode
            && ($setting === null || $setting === '' || filter_var($setting, FILTER_VALIDATE_BOOLEAN));
    }

    protected function filePath(): ?string
    {
        $webroot = Craft::getAlias('@webroot', false);

        // Console requests may guess the web root, so it has to look like one.
        return is_string($webroot) && is_file($webroot . '/index.php') ? $webroot . '/robots.txt' : null;
    }

    /**
     * The robots.txt Craft serves at the root of the domain, or null when it serves none.
     */
    protected function rules(): ?string
    {
        $site = $this->rootSite();
        $hostInfo = $this->hostInfo();
        if ($site === null || $hostInfo === null || !PragmaticWebToolkit::$plugin->domains->isEnabled('seo')) {
            return null;
        }

        return PragmaticWebToolkit::$plugin->seoSitemap->robotsTxt((int)$site->id, (string)parse_url($hostInfo, PHP_URL_HOST), $hostInfo);
    }

    protected function hasMultipleHosts(): bool
    {
        $hosts = array_map(
            static fn(Site $site): string => strtolower((string)parse_url((string)$site->getBaseUrl(), PHP_URL_HOST)),
            $this->sitesWithUrls()
        );

        return count(array_unique($hosts)) > 1;
    }

    protected function probe(string $rules): string
    {
        try {
            $response = Craft::createGuzzleClient(['timeout' => 8, 'connect_timeout' => 4, 'http_errors' => false])
                ->get($this->hostInfo() . '/robots.txt', ['query' => ['pwt' => time()]]);

            return self::classifyAnswer(
                $response->getStatusCode(),
                $response->hasHeader(self::HEADER),
                (string)$response->getBody(),
                $rules
            );
        } catch (\Throwable $e) {
            Craft::info('Could not request robots.txt: ' . $e->getMessage(), __METHOD__);

            return self::STATUS_UNKNOWN;
        }
    }

    /**
     * @return array{status: string, managed: bool}
     */
    protected function loadState(): array
    {
        $state = PragmaticWebToolkit::$plugin->domainSettingsStore->get(self::STORE_KEY);

        return [
            'status' => (string)($state['status'] ?? self::STATUS_UNKNOWN),
            'managed' => (bool)($state['managed'] ?? false),
        ];
    }

    /**
     * @param array{status: string, managed: bool} $state
     */
    protected function saveState(array $state): void
    {
        PragmaticWebToolkit::$plugin->domainSettingsStore->save(self::STORE_KEY, $state);
    }

    /**
     * @param array{status: string, managed: bool} $state
     */
    private function publish(string $path, ?string $existing, string $rules, array $state): string
    {
        $contents = self::MARKER . "\n" . $rules;
        if ($existing !== $contents && @file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            // Keep trying on the next checks: permissions may get fixed.
            return $this->remember($state, self::STATUS_UNWRITABLE, true);
        }

        return $this->remember($state, self::STATUS_PUBLISHED, true);
    }

    /**
     * @param array{status: string, managed: bool} $state
     */
    private function remember(array $state, string $status, bool $managed): string
    {
        $new = ['status' => $status, 'managed' => $managed];
        if ($new !== $state) {
            $this->saveState($new);
        }

        return $status;
    }

    private function hostInfo(): ?string
    {
        $url = parse_url((string)$this->rootSite()?->getBaseUrl());
        if (empty($url['scheme']) || empty($url['host'])) {
            return null;
        }

        return $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    /**
     * The site Craft uses for /robots.txt: the one at the root of the domain, or the primary one.
     */
    private function rootSite(): ?Site
    {
        $sites = $this->sitesWithUrls();
        foreach ($sites as $site) {
            if (trim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/') === '') {
                return $site;
            }
        }

        return $sites[0] ?? null;
    }

    /**
     * @return Site[] Primary site first.
     */
    private function sitesWithUrls(): array
    {
        $sites = array_filter(
            Craft::$app->getSites()->getAllSites(),
            static fn(Site $site): bool => $site->hasUrls && parse_url((string)$site->getBaseUrl(), PHP_URL_HOST) !== null
        );
        usort($sites, static fn(Site $a, Site $b): int => (int)$b->primary <=> (int)$a->primary);

        return $sites;
    }
}
