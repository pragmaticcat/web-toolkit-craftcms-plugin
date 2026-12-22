<?php

namespace pragmatic\webtoolkit;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterCpNavItemsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\DefineHtmlEvent;
use craft\elements\Entry;
use craft\web\Application as WebApplication;
use craft\services\Fields;
use craft\services\Utilities;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use craft\web\View;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\web\twig\variables\Cp;
use craft\web\twig\variables\CraftVariable;
use pragmatic\webtoolkit\domains\analytics\services\AnalyticsService;
use pragmatic\webtoolkit\domains\analytics\services\AnalyticsSettingsService;
use pragmatic\webtoolkit\domains\cookies\services\CategoriesService;
use pragmatic\webtoolkit\domains\cookies\services\ConsentService as CookiesConsentService;
use pragmatic\webtoolkit\domains\cookies\services\CookiesService as CookiesDataService;
use pragmatic\webtoolkit\domains\cookies\services\CookiesSettingsService;
use pragmatic\webtoolkit\domains\cookies\services\SiteSettingsService as CookiesSiteSettingsService;
use pragmatic\webtoolkit\domains\cookies\twig\CookiesTwigExtension;
use pragmatic\webtoolkit\domains\emailTester\services\EmailTesterService;
use pragmatic\webtoolkit\domains\emailTester\utilities\EmailTesterUtility;
use pragmatic\webtoolkit\domains\externalCode\services\ExternalCodeService;
use pragmatic\webtoolkit\domains\favicon\services\FaviconSettingsService;
use pragmatic\webtoolkit\domains\favicon\services\FaviconTagService;
use pragmatic\webtoolkit\domains\languageRedirect\services\LanguageRedirectService;
use pragmatic\webtoolkit\domains\languageRedirect\services\LanguageRedirectSettingsService;
use pragmatic\webtoolkit\domains\languageRedirect\twig\LanguageRedirectTwigExtension;
use pragmatic\webtoolkit\domains\mcp\services\McpSettingsService;
use pragmatic\webtoolkit\domains\mcp\services\QueryService as McpQueryService;
use pragmatic\webtoolkit\domains\mcp\services\ResourceService as McpResourceService;
use pragmatic\webtoolkit\domains\mcp\services\ToolService as McpToolService;
use pragmatic\webtoolkit\domains\plus18\services\Plus18SettingsService;
use pragmatic\webtoolkit\domains\redirects\services\RedirectService;
use pragmatic\webtoolkit\domains\redirects\services\RedirectResponseHandler;
use pragmatic\webtoolkit\domains\redirects\services\RedirectSettingsService;
use craft\web\ErrorHandler;
use craft\events\ExceptionEvent;
use craft\events\ElementEvent;
use craft\services\Elements;
use craft\services\Gc;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use craft\events\PluginEvent;
use craft\console\Application as ConsoleApplication;
use craft\console\ErrorHandler as ConsoleErrorHandler;
use yii\queue\ExecEvent;
use yii\queue\Queue as YiiQueue;
use pragmatic\webtoolkit\domains\seo\fields\SeoField;
use pragmatic\webtoolkit\domains\seo\services\AssetAiInstructionsService;
use pragmatic\webtoolkit\domains\seo\services\ContentAiInstructionsService;
use pragmatic\webtoolkit\domains\seo\services\SeoAiService;
use pragmatic\webtoolkit\domains\seo\services\SeoPromptsService;
use pragmatic\webtoolkit\domains\seo\services\MetaSettingsService as SeoMetaSettingsService;
use pragmatic\webtoolkit\domains\seo\services\SitemapService as SeoSitemapService;
use pragmatic\webtoolkit\domains\seo\services\AgentReadinessService as SeoAgentReadinessService;
use pragmatic\webtoolkit\domains\seo\services\RobotsFileService as SeoRobotsFileService;
use pragmatic\webtoolkit\domains\seo\variables\PragmaticSeoVariable;
use pragmatic\webtoolkit\domains\sync\services\MysqlDumpService;
use pragmatic\webtoolkit\domains\sync\services\MysqlRestoreService;
use pragmatic\webtoolkit\domains\sync\services\PackageBuilderService;
use pragmatic\webtoolkit\domains\sync\services\PackageImportService;
use pragmatic\webtoolkit\domains\sync\services\PackageInspectorService;
use pragmatic\webtoolkit\domains\sync\services\SyncDatabaseInspectorService;
use pragmatic\webtoolkit\domains\sync\services\SyncExportArtifactService;
use pragmatic\webtoolkit\domains\sync\services\SyncSettingsService;
use pragmatic\webtoolkit\domains\sync\services\TransferLogService;
use pragmatic\webtoolkit\domains\translations\services\TranslationsService;
use pragmatic\webtoolkit\domains\translations\services\TranslationsSettingsService;
use pragmatic\webtoolkit\domains\translations\twig\PragmaticTranslationsTwigExtension;
use pragmatic\webtoolkit\domains\translations\variables\PragmaticTranslationsVariable;
use pragmatic\webtoolkit\models\Settings;
use pragmatic\webtoolkit\services\DomainManager;
use pragmatic\webtoolkit\services\DomainConfigService;
use pragmatic\webtoolkit\services\DomainSettingsStoreService;
use pragmatic\webtoolkit\services\ExtensionManager;
use pragmatic\webtoolkit\services\NavService;
use pragmatic\webtoolkit\services\MonitorService;
use pragmatic\webtoolkit\services\RouteService;
use pragmatic\webtoolkit\variables\PragmaticToolkitVariable;
use yii\base\Application;
use yii\base\Event;
use yii\base\InvalidConfigException;

