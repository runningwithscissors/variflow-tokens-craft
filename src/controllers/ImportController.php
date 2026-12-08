<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Core\Import\Classification;
use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceOptions;
use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceResult;
use BisonDigital\Variflow\Core\Import\Modes\Inference\Proposal;
use BisonDigital\Variflow\Core\Import\Modes\Inference\TierInference;
use BisonDigital\Variflow\Core\Import\Modes\ModeReview;
use BisonDigital\Variflow\Craft\console\controllers\InitController;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\web\assets\CpAsset;
use BisonDigital\Variflow\Platform\Import\ImportRefused;
use BisonDigital\Variflow\Platform\Import\ImportService;
use BisonDigital\Variflow\Platform\Import\TokensImportService;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use Craft;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\Response;
use yii\web\UploadedFile;

/**
 * Import (Phase C4b; EE's Import route): a draft token file from existing CSS custom properties
 * (Source → Review → Result), or, on ?tab=tokens, from a Figma, Tokens Studio or DTCG resolver
 * export (Source → Review → Save / Download / Use as the token file).
 *
 * Stateless, as in EE: every step posts the source (the CSS, its path, or the packed uploads) and
 * the review's decisions back to this page with a "step" field; nothing about an import is stored.
 * The CSS tab never writes a file; the tokens tab writes only the draft next to the token file, or
 * makes that draft the token file on a site that has none. Needs "Run builds and roll back".
 */
class ImportController extends Controller
{
    public const STEPS = ['source', 'review', 'result'];
    public const TOKEN_STEPS = ['source', 'review', 'save', 'download', 'use'];

    private ?SiteConfig $site = null;

    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-variflow');
        $this->requirePermission(Plugin::PERMISSION_VIEW);
        $this->requirePermission(Plugin::PERMISSION_BUILDS);

