<?php

namespace BisonDigital\Variflow\Craft\web\assets;

use BisonDigital\Variflow\Platform\Integration\PickerLoader;
use Craft;
use craft\web\AssetBundle;
use craft\web\View;

/**
 * The <vf-picker> web component: the same Lit bundle EE ships (components/, built by Vite),
 * copied into resources/build by tools/build.php. Its entry file is hashed, so it's read from
 * the Vite manifest. Without it, the field's no-JS fallback still saves.
 */
class PickerAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = dirname(__DIR__, 3) . '/resources/build';
        $entry = self::entry($this->sourcePath);
        $this->js = $entry === null ? [] : [$entry];
        $this->jsOptions = ['type' => 'module'];
        parent::init();
    }

    /** Register on a view; false when the bundle isn't built. */
    public static function registerOn(View $view): bool
    {
        if (self::entry(dirname(__DIR__, 3) . '/resources/build') === null) {
            return false;
        }
        $view->registerAssetBundle(self::class);

        return true;
    }

    /**
     * The picker loader (API 6), on every CP page: a small inline script that imports this bundle
     * the first time a <vf-picker> that isn't defined yet appears (a fragment, a slideout, another
     * plugin's innerHTML), and nothing on pages without one. False when the bundle isn't built.
     */
    public static function registerLoader(View $view): bool
    {
        $dir = dirname(__DIR__, 3) . '/resources/build';
        $entry = self::entry($dir);
        if ($entry === null) {
            return false;
        }
        // The URL the bundle's own <script> gets (timestamp and all), so a page that has both
        // imports it once.
        $assets = Craft::$app->getAssetManager();
        $bundle = $assets->getBundle(self::class);
        $src = $assets->getAssetUrl($bundle, $entry);
        if (! is_string($src) || $src === '') {
            return false;
        }
        $manifest = $assets->getAssetUrl($bundle, 'manifest.json', false);
        $view->registerJs(PickerLoader::script($src, is_string($manifest) && $manifest !== '' ? $manifest : null), View::POS_END, 'variflow-picker-loader');

        return true;
    }

    /** The Vite manifest's entry file, relative to $dir, if it exists. */
    public static function entry(string $dir): ?string
    {
        $manifest = is_file($dir . '/manifest.json') ? json_decode((string) file_get_contents($dir . '/manifest.json'), true) : null;
        foreach (is_array($manifest) ? $manifest : [] as $chunk) {
            if (is_array($chunk) && ! empty($chunk['isEntry']) && isset($chunk['file']) && is_file($dir . '/' . $chunk['file'])) {
                return (string) $chunk['file'];
            }
        }

        return null;
    }
}