/**
 * @property DomainManager $domains
 * @property DomainConfigService $domainConfig
 * @property DomainSettingsStoreService $domainSettingsStore
 * @property ExtensionManager $extensions
 * @property AnalyticsService $analytics
 * @property AnalyticsSettingsService $analyticsSettings
 * @property CategoriesService $cookiesCategories
 * @property CookiesConsentService $cookiesConsent
 * @property CookiesDataService $cookiesData
 * @property CookiesSettingsService $cookiesSettings
 * @property CookiesSiteSettingsService $cookiesSiteSettings
 * @property EmailTesterService $emailTester
 * @property ExternalCodeService $externalCode
 * @property FaviconSettingsService $faviconSettings
 * @property FaviconTagService $faviconTags
 * @property LanguageRedirectSettingsService $languageRedirectSettings
 * @property LanguageRedirectService $languageRedirect
 * @property McpSettingsService $mcpSettings
 * @property McpResourceService $mcpResource
 * @property McpToolService $mcpTool
 * @property McpQueryService $mcpQuery
 * @property Plus18SettingsService $plus18Settings
 * @property RedirectService $redirects
 * @property RedirectSettingsService $redirectSettings
 * @property AssetAiInstructionsService $seoAssetAiInstructions
 * @property ContentAiInstructionsService $seoContentAiInstructions
 * @property SeoAiService $seoAi
 * @property SeoPromptsService $seoPrompts
 * @property SeoMetaSettingsService $seoMetaSettings
 * @property SeoSitemapService $seoSitemap
 * @property SeoAgentReadinessService $seoAgents
 * @property SeoRobotsFileService $seoRobotsFile
 * @property SyncSettingsService $syncSettings
 * @property MysqlDumpService $syncMysqlDump
 * @property MysqlRestoreService $syncMysqlRestore
 * @property SyncDatabaseInspectorService $syncDatabaseInspector
 * @property SyncExportArtifactService $syncExportArtifacts
 * @property PackageBuilderService $syncPackageBuilder
 * @property PackageInspectorService $syncPackageInspector
 * @property PackageImportService $syncPackageImport
 * @property TransferLogService $syncTransferLog
 * @property TranslationsService $translations
 * @property TranslationsSettingsService $translationsSettings
 * @property NavService $nav
 * @property MonitorService $monitor
 * @property RouteService $routes
 */
