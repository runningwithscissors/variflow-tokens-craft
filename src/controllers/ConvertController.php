<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Craft\convert\CraftFieldTarget;
use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\web\assets\CpAsset;
use BisonDigital\Variflow\Platform\Convert\Conversion;
use BisonDigital\Variflow\Platform\Convert\ConversionPlan;
use BisonDigital\Variflow\Platform\Convert\ConvertRefused;
use BisonDigital\Variflow\Platform\Convert\ConvertService;
use BisonDigital\Variflow\Platform\Convert\ConvertTarget;
use BisonDigital\Variflow\Platform\Cp\ConversionReview;
use BisonDigital\Variflow\Platform\Field\ChoiceSet;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use Craft;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Convert a field (EE's Convert and Conversion routes): Pick field → Review mappings → Convert.
 *
 *   GET                 the convertible fields, and past conversions
 *   POST step=settings  the chosen field's Variflow Token settings, pre-filled (the field's own form)
 *   POST step=review    the review; do=dry adds the dry run, do=convert runs it
 *   POST action=resume|undo with id   finish or undo a conversion, then show it (convert/<id>)
 *
 * Stateless, as in EE: every step posts the field, the settings and the mapping back, plus the
 * value-set hash the review was shown with. Needs "Run builds and roll back". Converting,
 * finishing and undoing switch the field's type (project config), so they're refused when admin
 * changes are off; the review and the dry run always work.
 */
