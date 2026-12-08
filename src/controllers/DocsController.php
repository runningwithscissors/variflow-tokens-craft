<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\web\assets\CpAsset;
use BisonDigital\Variflow\Platform\Cp\DocsGuide;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The user guide inside the CP (Phase C5; EE's Docs route): variflow/docs/<page>. Built into
 * craft/docs/site/cp.json by tools/docs-site/build.php --guide=craft from the plugin's Markdown.
 * ?img=x.webp serves the guide's images, if it has any, because the plugin's folder isn't public.
 * Anyone who can view the plugin's pages can read it.
 */
class DocsController extends Controller
{
    private const DIR = __DIR__ . '/../../docs/site';

    private ?SiteConfig $site = null;

    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-variflow');
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        return parent::beforeAction($action);
    }

    public function actionIndex(string $page = ''): Response
    {
        $img = $this->request->getQueryParam('img');
        if (is_string($img) && $img !== '') {
            return $this->image($img);
        }

        $site = $this->site();
        $this->view->registerAssetBundle(CpAsset::class);
        $guide = DocsGuide::load(self::DIR);
        $vars = [
            'selectedSubnavItem' => 'docs',
            'vfSite' => $site,
            'vfSiteHandle' => $site->shortName,
        ];
        if ($guide === null) {
            return $this->renderTemplate('variflow/_cp/docs', $vars + [
                'title' => 'Docs',
                'vfCrumbs' => [],
                'guide' => null,
            ]);
        }

        $slug = $page === '' ? 'index' : $page;
        $entry = $guide->page($slug);
        if ($entry === null) {
            throw new NotFoundHttpException(sprintf('There is no page "%s" in the guide.', $slug));
        }
        $link = fn (string $s): string => $this->url($s === 'index' ? 'variflow/docs' : 'variflow/docs/' . $s);
        [$prev, $next] = $guide->around($slug);
        $links = [];
        foreach (array_merge(...array_values($guide->nav())) as $s) {
            $links[$s] = $link($s);
        }

        return $this->renderTemplate('variflow/_cp/docs', $vars + [
            'title' => (string) ($entry['title'] ?? $slug),
            'vfCrumbs' => $slug === 'index' ? [] : [['label' => 'Docs', 'url' => $link('index')]],
            'guide' => $guide,
            'slug' => $slug,
            'page' => $entry,
            'html' => DocsGuide::rewrite((string) ($entry['html'] ?? ''), $link, fn (string $file): string => $this->imageUrl($file)),
            'links' => $links,
            'prev' => $prev,
            'next' => $next,
        ]);
    }

    private function imageUrl(string $file): string
    {
        $path = DocsGuide::imagePath(self::DIR, $file);

        return UrlHelper::cpUrl('variflow/docs', ['img' => $file, 'v' => $path === null ? '0' : substr((string) md5_file($path), 0, 10)]);
    }

    private function image(string $file): Response
    {
        $path = DocsGuide::imagePath(self::DIR, $file);
        if ($path === null) {
            throw new NotFoundHttpException('There is no such image in the guide.');
        }
        // The URL carries a content hash, so the browser can keep the file.
        $this->response->getHeaders()
            ->set('Cache-Control', 'private, max-age=31536000, immutable')
            ->set('X-Content-Type-Options', 'nosniff');

        return $this->response->sendFile($path, $file, ['mimeType' => 'image/webp', 'inline' => true]);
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

    /** A CP URL that keeps the selected site, as the other pages' links do. */
    private function url(string $path): string
    {
        return UrlHelper::cpUrl($path, ['site' => $this->site()->shortName]);
    }
}