class PragmaticWebToolkit extends Plugin
{

    public static PragmaticWebToolkit $plugin;

    public bool $hasCpSection = true;
    public string $templateRoot = 'src/templates';
    public string $schemaVersion = '1.6.2';
    private bool $seoFieldsTranslationEnsured = false;

    public function init(): void
    {
        parent::init();
        self::$plugin = $this;

        Craft::$app->i18n->translations['pragmatic-web-toolkit'] = [
            'class' => \yii\i18n\PhpMessageSource::class,
            'basePath' => __DIR__ . '/translations',
            'forceTranslation' => true,
            'fileMap' => [
                'pragmatic-web-toolkit' => 'pragmatic-web-toolkit.php',
                'pragmatic-analytics' => 'pragmatic-web-toolkit.php',
                'pragmatic-favicon' => 'pragmatic-web-toolkit.php',
                'pragmatic-language-redirect' => 'pragmatic-web-toolkit.php',
                'pragmatic-mcp' => 'pragmatic-web-toolkit.php',
                'pragmatic-plus18' => 'pragmatic-web-toolkit.php',
                'pragmatic-seo' => 'pragmatic-web-toolkit.php',
                'pragmatic-redirects' => 'pragmatic-web-toolkit.php',
                'pragmatic-sync' => 'pragmatic-web-toolkit.php',
                'pragmatic-translations' => 'pragmatic-web-toolkit.php',
            ],
        ];
        Craft::$app->i18n->translations['pragmatic-analytics'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-favicon'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-language-redirect'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-mcp'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-plus18'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-seo'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-redirects'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-sync'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];
        Craft::$app->i18n->translations['pragmatic-translations'] = Craft::$app->i18n->translations['pragmatic-web-toolkit'];

        $this->setComponents([
            'domains' => DomainManager::class,
            'domainConfig' => DomainConfigService::class,
            'domainSettingsStore' => DomainSettingsStoreService::class,
            'extensions' => ExtensionManager::class,
            'analytics' => AnalyticsService::class,
            'analyticsSettings' => AnalyticsSettingsService::class,
            'externalCode' => ExternalCodeService::class,
            'cookiesCategories' => CategoriesService::class,
            'cookiesConsent' => CookiesConsentService::class,
            'cookiesData' => CookiesDataService::class,
            'cookiesSettings' => CookiesSettingsService::class,
            'cookiesSiteSettings' => CookiesSiteSettingsService::class,
            'emailTester' => EmailTesterService::class,
            'faviconSettings' => FaviconSettingsService::class,
            'faviconTags' => FaviconTagService::class,
            'languageRedirectSettings' => LanguageRedirectSettingsService::class,
            'languageRedirect' => LanguageRedirectService::class,
            'mcpSettings' => McpSettingsService::class,
            'mcpResource' => McpResourceService::class,
            'mcpTool' => McpToolService::class,
            'mcpQuery' => McpQueryService::class,
            'plus18Settings' => Plus18SettingsService::class,
            'redirects' => RedirectService::class,
            'redirectSettings' => RedirectSettingsService::class,
            'seoAssetAiInstructions' => AssetAiInstructionsService::class,
            'seoContentAiInstructions' => ContentAiInstructionsService::class,
            'seoAi' => SeoAiService::class,
            'seoPrompts' => SeoPromptsService::class,
            'seoMetaSettings' => SeoMetaSettingsService::class,
            'seoSitemap' => SeoSitemapService::class,
            'seoAgents' => SeoAgentReadinessService::class,
            'seoRobotsFile' => SeoRobotsFileService::class,
            'syncSettings' => SyncSettingsService::class,
            'syncMysqlDump' => MysqlDumpService::class,
            'syncMysqlRestore' => MysqlRestoreService::class,
            'syncDatabaseInspector' => SyncDatabaseInspectorService::class,
            'syncExportArtifacts' => SyncExportArtifactService::class,
            'syncPackageBuilder' => PackageBuilderService::class,
            'syncPackageInspector' => PackageInspectorService::class,
            'syncPackageImport' => PackageImportService::class,
            'syncTransferLog' => TransferLogService::class,
            'translations' => TranslationsService::class,
            'translationsSettings' => TranslationsSettingsService::class,
            'nav' => NavService::class,
            'monitor' => MonitorService::class,
            'routes' => RouteService::class,
        ]);

        $this->domains->bootstrapCoreDomains();
        $this->extensions->discoverInstalledExtensions();

        $this->registerRoutes();
        $this->registerNavigation();
        $this->registerCpMaintenance();
        $this->registerVariables();
        $this->registerPermissions();
        $this->registerUtilities();
        $this->registerSeoFieldType();
        $this->registerSeoVariables();
        $this->registerSeoEntrySidebarPreview();
        Craft::$app->getView()->registerTwigExtension(new CookiesTwigExtension());
        Craft::$app->getView()->registerTwigExtension(new LanguageRedirectTwigExtension());
        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            Craft::$app->getView()->registerTwigExtension(new PragmaticTranslationsTwigExtension());
        }
        $this->registerCpSaveShortcut();
        $this->registerLanguageRedirectHandling();
        $this->registerRedirectHandling();
        $this->registerMonitorEvents();
        $this->registerAgentMarkdownResponses();
        $this->registerRobotsFileChecks();

        Craft::$app->onInit(function () {
            $this->ensureSeoFieldsAreTranslatable();
        });
    }
    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    private function registerCpSaveShortcut(): void
    {
        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        Event::on(View::class, View::EVENT_BEGIN_BODY, function () {
            $js = <<<JS
(function() {
  if (window.__pwtSaveShortcutAttached) return;
  window.__pwtSaveShortcutAttached = true;

  function findSaveTarget() {
    var scope = document.getElementById('content') || document.body;
    var button = scope.querySelector('form button.btn.submit[type="submit"], form input.btn.submit[type="submit"]');
    if (button) return { type: 'button', el: button };
    var form = scope.querySelector('form');
    if (form) return { type: 'form', el: form };
    return null;
  }

  document.addEventListener('keydown', function(event) {
    if (!(event.metaKey || event.ctrlKey)) return;
    if (!event.key || event.key.toLowerCase() !== 's') return;
    var target = findSaveTarget();
    if (!target) return;
    event.preventDefault();
    if (target.type === 'button') {
      target.el.click();
    } else if (typeof target.el.requestSubmit === 'function') {
      target.el.requestSubmit();
    } else {
      target.el.submit();
    }
  });
})();
JS;
            Craft::$app->getView()->registerJs($js);
        });
    }