        return parent::beforeAction($action);
    }

    /** GET shows the source step; POST carries the step and everything before it. */
    public function actionIndex(): Response
    {
        $root = rtrim(Craft::getAlias('@root'), '/');
        if ($this->request->getQueryParam('tab') === 'tokens') {
            return $this->tokens($root);
        }

        return $this->css($root);
    }

    /** The CSS tab. */
    private function css(string $root): Response
    {
        $site = $this->site();
        $service = new ImportService(Plugin::getInstance()->builds->core(), $root);
        $step = $this->request->getIsPost() ? (string) $this->request->getBodyParam('step', '') : 'source';
        if (! in_array($step, [...self::STEPS, 'download'], true)) {
            $step = 'source';
        }
        $sourceKind = $this->request->getBodyParam('source') === 'file' ? 'file' : 'paste';
        $path = trim((string) $this->request->getBodyParam('path', ''));
        $pasted = (string) $this->request->getBodyParam('css', '');
        $sourceVars = ['source' => $sourceKind, 'path' => $path, 'css' => $pasted, 'error' => null, 'root' => $root];

        if ($step === 'source') {
            return $this->page('source', $sourceVars);
        }

        // Every later step re-reads the source.
        try {
            if ($sourceKind === 'file') {
                $read = $service->readPath($path);
                $css = $read['css'];
                $label = $read['relative'];
            } else {
                $css = $service->check($pasted);
                $label = Craft::t('variflow', 'variflow_cp_import_pasted');
            }
        } catch (ImportRefused $e) {
            return $this->page('source', ['error' => $e->getMessage()] + $sourceVars);
        }

        $decisions = Classification::fromArray($this->request->getBodyParam('d'));
        $review = $service->review($css, $decisions);

        if (in_array($step, ['result', 'download'], true)) {
            if (! $review->valid || ($step === 'result' && $review->draft->errors !== [])) {
                // Decisions that couldn't be applied go back to Review to be fixed. An invalid
                // draft is never offered (the core guarantees one that validates).
                $step = 'review';
            } elseif ($step === 'download') {
                return $this->sendDraft($review->json);
            }
        }

        $draft = ImportService::relative(ImportService::defaultOutput($site->tokensFile), $root);
        $siteOption = count(Craft::$app->getSites()->getAllSites()) > 1 ? ' --site=' . $site->shortName : '';
        $rows = $review->rows();
        $groups = ['high' => [], 'medium' => [], 'manual' => []];
        foreach ($rows['tokens'] as $r) {
            $groups[$r['confidence']][] = $r + ['id' => 'vf-i-' . substr(md5($r['original']), 0, 10)];
        }
        $unclassified = array_map(fn (array $r) => $r + ['id' => 'vf-u-' . substr(md5($r['original'] . $r['context']), 0, 10)], $rows['unclassified']);

        return $this->page($step, [
            'source' => $sourceKind,
            'path' => $sourceKind === 'file' ? $path : '',
            'css' => $sourceKind === 'paste' ? $css : '',
            'label' => $label,
            'review' => $review,
            'summary' => $review->summary(),
            'tokenRows' => [...$groups['high'], ...$groups['medium'], ...$groups['manual']],
            'tokenCount' => count($rows['tokens']),
            'overrides' => $rows['overrides'],
            'unclassified' => $unclassified,
            'decisions' => $decisions->decisions,
            'tokensFile' => ImportService::relative($site->tokensFile, $root),
            'hasTokensFile' => is_file($site->tokensFile),
            'draftFile' => $draft,
            'command' => $sourceKind === 'file'
                ? sprintf('php craft variflow/import %s%s', escapeshellarg($path), $siteOption)
                : 'php craft variflow/import <your-file.css>' . $siteOption,
            'configLine' => InitController::configLines($draft),
        ]);
    }

    /** The Design tokens tab. */
    private function tokens(string $root): Response
    {
        $site = $this->site();
        $service = new TokensImportService(Plugin::getInstance()->builds->core());
        $step = $this->request->getIsPost() ? (string) $this->request->getBodyParam('step', '') : 'source';
        if (! in_array($step, self::TOKEN_STEPS, true)) {
            $step = 'source';
        }
        if ($step === 'source') {
            return $this->tokensPage('source', ['error' => null]);
        }
        if ($step === 'use') {
            return $this->useDraft($root);
        }

        try {
            $uploads = self::uploads();
            $fresh = $uploads !== [];
            $files = $fresh ? $service->readUploads($uploads) : $service->unpack((string) $this->request->getBodyParam('bundle', ''));
            // The optional extras file comes with the export's upload, then travels like it.
            $extrasFile = $fresh ? $service->readExtrasUpload(self::upload('extras')) : $service->unpackExtras((string) $this->request->getBodyParam('extras_bundle', ''));
            $extras = $extrasFile === null ? null : $service->extras($extrasFile[0], $extrasFile[1]);
            $use = $this->request->getBodyParam('use');
            $choices = [
                'schemes_from' => trim((string) $this->request->getBodyParam('schemes_from', '')),
                'default' => trim((string) $this->request->getBodyParam('default', '')),
                'use' => array_filter(array_map('strval', is_array($use) ? $use : []), fn ($v) => trim($v) !== ''),
            ];
            $inference = TokensImportService::inferenceOptions($this->request->getBodyParam('infer'), $this->request->getBodyParam('decide'));
            [$review, $choices] = $service->settle($files, $choices, $inference, $extras);
        } catch (ImportRefused $e) {
            return $this->tokensPage('source', ['error' => $e->getMessage()]);
        }

        $draft = ImportService::defaultOutput($site->tokensFile);
        $multi = array_values(array_filter($review->groups, fn ($g) => count($g['modes']) > 1));
        $schemeGroup = null;
        foreach ($review->groups as $g) {
            if ($g['name'] === $choices['schemes_from']) {
                $schemeGroup = $g;
            }
        }
        $vars = [
            'review' => $review,
            'bundle' => TokensImportService::pack($files),
            'extrasBundle' => TokensImportService::packExtras($extrasFile),
            'choices' => $choices,
            'multi' => $multi,
            'schemeGroup' => $schemeGroup,
            'infer' => $review->inference === null ? null : self::inferView($review->inference),
            'extrasView' => $review->extras === null ? null : self::extrasView($review),
            'draftFile' => ImportService::relative($draft, $root),
            'draftExists' => is_file($draft),
            'tokensFile' => ImportService::relative($site->tokensFile, $root),
            'hasTokensFile' => is_file($site->tokensFile),
            'saved' => false,
            'saveError' => null,
        ];

        if (in_array($step, ['save', 'download'], true) && $review->valid()) {
            if ($step === 'download') {
                return $this->sendDraft((string) $review->json);
            }
            $this->requirePostRequest();
            // Production (admin changes off): review-only. Files there come from deploys.
            $why = ! self::writable() ? 'readonly' : TokensImportService::saveDraft((string) $review->json, $draft, $site->tokensFile, $this->request->getBodyParam('overwrite') === 'y');
            $vars['saved'] = $why === null;
            $vars['saveError'] = $why === null ? null : ['why' => $why, 'folder' => ImportService::relative(dirname($draft), $root)];
            $vars['draftExists'] = is_file($draft);
        }

        return $this->tokensPage('review', $vars);
    }

    /**
     * "Use as the token file": the saved draft becomes the token file, on a site that has none.
     * Never replaces a token file (TokensImportService::useAsTokenFile).
     */
    private function useDraft(string $root): Response
    {
        $this->requirePostRequest();
        $tokensFile = $this->site()->tokensFile;
        $draft = ImportService::defaultOutput($tokensFile);
        $why = ! self::writable() ? 'readonly' : TokensImportService::useAsTokenFile($draft, $tokensFile);

        return $this->tokensPage('used', [
            'used' => $why === null,
            'useError' => $why,
            'tokensFile' => ImportService::relative($tokensFile, $root),
            'draftFile' => ImportService::relative($draft, $root),
            'tokensFolder' => ImportService::relative(dirname($tokensFile), $root),
        ]);
    }

    /**
     * What the inference panel shows, kind by kind (EE's _import_infer works this out in the view).
     *
     * @return list<array<string, mixed>>
     */
    private static function inferView(InferenceResult $inference): array
    {
        $out = [];
        foreach ([InferenceOptions::LABEL, InferenceOptions::TIER, InferenceOptions::PAIR, InferenceOptions::DERIVE] as $kind) {
            $proposals = $inference->of($kind);
            $on = (bool) ($inference->enabled[$kind] ?? false);
            $reasons = [];
            foreach ($kind === InferenceOptions::TIER ? $inference->tierReasons : [] as $code => $n) {
                $reasons[] = ['n' => (int) $n, 'label' => TierInference::REASONS[$code] ?? (string) $code];
            }
            $out[] = [
                'kind' => $kind,
                'on' => $on,
                'supplied' => $inference->supplied[$kind] ?? null,
                'proposals' => array_map(fn (Proposal $p) => ['p' => $p, 'key' => InferenceOptions::key($p->id())], $proposals),
                'ticked' => count(array_filter($proposals, fn (Proposal $p) => $p->accepted)),
                'fails' => $kind === InferenceOptions::PAIR ? count(array_filter($proposals, fn (Proposal $p) => $p->accepted && ($p->detail['pass'] ?? false) === false)) : 0,
                'tiers' => $kind === InferenceOptions::TIER ? $inference->tiers : [],
                'reasons' => $reasons,
                'not' => $inference->notInferredOf($kind),
                'mixTarget' => $kind === InferenceOptions::DERIVE ? $inference->mixTarget : null,
                'mixTargetCreated' => $inference->mixTargetCreated,
            ];
        }

        return $out;
    }

    /** What the extras panel shows. @return array<string, mixed> */
    private static function extrasView(ModeReview $review): array
    {
        $pairs = $review->extrasOf('pair');
        $written = array_values(array_filter($pairs, fn ($p) => $p['status'] === 'added'));

        return [
            'file' => (string) ($review->extras['file'] ?? ''),
            'lines' => array_values(array_filter($review->extras['lines'] ?? [], fn ($l) => $l['kind'] !== 'pair')),
            'pairs' => $pairs,
            'conflicts' => count($review->extrasConflicts()),
            'written' => count($written),
            'fails' => count(array_filter($written, fn ($p) => ($p['pass'] ?? false) === false)),
        ];
    }

    /** @return ?array{name: string, tmp_name: string, size: int, error: int} a single-file input */
    private static function upload(string $field): ?array
    {
        $file = UploadedFile::getInstanceByName($field);

        return $file === null ? null : self::uploadArray($file);
    }

    /** @return list<array{name: string, tmp_name: string, size: int, error: int}> */
    private static function uploads(): array
    {
        $out = [];
        foreach (UploadedFile::getInstancesByName('files') as $file) {
            if ($file->error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = self::uploadArray($file);
        }

        return $out;
    }

    /** @return array{name: string, tmp_name: string, size: int, error: int} */
    private static function uploadArray(UploadedFile $file): array
    {
        return ['name' => (string) $file->name, 'tmp_name' => (string) $file->tempName, 'size' => (int) $file->size, 'error' => (int) $file->error];
    }

    private function sendDraft(string $json): Response
    {
        $name = basename(ImportService::defaultOutput($this->site()->tokensFile));

        return $this->response->sendContentAsFile($json, $name, ['mimeType' => 'application/json']);
    }

    /** @param array<string, mixed> $vars */
    private function tokensPage(string $step, array $vars): Response
    {
        return $this->show('tokens', $step, Craft::t('variflow', 'variflow_cp_tokens_title'), $vars + [
            'limitMb' => TokensImportService::MAX_TOTAL_BYTES / 1048576,
        ]);
    }

    /** @param array<string, mixed> $vars */
    private function page(string $step, array $vars): Response
    {
        return $this->show('css', $step, Craft::t('variflow', 'variflow_cp_import_title'), $vars + [
            'error' => null,
            'types' => Classification::TYPES,
            'tiers' => ['primitive', 'semantic', 'component'],
        ]);
    }

    /** @param array<string, mixed> $vars */
    /** Message for import on production (Jon, C5 decision 2). */
    public const READ_ONLY = 'Admin changes are off here, so import is review-only: download the draft, or import in development and deploy the token file.';

    /** Whether import may write files: admin changes on (development). */
    public static function writable(): bool
    {
        return (bool) Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    private function show(string $tab, string $step, string $title, array $vars): Response
    {
        $site = $this->site();
        $this->view->registerAssetBundle(CpAsset::class);

        return $this->renderTemplate('variflow/_cp/import', $vars + [
            'title' => $title,
            'selectedSubnavItem' => 'tokens',
            'vfCrumbs' => [['label' => 'Tokens', 'url' => $this->url('variflow')]],
            'vfSite' => $site,
            'vfSiteHandle' => $site->shortName,
            'tab' => $tab,
            'step' => $step,
            'action' => $this->url('variflow/import', $tab === 'tokens' ? ['tab' => 'tokens'] : []),
            'importWritable' => self::writable(),
            'importReadOnly' => self::READ_ONLY,
        ]);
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

    /** A CP URL in this section, keeping the selected site. @param array<string, mixed> $params */
    private function url(string $path, array $params = []): string
    {
        return UrlHelper::cpUrl($path, $params + ['site' => $this->site()->shortName]);
    }
}
