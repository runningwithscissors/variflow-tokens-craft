<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\services\Changes;
use BisonDigital\Variflow\Craft\usage\CraftUsageQuery;
use BisonDigital\Variflow\Craft\web\assets\CpAsset;
use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Changes\ChangeRefused;
use BisonDigital\Variflow\Platform\Changes\ImpactReport;
use BisonDigital\Variflow\Platform\Changes\RemapPlan;
use BisonDigital\Variflow\Platform\Changes\RewriteItem;
use BisonDigital\Variflow\Platform\Cp\BuildsView;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\TokenSources;
use Craft;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Renames, deprecations and remaps from the CP (Phase C4a; EE's Change and Remap routes). The CP
 * never writes the token file: it records the change and shows the developer the patch to commit;
 * the build that publishes it settles the change. Swaps and remaps rewrite content now, through
 * the element API. Everything here needs "Run builds and roll back".
 */
class ChangesController extends Controller
{
    private ?SiteConfig $site = null;

    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-variflow');
        $this->requirePermission(Plugin::PERMISSION_VIEW);
        $this->requirePermission(Plugin::PERMISSION_BUILDS);

        return parent::beforeAction($action);
    }

    /** The Rename / Deprecate page: impact, the mode, and the patch to commit (a preview on GET). */
    public function actionChange(): Response
    {
        $site = $this->site();
        $manifest = $this->manifest();
        $name = trim((string) $this->request->getQueryParam('name', ''));
        $kind = $this->request->getQueryParam('kind') === RewriteItem::DEPRECATE ? RewriteItem::DEPRECATE : RewriteItem::RENAME;
        $token = $manifest?->tokens()[$name] ?? null;
        if ($manifest === null || $token === null) {
            throw new NotFoundHttpException(sprintf('There is no token "%s" in the live build.', $name));
        }
        $to = trim((string) $this->request->getQueryParam('to', ''));
        $replacement = trim((string) $this->request->getQueryParam('replacement', ''));
        $report = new ImpactReport($manifest);
        $rows = (new CraftUsageQuery())->rows($site->siteId, [$name]);
        $entryIds = array_values(array_unique(array_map(fn ($r) => (int) $r['entryId'], $rows)));
        $writer = new \BisonDigital\Variflow\Craft\changes\EntriesContentWriter(Plugin::getInstance()->usage->entries());
        $impact = $report->of($name, $rows, $writer->unversionedChannels($entryIds));
        $changes = Plugin::getInstance()->changes;

        $patch = null;
        if ($kind === RewriteItem::DEPRECATE) {
            $patch = $this->patch(RewriteItem::DEPRECATE, $name, $replacement === '' ? null : $replacement);
        } elseif ($to !== '') {
            $patch = $this->patch(RewriteItem::RENAME, $name, $to);
        }
        $refusal = $changes->service()->refusal($site->siteId, $name, $kind === RewriteItem::RENAME && $to !== '' ? $to : null);
        $this->view->registerAssetBundle(CpAsset::class);

        return $this->renderTemplate('variflow/_cp/change', [
            'title' => ($kind === RewriteItem::RENAME ? 'Rename ' : 'Deprecate ') . $name,
            'selectedSubnavItem' => 'tokens',
            'vfCrumbs' => [['label' => 'Tokens', 'url' => $this->url('variflow')], ['label' => (string) ($token['label'] ?? $name), 'url' => $this->url('variflow/token', ['name' => $name])]],
            'vfSite' => $site,
            'vfSiteHandle' => $site->shortName,
            'kind' => $kind,
            'name' => $name,
            'token' => $token,
            'to' => $to,
            'replacement' => $replacement,
            'replacements' => $report->replacements($name),
            'impact' => $impact,
            'pickerWarnings' => $kind === RewriteItem::RENAME && $to !== '' ? $report->pickers($changes->pickers()->all($site->siteId), $name, $to)['warnings'] : [],
            'fieldsNaming' => $changes->pickers()->naming($site->siteId, $name),
            'patch' => $patch,
            'refusal' => $refusal,
        ]);
    }

    /** POST: record a rename or deprecation (a deprecation with swap rewrites content now). */
    public function actionRequest(): Response
    {
        $this->requirePostRequest();
        $site = $this->site();
        $manifest = $this->manifest();
        $service = Plugin::getInstance()->changes->service();
        $kind = (string) $this->request->getBodyParam('kind');
        $name = trim((string) $this->request->getBodyParam('name', ''));
        $back = $this->url('variflow/token', ['name' => $name]);
        if ($manifest === null || ! isset($manifest->tokens()[$name])) {
            throw new NotFoundHttpException(sprintf('There is no token "%s" in the live build.', $name));
        }
        try {
            if ($kind === RewriteItem::RENAME) {
                $to = trim((string) $this->request->getBodyParam('to', ''));
                $rewrite = $this->request->getBodyParam('mode') === 'rewrite';
                $patch = $this->patch(RewriteItem::RENAME, $name, $to);
                if (! ($patch['ok'] ?? false) && ! isset($patch['unsupported'])) {
                    return $this->fail($back, (string) ($patch['error'] ?? 'The patch couldn\'t be made.'));
                }
                $rows = (new CraftUsageQuery())->rows($site->siteId, [$name]);
                $item = $service->requestRename($site->siteId, $name, $to, $rewrite, $patch['json'] ?? null, Changes::userId(), count(array_unique(array_column($rows, 'entryId'))), count($rows));
                $this->setSuccessFlash(vsprintf(Craft::t('variflow', $rewrite ? 'variflow_cp_renamed_queued' : 'variflow_cp_renamed_alias'), [$name, $to]) . '.' . (isset($patch['file']) ? ' Commit the patch to ' . $patch['file'] . ', then build.' : ''));

                return $this->redirect($this->url('variflow/token', ['name' => $name]));
            }
            $replacement = trim((string) $this->request->getBodyParam('replacement', ''));
            $replacement = $replacement === '' ? null : $replacement;
            $swap = $this->request->getBodyParam('mode') === 'swap';
            if ($replacement !== null && ! in_array($replacement, array_column((new ImpactReport($manifest))->replacements($name), 'name'), true)) {
                return $this->fail($back, sprintf('%s isn\'t an active token of the same type.', $replacement));
            }
            if ($swap && $replacement === null) {
                return $this->fail($back, 'Choose a replacement to swap stored values to.');
            }
            $patch = $this->patch(RewriteItem::DEPRECATE, $name, $replacement);
            if (! ($patch['ok'] ?? false) && ! isset($patch['unsupported'])) {
                return $this->fail($back, (string) ($patch['error'] ?? 'The patch couldn\'t be made.'));
            }
            if ($swap && count((new CraftUsageQuery())->rows($site->siteId, [$name])) > \BisonDigital\Variflow\Craft\jobs\RunChange::INLINE_LIMIT) {
                $refused = $service->refusal($site->siteId, $name, null);
                if ($refused !== null) {
                    throw new ChangeRefused($refused);
                }
                \craft\helpers\Queue::push(new \BisonDigital\Variflow\Craft\jobs\RunChange(['siteId' => $site->siteId, 'kind' => 'swap', 'from' => $name, 'to' => (string) $replacement, 'patchJson' => $patch['json'] ?? null, 'userId' => Changes::userId()]));
                $this->setSuccessFlash(sprintf('The swap of %s to %s is queued: it has too many references to run while you wait. Builds › Queued changes shows it when it\'s done.', $name, $replacement) . (isset($patch['file']) ? ' Commit the patch to ' . $patch['file'] . ', then build.' : ''));

                return $this->redirect($back);
            }
            $item = $service->requestDeprecate($site->siteId, $name, $replacement, $swap, $patch['json'] ?? null, Changes::userId(), $manifest);
            if ($item->status === RewriteItem::FAILED) {
                return $this->fail($back, 'The swap failed: ' . $item->note);
            }
            $this->setSuccessFlash(($swap ? sprintf('%s: %d reference%s in %d entr%s now store %s.', $name, $item->referencesAffected, $item->referencesAffected === 1 ? '' : 's', $item->entriesAffected, $item->entriesAffected === 1 ? 'y' : 'ies', $replacement) : sprintf('Deprecation of %s recorded.', $name)) . (isset($patch['file']) ? ' Commit the patch to ' . $patch['file'] . ', then build.' : ''));
        } catch (ChangeRefused $e) {
            return $this->fail($back, $e->getMessage());
        }

        return $this->redirect($back);
    }

    /** POST: cancel, retry or undo a change (from Builds' queue, or a token's pending banner). */
    public function actionAct(): Response
    {
        $this->requirePostRequest();
        $site = $this->site();
        $service = Plugin::getInstance()->changes->service();
        $id = (int) $this->request->getBodyParam('id');
        $back = $this->request->getBodyParam('name') ? $this->url('variflow/token', ['name' => (string) $this->request->getBodyParam('name')]) : $this->url('variflow/builds');
        try {
            switch ((string) $this->request->getBodyParam('do')) {
                case 'cancel':
                    $item = $service->cancel($site->siteId, $id);
                    $this->setSuccessFlash(sprintf('Change #%d (%s) cancelled.', $item->id, $item->fromRef));
                    break;
                case 'retry':
                    $item = $service->retry($site->siteId, $id, $this->manifest());
                    $item->status === RewriteItem::FAILED ? $this->setFailFlash((string) $item->note) : $this->setSuccessFlash(sprintf('Change #%d: %s. %s', $item->id, $item->status, (string) $item->note));
                    break;
                case 'undo':
                    $r = $service->undo($site->siteId, $id);
                    $this->setSuccessFlash(sprintf('Undo restored %d value%s from other plugins. Craft content is in its revisions.', $r['restored'], $r['restored'] === 1 ? '' : 's'));
                    break;
                default:
                    return $this->fail($back, 'Unknown action.');
            }
        } catch (ChangeRefused $e) {
            return $this->fail($back, $e->getMessage());
        }

        return $this->redirect($back);
    }

    /** Remap removed tokens a failed build still has in content (EE's Remap). */
    public function actionRemap(): ?Response
    {
        $site = $this->site();
        $plugin = Plugin::getInstance();
        $view = new BuildsView($plugin->builds->history($site, 100), $plugin->builds->files(), $site);
        $failed = $view->unpublished();
        $live = $view->live();
        $wanted = (int) ($this->request->getParam('build') ?? 0);
        if ($failed === null || $live === null || $failed->id !== $wanted) {
            Craft::$app->getSession()->setNotice('That build is no longer the one to remap: the newest build has changed.');

            return $this->redirect($this->url('variflow/builds'));
        }
        $blocking = $view->failure($failed)['blocking'];
        if ($blocking === []) {
            Craft::$app->getSession()->setNotice('Nothing to remap: no removed token is still in use.');

            return $this->redirect($this->url('variflow/builds'));
        }
        $sources = TokenSources::read($plugin->builds->files(), $site);
        $fileChanged = $sources->site === null || $sources->hash() !== $failed->fileHash;
        $plan = null;
        if (! $fileChanged) {
            try {
                $core = $plugin->builds->core();
                $plan = new RemapPlan($core, $this->manifest(), $plugin->builds->liveSet($site)->set(), $sources->load($core), (int) $live->id, (int) $failed->id);
            } catch (\Throwable) {
                $fileChanged = true;
            }
        }
        $query = new CraftUsageQuery();
        $usage = [];
        foreach ($blocking as $b) {
            $usage[$b['reference']] = $query->rows($site->siteId, [$b['reference']]);
        }

        if ($this->request->getIsPost()) {
            return $plan === null ? $this->fail($this->url('variflow/remap', ['build' => $failed->id]), 'The token file has changed since the build failed: rebuild first.') : $this->applyRemap($plan, array_keys($usage), (int) $failed->id);
        }

        $entries = [];
        foreach ($usage as $list) {
            foreach ($list as $r) {
                $entries[(int) $r['entryId']] = true;
            }
        }
        $this->view->registerAssetBundle(CpAsset::class);

        return $this->renderTemplate('variflow/_cp/remap', [
            'title' => 'Remap removed tokens',
            'selectedSubnavItem' => 'builds',
            'vfCrumbs' => [['label' => 'Builds', 'url' => $this->url('variflow/builds')]],
            'vfSite' => $site,
            'vfSiteHandle' => $site->shortName,
            'failed' => $failed,
            'liveBuild' => $live,
            'rows' => $plan === null ? [] : array_map(fn ($ref) => $plan->row((string) $ref, $usage[$ref]), array_keys($usage)),
            'blocking' => $blocking,
            'entries' => count($entries),
            'fileChanged' => $fileChanged,
        ]);
    }

    /** @param list<string> $removed */
    private function applyRemap(RemapPlan $plan, array $removed, int $failedId): Response
    {
        $site = $this->site();
        $picks = (array) $this->request->getBodyParam('replace', []);
        $back = $this->url('variflow/remap', ['build' => $failedId]);
        foreach ($removed as $i => $ref) {
            if (! $plan->allows((string) $ref, (string) ($picks[$i] ?? ''))) {
                return $this->fail($back, sprintf('Choose a replacement for %s from the list.', $ref));
            }
        }
        $service = Plugin::getInstance()->changes->service();
        $total = 0;
        foreach ($removed as $ref) {
            $total += count((new CraftUsageQuery())->rows($site->siteId, [(string) $ref]));
        }
        if ($total > \BisonDigital\Variflow\Craft\jobs\RunChange::INLINE_LIMIT) {
            $last = array_key_last($removed);
            foreach ($removed as $i => $ref) {
                \craft\helpers\Queue::push(new \BisonDigital\Variflow\Craft\jobs\RunChange(['siteId' => $site->siteId, 'kind' => 'remap', 'from' => (string) $ref, 'to' => (string) $picks[$i], 'userId' => Changes::userId(), 'rebuild' => $i === $last && $this->request->getBodyParam('rebuild') === 'y']));
            }
            $this->setSuccessFlash(sprintf('%d reference%s to remap: queued, with the rebuild after. Builds › Queued changes shows each when it\'s done.', $total, $total === 1 ? '' : 's'));

            return $this->redirect($this->url('variflow/builds'));
        }
        $refs = 0;
        $notes = [];
        try {
            foreach ($removed as $i => $ref) {
                $item = $service->remap($site->siteId, (string) $ref, (string) $picks[$i], Changes::userId(), $this->manifest());
                if ($item->status === RewriteItem::FAILED) {
                    return $this->fail($back, sprintf('Remapping %s failed: %s', $ref, $item->note));
                }
                $refs += $item->referencesAffected;
                $notes[] = sprintf('%s → %s: %s', $ref, $picks[$i], $item->note);
            }
        } catch (ChangeRefused $e) {
            return $this->fail($back, $e->getMessage());
        }
        $done = sprintf('Remapped %d reference%s.', $refs, $refs === 1 ? '' : 's') . ' ' . implode(' ', $notes);
        if ($this->request->getBodyParam('rebuild') !== 'y') {
            $this->setSuccessFlash($done . ' Rebuild to publish the token file.');

            return $this->redirect($this->url('variflow/builds'));
        }
        $result = Plugin::getInstance()->builds->build($site, 'cp');
        $message = $done . ' ' . implode(' ', $result->messages);
        in_array($result->status, [BuildResult::PUBLISHED, BuildResult::UNCHANGED], true) ? $this->setSuccessFlash($message) : $this->setFailFlash('The rebuild still failed. ' . $message);

        return $this->redirect($this->url('variflow/builds'));
    }

    /** @return array<string, mixed> PatchService's result, with the file relative to the project */
    private function patch(string $kind, string $name, ?string $to): array
    {
        $result = Plugin::getInstance()->changes->patches()->patch($this->site(), $kind, $name, $to);
        if (isset($result['file'])) {
            $root = rtrim(Craft::getAlias('@root'), '/') . '/';
            $result['file'] = str_starts_with((string) $result['file'], $root) ? substr((string) $result['file'], strlen($root)) : $result['file'];
        }

        return $result;
    }

    private function fail(string $back, string $message): Response
    {
        $this->setFailFlash($message);

        return $this->redirect($back);
    }

    private function site(): SiteConfig
    {
        if ($this->site === null) {
            $configs = Plugin::getInstance()->siteConfigs;
            $requested = Cp::requestedSite();
            $this->site = $requested === null ? $configs->primary() : $configs->forSite((int) $requested->id);
        }

        return $this->site;
    }

    private function manifest(): ?ManifestView
    {
        $m = Plugin::getInstance()->builds->live($this->site())->manifest();

        return $m === null ? null : new ManifestView($m);
    }

    /** @param array<string, mixed> $params */
    private function url(string $path, array $params = []): string
    {
        return UrlHelper::cpUrl($path, $params + ['site' => $this->site()->shortName]);
    }
}