    public function getCpNavItem(): ?array
    {
        return null;
    }

    private function registerRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $this->routes->registerCpRoutes($event);
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $this->routes->registerSiteRoutes($event);
            }
        );
    }

    private function registerNavigation(): void
    {
        Event::on(
            Cp::class,
            Cp::EVENT_REGISTER_CP_NAV_ITEMS,
            function (RegisterCpNavItemsEvent $event) {
                $this->nav->registerToolkitNav($event);
            }
        );
    }

    private function registerCpMaintenance(): void
    {
        if (!(Craft::$app instanceof WebApplication) || !filter_var(App::env('PWT_CP_MAINTENANCE_MODE'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        Event::on(Application::class, Application::EVENT_BEFORE_REQUEST, static function (): void {
            $request = Craft::$app->getRequest();
            if (!$request->getIsCpRequest() || !$request->getIsGet() || $request->getIsActionRequest()) {
                return;
            }

            $path = trim($request->getPathInfo(), '/');
            if ($path === 'pragmatic-toolkit/maintenance' || in_array($path, [
                'login',
                'logout',
                'set-password',
                'verify-email',
                'update',
            ], true)) {
                return;
            }

            Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('pragmatic-toolkit/maintenance'));
            Craft::$app->end();
        });
    }

    private function registerVariables(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function (Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('pragmaticToolkit', PragmaticToolkitVariable::class);
                $variable->set('pragmaticTranslations', PragmaticTranslationsVariable::class);
            }
        );
    }

    private function registerSeoVariables(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function (Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('pragmaticSEO', PragmaticSeoVariable::class);
                $variable->set('pragmaticSeo', PragmaticSeoVariable::class);
            }
        );

        $twig = Craft::$app->getView()->getTwig();
        $seoVariable = new PragmaticSeoVariable();
        $twig->addGlobal('pragmaticSEO', $seoVariable);
        $twig->addGlobal('pragmaticSeo', $seoVariable);
    }

    private function registerSeoFieldType(): void
    {
        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = SeoField::class;
            }
        );
    }

    private function registerSeoEntrySidebarPreview(): void
    {
        Event::on(
            Entry::class,
            Entry::EVENT_DEFINE_SIDEBAR_HTML,
            function (DefineHtmlEvent $event) {
                /** @var Entry $entry */
                $entry = $event->sender;
                $seoFieldHandle = null;

                foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    if ($field instanceof SeoField) {
                        $seoFieldHandle = (string)$field->handle;
                        break;
                    }
                }

                if ($seoFieldHandle === null || $seoFieldHandle === '') {
                    return;
                }

                $preview = $this->seoPreviewDataForEntry($entry, $seoFieldHandle);
                $html = Craft::$app->getView()->renderTemplate('pragmatic-web-toolkit/seo/_google-search-preview', [
                    'previewId' => 'pwt-entry-sidebar-seo-preview-' . ($entry->id ?: 'new') . '-' . $seoFieldHandle,
                    'title' => $preview['title'] ?? '',
                    'url' => $preview['url'] ?? '',
                    'description' => $preview['description'] ?? '',
                    'entryTitleSelector' => '#title',
                    'titleInputSelector' => '[id$="-' . $seoFieldHandle . '-title"], #' . $seoFieldHandle . '-title',
                    'descriptionInputSelector' => '[id$="-' . $seoFieldHandle . '-description"], #' . $seoFieldHandle . '-description',
                    'containerHeading' => 'SEO Preview',
                    'entryTitleFallback' => (string)($entry->title ?? ''),
                ]);

                $event->html = $this->insertSidebarHtmlInPenultimatePosition((string)$event->html, $html);
            }
        );
    }

    private function insertSidebarHtmlInPenultimatePosition(string $existingHtml, string $injectedHtml): string
    {
        $existingHtml = trim($existingHtml);
        if ($existingHtml === '') {
            return $injectedHtml;
        }

        $markers = ['<fieldset', '<div class="field"', '<hr'];
        $positions = [];
        foreach ($markers as $marker) {
            $offset = 0;
            while (($pos = strpos($existingHtml, $marker, $offset)) !== false) {
                $positions[] = $pos;
                $offset = $pos + 1;
            }
        }

        $positions = array_values(array_unique($positions));
        sort($positions);

        if (count($positions) < 2) {
            return $existingHtml . $injectedHtml;
        }

        $insertPos = $positions[count($positions) - 1];
        return substr($existingHtml, 0, $insertPos) . $injectedHtml . substr($existingHtml, $insertPos);
    }

    private function seoPreviewDataForEntry(Entry $entry, string $fieldHandle): array
    {
        $preview = $this->seoVariable()->getSearchPreviewData($entry, $fieldHandle);
        $entryFallbacks = $this->seoVariable()->getSearchPreviewFallbackData($entry, $fieldHandle);

        return [
            ...$preview,
            'entryResolvedTitle' => trim((string)($preview['title'] ?? '')),
            'entryResolvedDescription' => trim((string)($preview['description'] ?? '')),
            'entryFallbackTitle' => trim((string)($entryFallbacks['title'] ?? '')),
            'entryFallbackDescription' => trim((string)($entryFallbacks['description'] ?? '')),
        ];
    }

    private function seoVariable(): PragmaticSeoVariable
    {
        return new PragmaticSeoVariable();
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function ($event) {
                $event->permissions[] = [
                    'heading' => 'Pragmatic Web Toolkit',
                    'permissions' => $this->domains->permissionMap(),
                ];
            }
        );
    }

    private function registerUtilities(): void
    {
        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            function (RegisterComponentTypesEvent $event): void {
                if ($this->domains->isEnabled('emailTester')) {
                    $event->types[] = EmailTesterUtility::class;
                }
            }
        );
    }

    private function registerLanguageRedirectHandling(): void
    {
        if (!(Craft::$app instanceof WebApplication)) {
            return;
        }

        Event::on(
            Application::class,
            Application::EVENT_BEFORE_REQUEST,
            function (): void {
                $this->languageRedirect->handleCurrentRequest();
            }
        );
    }

    /**
     * Register 404 matching, entry URI tracking, and periodic log retention.
     *
     * @return void
     */
    /**
     * Serves pages as Markdown on the same URL when an agent asks for it with Accept: text/markdown.
     */
    private function registerAgentMarkdownResponses(): void
    {
        if (!(Craft::$app instanceof WebApplication)) {
            return;
        }

        Event::on(\yii\web\Response::class, \yii\web\Response::EVENT_AFTER_PREPARE, function (Event $event): void {
            $response = $event->sender;
            if (!$response instanceof \craft\web\Response) {
                return;
            }
            try {
                $this->seoAgents->handleResponse($response);
            } catch (\Throwable $e) {
                Craft::error('Could not serve the Markdown version of the page: ' . $e->getMessage(), __METHOD__);
            }
        });
    }

    private function registerRedirectHandling(): void
    {
        if (Craft::$app instanceof WebApplication) {
            Event::on(ErrorHandler::class, ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, function (ExceptionEvent $event): void {
                if ($event->handled || !$event->exception instanceof \yii\web\HttpException || $event->exception->statusCode !== 404) {
                    return;
                }
                if (!$this->domains->isEnabled('redirects')) {
                    return;
                }
                $request = Craft::$app->getRequest();
                $siteId = Craft::$app->getSites()->getCurrentSite()?->id;
                $path = $request->getFullPath();
                $match = $this->redirects->match($path, $siteId ? (int)$siteId : null, $request->getQueryStringWithoutPath());
                if ($match === null) {
                    $this->redirects->record404($path, $siteId ? (int)$siteId : null, $request->getReferrer(), $request->getUserAgent());
                    return;
                }
                $preview = $this->redirects->test($path, $siteId ? (int)$siteId : null);
                $finalDestination = (string)($preview['finalDestination'] ?? $match['destination']);
                if ((int)$match['statusCode'] !== 410 && RedirectResponseHandler::isSameHostPath($path, $finalDestination, $request->getHostInfo())) {
                    $this->redirects->record404($path, $siteId ? (int)$siteId : null, $request->getReferrer(), $request->getUserAgent());
                    return;
                }
                $response = Craft::$app->getResponse();
                RedirectResponseHandler::apply($response, $match);
                $event->handled = true;
                Craft::$app->end();
            });
        }
        Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, function (ElementEvent $event): void {
            if ($this->domains->isEnabled('redirects')) {
                $this->redirects->captureEntryUriBeforeSave($event);
            }
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function (ElementEvent $event): void {
            if ($this->domains->isEnabled('redirects')) {
                $this->redirects->handleEntrySave($event);
            }
            if ($event->element instanceof Entry) {
                $this->monitor->reportEntrySave($event->element, $event->isNew);
            }
        });
        Event::on(Gc::class, Gc::EVENT_RUN, function (): void {
            if ($this->domains->isEnabled('redirects')) {
                $this->redirects->prune404s();
            }
        });
    }

    /**
     * Tells Pragmatic Web Monitor about deploys, so it checks the site right away.
     */
    private function registerMonitorEvents(): void
    {
        Event::on(ProjectConfig::class, ProjectConfig::EVENT_AFTER_APPLY_CHANGES, function (): void {
            $this->monitor->queue('project_config.applied', [], [
                'project_config' => $this->monitor->projectConfigFingerprint(),
            ]);
        });

        $pluginEvents = [
            Plugins::EVENT_AFTER_INSTALL_PLUGIN => 'installed',
            Plugins::EVENT_AFTER_UNINSTALL_PLUGIN => 'uninstalled',
            Plugins::EVENT_AFTER_ENABLE_PLUGIN => 'enabled',
            Plugins::EVENT_AFTER_DISABLE_PLUGIN => 'disabled',
        ];
        foreach ($pluginEvents as $eventName => $action) {
            Event::on(Plugins::class, $eventName, function (PluginEvent $event) use ($action): void {
                $this->monitor->queue('plugin.updated', [
                    'plugin' => $event->plugin->handle,
                    'version' => $event->plugin->getVersion(),
                    'action' => $action,
                ]);
            });
        }

        // Unhandled exceptions and queue jobs that fail for good are reported right away.
        foreach ([ErrorHandler::class, ConsoleErrorHandler::class] as $handlerClass) {
            Event::on($handlerClass, $handlerClass::EVENT_BEFORE_HANDLE_EXCEPTION, function (ExceptionEvent $event): void {
                $this->monitor->reportException($event->exception);
            });
        }
        Event::on(YiiQueue::class, YiiQueue::EVENT_AFTER_ERROR, function (ExecEvent $event): void {
            $this->monitor->reportFailedJob($event);
        });

        // Deploys run `craft up` from the console, so version changes are checked after console requests.
        if (Craft::$app instanceof ConsoleApplication) {
            Event::on(ConsoleApplication::class, ConsoleApplication::EVENT_AFTER_REQUEST, function (): void {
                try {
                    $this->monitor->checkForVersionChanges();
                } catch (\Throwable $e) {
                    Craft::warning('Could not check for version changes: ' . $e->getMessage(), __METHOD__);
                }
            });
        }
    }

    /**
     * Control panel visits and console commands, such as a deploy's `craft up`, keep the
     * robots.txt file up to date. PWM's health check does it on sites nobody visits.
     */
    private function registerRobotsFileChecks(): void
    {
        $request = Craft::$app->getRequest();
        if (!$request->getIsConsoleRequest() && !$request->getIsCpRequest()) {
            return;
        }

        Event::on(Application::class, Application::EVENT_AFTER_REQUEST, function (): void {
            if ($this->isInstalled) {
                $this->seoRobotsFile->check();
            }
        });
    }

    protected function beforeUninstall(): void
    {
        $this->seoRobotsFile->removeFile();

        parent::beforeUninstall();
    }

    private function ensureSeoFieldsAreTranslatable(): void
    {
        if ($this->seoFieldsTranslationEnsured) {
            return;
        }
        $this->seoFieldsTranslationEnsured = true;

        $fieldsService = Craft::$app->getFields();
        foreach ($fieldsService->getAllFields() as $field) {
            if (!$field instanceof SeoField) {
                continue;
            }

            if ($field->translationMethod === SeoField::TRANSLATION_METHOD_SITE) {
                continue;
            }

            $field->translationMethod = SeoField::TRANSLATION_METHOD_SITE;
            $fieldsService->saveField($field, false);
        }
    }
}
