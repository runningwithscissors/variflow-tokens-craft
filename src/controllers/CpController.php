<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Craft\doctor\Doctor;
use BisonDigital\Variflow\Craft\doctor\DoctorProbe;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\stores\DbSettingsStore;
use BisonDigital\Variflow\Craft\usage\CraftUsageQuery;
use BisonDigital\Variflow\Craft\web\assets\CpAsset;
use BisonDigital\Variflow\Platform\Build\BuildRecord;
use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Site\TokenSources;
use BisonDigital\Variflow\Platform\Cp\BuildsView;
use BisonDigital\Variflow\Platform\Cp\SchemesView;
use BisonDigital\Variflow\Platform\Cp\TokenBrowser;
use BisonDigital\Variflow\Platform\Cp\TokenDetail;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\SiteConfigResolver;
use Craft;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The Variflow Tokens CP section (Phase C3), EE's pages in Craft: Tokens, a token's detail,
 * Schemes, Builds, one build, and Settings, each for the site Craft's site menu selects. Viewing
 * needs "View tokens"; building and rolling back need "Manage builds", saving settings "Manage
 * settings" (EE: super admins). The view models are the platform's, shared with EE.
 */
class CpController extends Controller
{
    private ?SiteConfig $site = null;

    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-variflow');
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        return parent::beforeAction($action);
    }

    /** Tokens (EE's token browser), or the empty state when there's no file and no build. */
    public function actionTokens(): Response
    {
        $site = $this->site();
        $manifest = $this->manifest();
        $fileExists = is_file($site->tokensFile);
        if ($manifest === null && ! $fileExists) {
            return $this->page('tokens', '_cp/empty', 'Tokens', [
                'tokensFile' => $this->relative($site->tokensFile),
                'health' => $this->health(),
            ]);
        }
        $query = [];
        foreach (['tier', 'type', 'status', 'group', 'q', 'page', 'variant'] as $key) {
            $value = $this->request->getQueryParam($key);
            if (is_string($value) && $value !== '') {
                $query[$key] = $value;
            }
        }
        $page = $manifest === null ? null : (new TokenBrowser($manifest, $this->usage()->directCounts(), Plugin::getInstance()->changes->pending($site)))->page($query);
        $live = Plugin::getInstance()->builds->live($site)->build();

        return $this->page('tokens', '_cp/tokens', 'Tokens', [
            'browser' => $page,
            'fileMissing' => ! $fileExists,
            'tokensFile' => $this->relative($site->tokensFile),
            'cssUrl' => $live?->cssFile === null ? null : $site->url((string) $live->cssFile),
            'perPage' => TokenBrowser::PER_PAGE,
        ]);
    }

    /** Seconds the CP waits for the site's own CSS file (Health's CSS URL check). */
    public const CSS_TIMEOUT = 4;

    /**
     * Health: variflow/doctor's checks (Doctor, DoctorProbe). The CSS URL is checked after the page
     * loads (actionHealthCheck); ?http=1 checks it with the page, for no JavaScript.
     */
    public function actionHealth(): Response
    {
        return $this->page('health', '_cp/health', 'Health', [
            'health' => $this->health($this->request->getQueryParam('http') === '1'),
        ]);
    }

    /** The CSS URL line and the new summary, as JSON, for the Health panel's script. */
    public function actionHealthCheck(): Response
    {
        $health = $this->health(true);
        $row = null;
        foreach ($health['checks'] as $c) {
            if ($c['key'] === 'css_url') {
                $row = $this->view->renderTemplate('variflow/_cp/_health_row', ['c' => $c]);
            }
        }

        return $this->asJson(['row' => $row, 'summary' => $health['summary']]);
    }

    /**
     * variflow/doctor's checks for Health and the empty Tokens page. Without $http the CSS URL is
     * left for the page to ask for (cssLater).
     *
     * @return array{checks: list<array<string, string>>, summary: string, runAs: string, cssLater: ?array<string, string>}
     */
    private function health(bool $http = false): array
    {
        try {
            $facts = (new DoctorProbe())->facts($this->site(), false);
        } catch (\Throwable $e) {
            $facts = ['config_problems' => [$e->getMessage()]];
        }
        $later = isset($facts['css_url']) && empty($facts['live_files_missing']);
        if ($later && $http) {
            $facts['css_status'] = DoctorProbe::head((string) $facts['css_url'], self::CSS_TIMEOUT);
            $facts['css_from_web'] = true;
            $later = false;
        }
        $checks = (new Doctor())->check($facts);
        $site = $this->site()->shortName;

        return [
            'checks' => $checks,
            'summary' => Doctor::summary($checks),
            'runAs' => DoctorProbe::runAs(),
            'cssLater' => $later ? [
                'url' => (string) $facts['css_url'],
                'check' => UrlHelper::cpUrl('variflow/health/check', ['site' => $site]),
                'now' => UrlHelper::cpUrl('variflow/health', ['site' => $site, 'http' => '1']),
            ] : null,
        ];
    }

    /** One token: values per scheme, alias chain, contrast, and where content uses it. */
    public function actionToken(): Response
    {
        $site = $this->site();
        $manifest = $this->manifest();
        $name = (string) $this->request->getQueryParam('name', '');
        $live = Plugin::getInstance()->builds->liveSet($site);
        $detail = $manifest === null || $name === '' ? null : (new TokenDetail($manifest, $live->set(), Plugin::getInstance()->builds->core(), static fn (string $n): string => "{{ variflowValue('{$n}') }}"))->of($name);
        if ($detail === null) {
            throw new NotFoundHttpException(sprintf('There is no token "%s" in the live build.', $name));
        }
        if ($detail['name'] !== $name) {
            // An old name the live build renames: show the token it points at.
            return $this->redirect($this->url('variflow/token', ['name' => $detail['name']]));
        }
        $rows = (new CraftUsageQuery())->rows($site->siteId, array_merge([$detail['name']], $manifest->renamedFrom($detail['name'])));
        $query = array_filter([
            'group' => $this->request->getQueryParam('section'),
            'field' => $this->request->getQueryParam('field'),
            'page' => $this->request->getQueryParam('page'),
        ], fn ($v) => is_string($v) && $v !== '');
        $all = (bool) $this->request->getQueryParam('all');
        $usage = TokenDetail::usage($rows, $query + ['page' => $all ? 1 : ($query['page'] ?? 1)], $all ? PHP_INT_MAX : TokenDetail::USAGE_PER_PAGE);

        if ($this->request->getQueryParam('export') === 'csv') {
            return $this->csv($detail['name'], $usage['all']);
        }

        return $this->page('tokens', '_cp/token', $detail['label'], [
            'pending' => Plugin::getInstance()->changes->pending($site)->of($detail['name']),
            'token' => $detail,
            'usage' => $usage,
            'showAll' => $all,
            'sourceFile' => $this->relative($detail['origin'] === 'base' && $site->baseTokensFile !== null ? $site->baseTokensFile : $site->tokensFile),
        ], [['label' => 'Tokens', 'url' => $this->url('variflow')]]);
    }

    /** Schemes: cards, or ?view=compare for the overrides table. */
    public function actionSchemes(): Response
    {
        $manifest = $this->manifest();
        $view = $manifest === null ? null : new SchemesView($manifest, Plugin::getInstance()->builds->liveSet($this->site())->set(), $this->usage()->directCounts());
        $compare = $this->request->getQueryParam('view') === 'compare';

        return $this->page('schemes', '_cp/schemes', 'Schemes', [
            'cards' => $view?->cards() ?? [],
            'compare' => $compare && $view !== null ? $view->compare() : null,
        ]);
    }

    public function actionBuilds(): Response
    {
        $view = $this->buildsView();
        $newest = $view->historyRows()[0]['build'] ?? null;
        $unpublished = $view->unpublished();

        return $this->page('builds', '_cp/builds', 'Builds', [
            'failure' => $unpublished === null ? null : $view->failure($unpublished),
            'diff' => $newest === null ? null : $view->diff($newest),
            'liveCard' => $view->liveCard(),
            'history' => $view->historyRows(),
            'vfQueue' => $this->queue(),
            'remapUrl' => $unpublished !== null && $this->can(Plugin::PERMISSION_BUILDS) ? $this->url('variflow/remap', ['build' => $unpublished->id]) : null,
            'fileChanged' => $newest !== null && is_file($this->site()->tokensFile) && TokenSources::read(Plugin::getInstance()->builds->files(), $this->site())->hash() !== $newest->fileHash,
        ]);
    }

    /**
     * Builds' "Queued changes": open items first, then recent ones, each with why it waits.
     *
     * @return list<array<string, mixed>>
     */
    private function queue(): array
    {
        $changes = Plugin::getInstance()->changes;
        try {
            $items = $changes->store()->recent($this->site()->siteId, 25);
        } catch (\Throwable) {
            return [];
        }
        usort($items, fn ($a, $b) => [(int) ! $a->isOpen(), -$a->id] <=> [(int) ! $b->isOpen(), -$b->id]);
        $manifest = $this->manifest();
        $cells = (new \BisonDigital\Variflow\Craft\stores\DbCellLog())->openCounts(array_map(fn ($i) => (int) $i->id, $items));

        return array_map(fn ($item) => [
            'item' => $item,
            'waiting' => $manifest === null || ! $item->isOpen() ? null : \BisonDigital\Variflow\Platform\Changes\ChangeService::waiting($item, $manifest),
            'undoable' => $cells[(int) $item->id] ?? 0,
        ], $items);
    }

    public function actionBuild(int $id): Response
    {
        $view = $this->buildsView();
        $build = $view->find($id);
        if ($build === null) {
            throw new NotFoundHttpException(sprintf('There is no build #%d for this site.', $id));
        }

        return $this->page('builds', '_cp/build', sprintf('Build #%d', $build->id), [
            'build' => $build,
            'failure' => $build->status === BuildRecord::FAILED ? $view->failure($build) : null,
            'diff' => $view->diff($build),
            'summary' => $view->summary($build),
            'layout' => $view->layout($build),
            'variants' => $view->variants($build),
            'motion' => $view->motion($build),
            'canRollBack' => $build->status === BuildRecord::SUPERSEDED && $build->hasFiles(),
        ], [['label' => 'Builds', 'url' => $this->url('variflow/builds')]]);
    }

    /** Settings: config/variflow.php's values read-only; the CP-settable ones per site. */
    public function actionSettings(): Response
    {
        return $this->settingsPage([]);
    }

    /** POST: the per-site settings (auto-build, contrast strictness, builds to keep), as EE's. */
    public function actionSaveSettings(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_SETTINGS);
        $site = $this->site();
        $errors = [];
        $values = [];
        $locked = fn (string $key) => ($site->sources[$key] ?? 'default') === 'config';
        if (! $locked('auto_build')) {
            $values['auto_build'] = (string) $this->request->getBodyParam('auto_build', '');
            if (! in_array($values['auto_build'], ['', 'y', 'n'], true)) {
                $errors['auto_build'] = 'variflow_cp_invalid_choice';
            }
        }
        if (! $locked('contrast_strict')) {
            $values['contrast_strict'] = (string) $this->request->getBodyParam('contrast_strict', '');
            if (! in_array($values['contrast_strict'], ['y', 'n'], true)) {
                $errors['contrast_strict'] = 'variflow_cp_invalid_choice';
            }
        }
        if (! $locked('keep_builds')) {
            $keep = filter_var($this->request->getBodyParam('keep_builds'), FILTER_VALIDATE_INT);
            if ($keep === false || $keep < 1 || $keep > self::KEEP_MAX) {
                $errors['keep_builds'] = 'variflow_cp_keep_range';
            }
            $values['keep_builds'] = (string) $keep;
        }
        if ($errors !== []) {
            $this->setFailFlash(Craft::t('variflow', 'variflow_cp_settings_not_saved'));

            return $this->settingsPage($errors);
        }
        $store = new DbSettingsStore();
        foreach ($values as $key => $value) {
            $store->set($site->siteId, 'cp_' . $key, $value);
        }
        Plugin::getInstance()->siteConfigs->reset();
        $this->setSuccessFlash(Craft::t('variflow', 'variflow_cp_settings_saved'));

        return $this->redirect($this->url('variflow/settings'));
    }

    /** POST: build from the file now ("Rebuild from file"). */
    public function actionRunBuild(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_BUILDS);
        $result = Plugin::getInstance()->builds->build($this->site(), 'cp');

        return $this->finish($result, $this->request->getBodyParam('return') === 'tokens' ? 'variflow' : 'variflow/builds');
    }

    /** POST: republish an earlier build (buildId). */
    public function actionRollback(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_BUILDS);
        $target = (int) $this->request->getBodyParam('buildId');
        $site = $this->site();
        $result = $target > 0 ? Plugin::getInstance()->builds->rollback($site, $target) : BuildResult::problem($site->shortName, Craft::t('variflow', 'variflow_cp_pick_build'));

        return $this->finish($result, 'variflow/builds');
    }

    /** The most builds a site keeps (EE's Settings::KEEP_MAX). */
    public const KEEP_MAX = 50;

    /** @param array<string, string> $errors field => string key */
    private function settingsPage(array $errors): Response
    {
        $site = $this->site();
        $store = new DbSettingsStore();
        $post = fn (string $key, string $current) => $this->request->getIsPost() ? (string) $this->request->getBodyParam($key, '') : $current;
        $raw = fn (string $key) => $store->get($site->siteId, 'cp_' . $key);
        $locked = fn (string $key) => ($site->sources[$key] ?? 'default') === 'config';
        $key = fn (string $name) => lcfirst(str_replace('_', '', ucwords($name, '_')));

        return $this->page('settings', '_cp/settings', 'Settings', [
            'errors' => $errors,
            'problems' => $site->problems,
            'paths' => [
                ['variflow_cp_set_tokens_file', $key('tokens_file'), $this->relative($site->tokensFile), is_file($site->tokensFile)],
                ['variflow_cp_set_base_file', $key('base_tokens_file'), $site->baseTokensFile === null ? null : $this->relative($site->baseTokensFile), $site->baseTokensFile === null ? null : is_file($site->baseTokensFile)],
                ['variflow_cp_set_prefix', $key('prefix'), $site->prefix, null],
                // The setting names the parent folder; each site builds into <folder>/<handle>.
                ['variflow_cp_set_output', $key('output_dir'), $this->relative(dirname($site->outputDir)), is_dir($site->outputDir)],
                ['variflow_cp_set_output_url', $key('output_url'), substr($site->outputUrl, 0, -strlen('/' . rawurlencode($site->shortName))), null],
                ['variflow_cp_set_tailwind', $key('tailwind_file'), $site->tailwindFile === null ? null : $this->relative($site->tailwindFile), $site->tailwindFile === null ? null : is_file($site->tailwindFile)],
                ['variflow_cp_set_tailwind_defaults', $key('tailwind_defaults'), $site->tailwindReplace ? 'replace' : 'keep', null],
            ],
            'maps' => array_map(fn (string $path) => str_contains($path, '/lib/variflow-core/maps/') ? basename($path, '.map.json') : $this->relative($path), $site->maps),
            'values' => [
                'auto_build' => $post('auto_build', $raw('auto_build') ?? ''),
                'contrast_strict' => $post('contrast_strict', $raw('contrast_strict') ?? 'n'),
                'keep_builds' => $post('keep_builds', $raw('keep_builds') ?? (string) $site->keepBuilds),
            ],
            'effective' => ['auto_build' => $site->autoBuild, 'contrast_strict' => $site->contrastStrict, 'keep_builds' => $site->keepBuilds],
            'locked' => ['auto_build' => $locked('auto_build'), 'contrast_strict' => $locked('contrast_strict'), 'keep_builds' => $locked('keep_builds')],
            'configKeys' => ['auto_build' => $key('auto_build'), 'contrast_strict' => $key('contrast_strict'), 'keep_builds' => $key('keep_builds')],
            'keepMax' => self::KEEP_MAX,
            'canSave' => $this->can(Plugin::PERMISSION_SETTINGS),
            'system' => [
                'Variflow core' => \BisonDigital\Variflow\Core\Version::VERSION,
                'Plugin' => Plugin::getInstance()->getVersion(),
                'PHP' => PHP_VERSION,
                'Craft CMS' => Craft::$app->getVersion(),
                'Picker script' => \BisonDigital\Variflow\Craft\web\assets\PickerAsset::entry(dirname(__DIR__, 2) . '/resources/build') === null ? 'missing' : 'found',
                'Site' => $site->shortName . ' (#' . $site->siteId . ')',
            ],
        ]);
    }

    private function finish(BuildResult $result, string $back): Response
    {
        $message = implode(' ', $result->messages);
        if (in_array($result->status, [BuildResult::PUBLISHED, BuildResult::ROLLED_BACK], true)) {
            $this->setSuccessFlash($message !== '' ? $message : Craft::t('variflow', 'variflow_cp_done'));
        } elseif ($result->status === BuildResult::UNCHANGED) {
            Craft::$app->getSession()->setNotice($message !== '' ? $message : Craft::t('variflow', 'variflow_cp_unchanged'));
        } else {
            // A failed build goes to Builds, where the banner explains it.
            $this->setFailFlash($message !== '' ? $message : Craft::t('variflow', 'variflow_cp_failed'));
            $back = 'variflow/builds';
        }

        return $this->redirect($this->url($back));
    }

    /** @param array<string, mixed> $vars @param list<array{label: string, url: string}> $crumbs */
    protected function page(string $nav, string $template, string $title, array $vars, array $crumbs = []): Response
    {
        $site = $this->site();
        $this->view->registerAssetBundle(CpAsset::class);

        return $this->renderTemplate('variflow/' . $template, $vars + [
            'title' => $title,
            'selectedSubnavItem' => $nav,
            'vfCrumbs' => $crumbs,
            'vfSite' => $site,
            'vfSiteHandle' => $site->shortName,
            'vfStrip' => $this->strip(),
            'canBuild' => $this->can(Plugin::PERMISSION_BUILDS),
        ]);
    }

    /** The build strip: the live build, or the failure banner when the newest build failed after it. @return array<string, mixed> */
    protected function strip(): array
    {
        $plugin = Plugin::getInstance();
        $site = $this->site();
        $liveBuild = $plugin->builds->live($site);
        $live = $liveBuild->build();
        $failed = $plugin->builds->store()->latestFailed($site->siteId);
        $manifest = $liveBuild->manifest();
        $report = $live?->reportJson === null ? [] : (json_decode((string) $live->reportJson, true) ?: []);
        $files = $plugin->builds->files();

        return [
            'live' => $live,
            'failed' => $failed !== null && ($live === null || $failed->id > $live->id) ? $failed : null,
            'fileHash' => $live === null ? null : substr($live->fileHash, 0, 7),
            'tokens' => count($manifest['tokens'] ?? []),
            'schemes' => count($manifest['schemes'] ?? []),
            'warnings' => (int) ($report['summary']['warnings'] ?? 0),
            'missing' => $live !== null && ($live->cssFile === null || ! $files->exists($site->path($live->cssFile))
                || $live->manifestFile === null || ! $files->exists($site->path($live->manifestFile))),
        ];
    }

    protected function site(): SiteConfig
    {
        if ($this->site === null) {
            $configs = Plugin::getInstance()->siteConfigs;
            $requested = Cp::requestedSite();
            $this->site = $requested === null ? $configs->primary() : $configs->forSite((int) $requested->id);
        }

        return $this->site;
    }

    protected function manifest(): ?ManifestView
    {
        $manifest = Plugin::getInstance()->builds->live($this->site())->manifest();

        return $manifest === null ? null : new ManifestView($manifest);
    }

    private function usage(): \BisonDigital\Variflow\Craft\stores\UsageIndex
    {
        return Plugin::getInstance()->usage->index($this->site());
    }

    private function buildsView(): BuildsView
    {
        $site = $this->site();

        return new BuildsView(Plugin::getInstance()->builds->history($site, 100), Plugin::getInstance()->builds->files(), $site);
    }

    protected function can(string $permission): bool
    {
        return Craft::$app->getUser()->checkPermission($permission);
    }

    /** A CP URL in this section, keeping the selected site. @param array<string, mixed> $params */
    protected function url(string $path, array $params = []): string
    {
        return UrlHelper::cpUrl($path, $params + ['site' => $this->site()->shortName]);
    }

    /** A path relative to the project root, for display. */
    protected function relative(string $path): string
    {
        $root = rtrim(Craft::getAlias('@root'), '/');

        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    }

    /** @param list<array<string, mixed>> $rows */
    private function csv(string $name, array $rows): Response
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Entry ID', 'Title', 'Section', 'Field', 'Location', 'References', 'Reference', 'Edit URL'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, [$r['entryId'], self::cell((string) $r['title']), self::cell((string) $r['group']), self::cell((string) $r['field']), self::cell((string) $r['location']), $r['refs'], $r['reference'] ?? '', $r['url'] ?? ''], ',', '"', '');
        }
        rewind($out);
        $body = (string) stream_get_contents($out);

        return $this->response->sendContentAsFile($body, 'variflow-usage-' . preg_replace('/[^a-z0-9.-]+/i', '-', $name) . '.csv', ['mimeType' => 'text/csv']);
    }

    /** Spreadsheets run cells that start with = + - @ as formulas: prefix them. */
    private static function cell(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'" . $v : $v;
    }
}
