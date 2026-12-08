<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Assets\AssetLibrary;
use Craft;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Tokens › Assets (C6), EE's Assets page in Craft: logos, marks and other files, added and
 * changed without touching the token file.
 *
 *   GET  variflow/assets                the list
 *   GET  variflow/assets?new=1          the add form;  ?edit=<name>  the edit (or Replace) form
 *   POST variflow/assets/save           was, name, assetId[] (Craft's element select) or path,
 *                                       label, alt, decorative, description,
 *                                       swapAssetId[<scheme>][], swapPath[<scheme>], swapClear[<scheme>]
 *   POST variflow/assets/remove         name (Remove, or Undo replacement)
 *
 * Viewing needs "View tokens" (as Tokens and Schemes); changing needs "Run builds and roll back",
 * because every save builds (EE: super admins). With admin changes off the page is review-only.
 */
class AssetsController extends CpController
{
    public function actionIndex(): Response
    {
        $site = $this->site();
        $service = Plugin::getInstance()->assets;
        $editing = $this->request->getQueryParam('edit');
        if ($editing !== null || $this->request->getQueryParam('new')) {
            $this->requireChange();
            $form = $this->formFor(is_string($editing) ? $editing : null);
            if ($form === null) {
                $this->setFailFlash(sprintf(Craft::t('variflow', 'variflow_cp_asset_gone'), (string) $editing));

                return $this->redirect($this->url('variflow/assets'));
            }

            return $this->form($form, []);
        }
        $overview = $service->overview($site);

        return $this->page('assets', '_cp/assets', Craft::t('variflow', 'variflow_nav_assets'), [
            'problem' => $overview['problem'],
            'schemes' => $overview['schemes'],
            'rows' => $overview['rows'],
            'assetsFile' => $service->relative($site->assetsFile()),
            'tokensFileName' => basename($site->tokensFile),
            'canChange' => $this->can(Plugin::PERMISSION_BUILDS) && $service->writable(),
            'readOnly' => $this->can(Plugin::PERMISSION_BUILDS) && ! $service->writable(),
        ]);
    }

    /** POST: add or change an asset, then build. */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireChange();
        $site = $this->site();
        $service = Plugin::getInstance()->assets;
        $was = trim((string) $this->request->getBodyParam('was', ''));
        $was = $was === '' ? null : $was;
        $decorative = $this->request->getBodyParam('decorative') === 'y';
        $alt = trim((string) $this->request->getBodyParam('alt', ''));
        $form = [
            'was' => $was,
            'name' => trim((string) $this->request->getBodyParam('name', '')),
            'path' => trim((string) $this->request->getBodyParam('path', '')),
            'label' => trim((string) $this->request->getBodyParam('label', '')),
            'alt' => $alt,
            'decorative' => $decorative,
            'description' => trim((string) $this->request->getBodyParam('description', '')),
            'swaps' => [],
            'source' => null,
        ];
        if ($was !== null) {
            $form['source'] = $service->library()->find($site, $was)['source'] ?? null;
        }
        $errors = [];

        // The file: one picked or uploaded in Craft's Assets wins over a typed path.
        $pickedName = null;
        $assetId = self::firstId($this->request->getBodyParam('assetId'));
        if ($assetId !== null) {
            $picked = $service->pick($site, $assetId);
            if ($picked['refusal'] !== null) {
                $errors['file'] = $picked['refusal'];
            } else {
                $form['path'] = (string) $picked['value'];
                $pickedName = $picked['filename'];
            }
        }
        if ($form['name'] === '' && $was === null) {
            $form['name'] = $service->freeName($site, AssetLibrary::suggestName($pickedName ?? basename((string) parse_url($form['path'], PHP_URL_PATH))));
        }

        $overview = $service->library()->overview($site);
        $swapIds = (array) $this->request->getBodyParam('swapAssetId', []);
        $swapPaths = (array) $this->request->getBodyParam('swapPath', []);
        $swapClear = (array) $this->request->getBodyParam('swapClear', []);
        foreach (array_keys($overview['schemes']) as $scheme) {
            if (($swapClear[$scheme] ?? null) === 'y') {
                continue;
            }
            $swap = trim((string) ($swapPaths[$scheme] ?? ''));
            $id = self::firstId($swapIds[$scheme] ?? null);
            if ($id !== null) {
                $picked = $service->pick($site, $id);
                if ($picked['refusal'] !== null) {
                    $errors['swap_' . $scheme] = $picked['refusal'];
                } else {
                    $swap = (string) $picked['value'];
                }
            }
            $form['swaps'][$scheme] = $swap;
        }
        if ($errors !== []) {
            return $this->form($form, $errors);
        }

        $message = $service->save($site, $was, $form['name'], $form['path'], $form['label'], $decorative ? '' : ($alt === '' ? null : $alt), $form['description'], $form['swaps']);
        if ($message !== null) {
            return $this->form($form, ['form' => $message]);
        }
        $this->setSuccessFlash(trim(sprintf(Craft::t('variflow', $was === null ? 'variflow_cp_asset_added' : 'variflow_cp_asset_saved'), $form['name']) . '. ' . $service->builtNote()));

        return $this->redirect($this->url('variflow/assets'));
    }

    /** POST: remove an asset added here, or undo a replacement, then build. */
    public function actionRemove(): Response
    {
        $this->requirePostRequest();
        $this->requireChange();
        $site = $this->site();
        $service = Plugin::getInstance()->assets;
        $name = trim((string) $this->request->getBodyParam('name', ''));
        $row = $service->library()->find($site, $name);
        $message = $service->remove($site, $name);
        if ($message !== null) {
            $this->setFailFlash(Craft::t('variflow', 'variflow_cp_asset_not_removed') . ': ' . $message);
        } else {
            $title = ($row['source'] ?? null) === AssetLibrary::SOURCE_REPLACED
                ? sprintf(Craft::t('variflow', 'variflow_cp_asset_restored'), $name, basename($site->tokensFile))
                : sprintf(Craft::t('variflow', 'variflow_cp_asset_removed'), $name);
            $this->setSuccessFlash(trim($title . '. ' . $service->builtNote()));
        }

        return $this->redirect($this->url('variflow/assets'));
    }

    /** "Run builds and roll back", and admin changes on. */
    private function requireChange(): void
    {
        $this->requirePermission(Plugin::PERMISSION_BUILDS);
        if (! Plugin::getInstance()->assets->writable()) {
            throw new ForbiddenHttpException(Craft::t('variflow', 'variflow_cp_assets_review_only'));
        }
    }

    /**
     * The form's starting values: empty to add, or the asset's to edit; null when it's gone.
     *
     * @return array<string, mixed>|null
     */
    private function formFor(?string $name): ?array
    {
        if ($name === null) {
            return ['was' => null, 'name' => '', 'path' => '', 'label' => '', 'alt' => '', 'decorative' => false, 'description' => '', 'swaps' => [], 'source' => null];
        }
        $row = Plugin::getInstance()->assets->library()->find($this->site(), $name);
        if ($row === null) {
            return null;
        }

        return [
            'was' => $name,
            'name' => $name,
            'path' => $row['value'],
            'label' => (string) ($row['label'] ?? ''),
            'alt' => (string) ($row['alt'] ?? ''),
            'decorative' => $row['alt'] === '',
            'description' => (string) ($row['description'] ?? ''),
            'swaps' => array_map(fn (array $s) => (string) $s['value'], $row['swaps']),
            'source' => $row['source'],
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, string> $errors field => message
     */
    private function form(array $form, array $errors): Response
    {
        $site = $this->site();
        $overview = Plugin::getInstance()->assets->library()->overview($site);
        $from = [];
        foreach ($overview['rows'] as $row) {
            if ($row['name'] === $form['was']) {
                foreach ($row['swaps'] as $scheme => $swap) {
                    $from[$scheme] = $swap['from'];
                }
            }
        }
        $schemes = [];
        foreach ($overview['schemes'] as $scheme => $label) {
            $current = (string) ($form['swaps'][$scheme] ?? '');
            $schemes[] = [
                'name' => $scheme,
                'label' => $label,
                'value' => $current,
                'url' => $current === '' ? null : $site->assetUrl($current),
                'isImage' => preg_match(\BisonDigital\Variflow\Craft\services\Assets::IMAGE, $current) === 1,
                'from' => $from[$scheme] ?? null,
            ];
        }
        $path = (string) $form['path'];
        $adding = $form['was'] === null;
        $title = $adding
            ? Craft::t('variflow', 'variflow_cp_asset_add')
            : sprintf(Craft::t('variflow', $form['source'] === AssetLibrary::SOURCE_FILE ? 'variflow_cp_asset_replace_title' : 'variflow_cp_asset_edit_title'), $form['was']);
        if ($errors !== []) {
            $this->setFailFlash(Craft::t('variflow', isset($errors['form']) ? 'variflow_cp_asset_not_saved' : 'variflow_cp_asset_fix_below'));
        }

        return $this->page('assets', '_cp/asset_form', $title, [
            'form' => $form,
            'errors' => $errors,
            'adding' => $adding,
            'nameLocked' => in_array($form['source'], [AssetLibrary::SOURCE_FILE, AssetLibrary::SOURCE_REPLACED], true),
            'currentUrl' => $path === '' ? null : $site->assetUrl($path),
            'currentIsImage' => preg_match(\BisonDigital\Variflow\Craft\services\Assets::IMAGE, $path) === 1,
            'schemes' => $schemes,
            'tokensFileName' => basename($site->tokensFile),
            'sources' => Plugin::getInstance()->assets->pickerSources(),
        ], [['label' => Craft::t('variflow', 'variflow_nav_assets'), 'url' => $this->url('variflow/assets')]]);
    }

    /** The first ID an element select posts ("" when nothing was picked). */
    private static function firstId(mixed $posted): ?int
    {
        foreach ((array) $posted as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        return null;
    }
}