class ConvertController extends Controller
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

    public function actionIndex(): Response
    {
        $service = Plugin::getInstance()->conversions->service();
        $site = $this->site();
        $isPost = $this->request->getIsPost();

        $action = (string) $this->request->getBodyParam('do', '');
        if ($isPost && in_array($action, ['resume', 'undo'], true)) {
            return $this->act($service, $action, (int) $this->request->getBodyParam('id'));
        }

        $step = $isPost ? (string) $this->request->getBodyParam('step', '') : 'pick';
        $key = trim((string) $this->request->getBodyParam('target', ''));
        if (! in_array($step, ['settings', 'review'], true) || $key === '') {
            return $this->pick($service);
        }

        try {
            $target = $service->target($site->siteId, $key);
        } catch (ConvertRefused $e) {
            return $this->pick($service, $e->getMessage());
        }
        $manifest = $this->manifest();
        if ($manifest === null) {
            return $this->pick($service, 'There\'s no live build yet, so there are no tokens to convert to. Run php craft variflow/build first.');
        }

        // Settings come from the settings form or, after it, as JSON.
        $json = (string) $this->request->getBodyParam('settings', '');
        if ($json !== '') {
            $settings = FieldSettings::fromArray(json_decode($json, true) ?: []);
        } elseif ($step === 'review' || $this->request->getBodyParam('mode') !== null) {
            $settings = $this->postedSettings();
        } else {
            $settings = $service->suggest($target, $manifest);
        }
        $problems = $service->settingsProblems($settings, $manifest);
        if ($step === 'settings' || $problems !== []) {
            return $this->page('pick', [
                'target' => $target,
                'settings' => $settings,
                'problems' => $step === 'review' ? $problems : [],
                // For the Variflow Token field's own settings form (variflow/_field/settings).
                'field' => new TokenField(['handle' => $target->key()]),
                'manifest' => $manifest,
                'choices' => ChoiceSet::for($settings, $manifest, false)->choices,
                'schemes' => array_keys($manifest->schemes()),
                'components' => array_keys($manifest->variantGroups()),
                'tiers' => FieldSettings::TIERS,
                'types' => FieldSettings::TYPES,
            ]);
        }

        $decisions = array_map('strval', array_filter((array) $this->request->getBodyParam('m', []), 'is_string'));
        $keepRaw = $this->request->getBodyParam('keep_raw') === 'y';
        $hatchWas = $this->request->getBodyParam('keep_raw_was');
        $plan = $service->plan($target, $settings, $manifest, $decisions, $keepRaw, true, $hatchWas !== null && ($hatchWas === 'y') !== $keepRaw);
        $do = (string) $this->request->getBodyParam('do', '');
        $notice = null;
        $dry = null;
        $conversions = Plugin::getInstance()->conversions;

        if ($do === 'dry') {
            $dry = $service->dryRun($plan);
        } elseif ($do === 'convert') {
            $dry = $service->dryRun($plan);
            if (! $conversions->allowed()) {
                $notice = $conversions->refusedMessage();
                $dry = null;
            } elseif ($dry['too_big_for_cp']) {
                $notice = 'too_big';
            } else {
                try {
                    $conversion = $service->convert($plan, (string) $this->request->getBodyParam('hash', ''), (int) (Craft::$app->getUser()->getId() ?? 0), true);
                    $this->flash($conversion->status === Conversion::DONE, Craft::t('variflow', $conversion->status === Conversion::DONE ? 'variflow_cp_convert_done' : 'variflow_cp_convert_stopped'), (string) $conversion->note);

                    return $this->redirect($this->url('variflow/convert/' . $conversion->id));
                } catch (ConvertRefused $e) {
                    $notice = $e->getMessage();
                    $dry = null;
                }
            }
        }

        $review = new ConversionReview($plan, $manifest);

        return $this->page('review', [
            'target' => $target,
            'settings' => $settings,
            'settingsJson' => (string) json_encode($settings->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'plan' => $plan,
            'groups' => $review->groups(),
            'summary' => $review->summary(),
            'defaultLabel' => $review->defaultLabel(),
            'options' => $review->options(),
            'keepRawValue' => ConversionPlan::KEEP_RAW,
            'dry' => $dry,
            'notice' => $notice,
            'command' => $this->command($target, $plan, $keepRaw),
        ]);
    }

    /** One conversion: counts, links, Finish or Undo (EE's Conversion route). */
    public function actionResult(int $id): Response
    {
        $service = Plugin::getInstance()->conversions->service();
        $conversion = $service->find($id);
        if ($conversion === null || $conversion->siteId !== $this->site()->siteId) {
            throw new NotFoundHttpException(Craft::t('variflow', 'variflow_cp_convert_unknown'));
        }
        $action = (string) $this->request->getBodyParam('do', '');
        if ($this->request->getIsPost() && in_array($action, ['resume', 'undo'], true)) {
            return $this->act($service, $action, $id);
        }

        $preview = null;
        $undoRefusal = null;
        if ($conversion->canUndo()) {
            try {
                $preview = $service->undoPreview($id);
            } catch (ConvertRefused $e) {
                $undoRefusal = $e->getMessage();
            }
        }
        $user = $conversion->memberId > 0 ? Craft::$app->getUsers()->getUserById($conversion->memberId) : null;
        $refs = array_values(array_unique(array_filter(
            array_map(fn ($v) => is_string($v) ? $v : '', $conversion->mapping),
            fn ($v) => $v !== '' && ! str_starts_with($v, 'scheme:'),
        )));
        sort($refs);

        return $this->page('result', [
            'conversion' => $conversion,
            'member' => $user === null ? Craft::t('variflow', 'variflow_cp_convert_cli') : (string) ($user->getFriendlyName() ?? $user->username),
            'fromType' => CraftFieldTarget::TYPES[$conversion->fromType] ?? $conversion->fromType,
            'preview' => $preview,
            'undoRefusal' => $undoRefusal,
            'stalled' => $conversion->isStalled(new \DateTimeImmutable()),
            'refs' => $refs,
            'unversioned' => array_values((array) ($conversion->counts['unversioned'] ?? [])),
            'fieldUrl' => UrlHelper::cpUrl('settings/fields/edit/' . $conversion->fieldId),
            'resultAction' => $this->url('variflow/convert/' . $conversion->id),
        ], [['label' => Craft::t('variflow', 'variflow_cp_convert_back'), 'url' => $this->url('variflow/convert')]]);
    }

    private function pick(ConvertService $service, ?string $error = null): Response
    {
        $site = $this->site();
        $history = $service->recent($site->siteId, 25);
        $now = new \DateTimeImmutable();
        $stalled = [];
        foreach ($history as $c) {
            $stalled[(int) $c->id] = $c->isStalled($now);
        }

        return $this->page('pick', [
            'target' => null,
            'targets' => $service->targets($site->siteId),
            'history' => $history,
            'stalled' => $stalled,
            'error' => $error,
        ]);
    }

    /** Finish or undo, then show the conversion. Both are refused when admin changes are off. */
    private function act(ConvertService $service, string $action, int $id): Response
    {
        $back = $this->url('variflow/convert/' . $id);
        $conversions = Plugin::getInstance()->conversions;
        $refusedTitle = Craft::t('variflow', $action === 'undo' ? 'variflow_cp_convert_undo_refused' : 'variflow_cp_convert_resume_refused');
        $found = $service->find($id);
        if ($found === null || $found->siteId !== $this->site()->siteId) {
            throw new NotFoundHttpException(Craft::t('variflow', 'variflow_cp_convert_unknown'));
        }
        if (! $conversions->allowed()) {
            $this->flash(false, $refusedTitle, $conversions->refusedMessage());

            return $this->redirect($back);
        }
        try {
            $c = $action === 'undo' ? $service->undo($id) : $service->resume($id);
        } catch (ConvertRefused $e) {
            $this->flash(false, $refusedTitle, $e->getMessage());

            return $this->redirect($back);
        } catch (\Throwable $e) {
            $this->flash(false, Craft::t('variflow', 'variflow_cp_convert_undo_stopped'), $e->getMessage());

            return $this->redirect($back);
        }
        if ($action === 'undo') {
            $body = sprintf(Craft::t('variflow', 'variflow_cp_convert_undone_body'), $c->count('restored'), $c->count('restored_entries'));
            if ($c->count('kept') > 0) {
                $body .= ' ' . sprintf(Craft::t('variflow', 'variflow_cp_convert_undone_kept'), $c->count('kept'));
            }
            $this->flash(true, Craft::t('variflow', 'variflow_cp_convert_undone'), $body);

            return $this->redirect($back);
        }
        $done = $c->status === Conversion::DONE;
        $this->flash($done, Craft::t('variflow', $done ? 'variflow_cp_convert_done' : 'variflow_cp_convert_stopped'), (string) $c->note);

        return $this->redirect($back);
    }

    /** The Variflow Token settings form's fields (variflow/_field/settings), as FieldSettings reads them. */
    private function postedSettings(): FieldSettings
    {
        $r = $this->request;

        return FieldSettings::fromArray([
            'mode' => (string) $r->getBodyParam('mode', ''),
            'allowed_schemes' => $r->getBodyParam('allowedSchemes'),
            'tiers' => $r->getBodyParam('tiers', []),
            'types' => $r->getBodyParam('types', []),
            'groups' => $r->getBodyParam('groups', []),
            'explicit' => $r->getBodyParam('explicit', []),
            'component' => (string) $r->getBodyParam('component', ''),
            'default' => (string) $r->getBodyParam('default', ''),
            'display' => (string) $r->getBodyParam('display', ''),
            'hide_deprecated' => $r->getBodyParam('hideDeprecated') ? 'y' : 'n',
        ]);
    }

    /**
     * The variflow/convert command for this review: settings and map as files to write.
     *
     * @return array{line: string, settings: string, map: string}
     */
    private function command(ConvertTarget $target, ConversionPlan $plan, bool $keepRaw): array
    {
        $map = [];
        foreach ($plan->rows() as $row) {
            $map[$row['value']] = $row['mapTo'] === ConversionPlan::KEEP_RAW ? 'keep' : $row['mapTo'];
        }
        $site = count(Craft::$app->getSites()->getAllSites()) > 1 ? ' --site=' . $this->site()->shortName : '';
        $flags = ' --settings=convert-settings.json --map=convert-map.json' . ($keepRaw ? ' --keep-raw' : '') . $site;

        return [
            'line' => 'php craft variflow/convert ' . $target->key() . $flags,
            'settings' => (string) json_encode($plan->settings->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'map' => (string) json_encode((object) $map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * @param array<string, mixed>                    $vars
     * @param list<array{label: string, url: string}> $crumbs
     */
    private function page(string $step, array $vars, array $crumbs = []): Response
    {
        $site = $this->site();
        $conversions = Plugin::getInstance()->conversions;
        $this->view->registerAssetBundle(CpAsset::class);
        $template = $step === 'result' ? 'variflow/_cp/conversion' : 'variflow/_cp/convert';

        return $this->renderTemplate($template, $vars + [
            'title' => Craft::t('variflow', 'variflow_cp_convert_title'),
            'selectedSubnavItem' => 'settings',
            'vfCrumbs' => [['label' => 'Tokens', 'url' => $this->url('variflow')], ...$crumbs],
            'vfSite' => $site,
            'vfSiteHandle' => $site->shortName,
            'step' => $step,
            'action' => $this->url('variflow/convert'),
            'error' => null,
            'allowed' => $conversions->allowed(),
            'refusedMessage' => $conversions->refusedMessage(),
            'limit' => $conversions->service()->cpLimit(),
        ]);
    }

    private function flash(bool $ok, string $title, string $body): void
    {
        $title = rtrim($title, '.');
        $message = $body === '' ? $title . '.' : $title . '. ' . $body;
        $ok ? $this->setSuccessFlash($message) : $this->setFailFlash($message);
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
