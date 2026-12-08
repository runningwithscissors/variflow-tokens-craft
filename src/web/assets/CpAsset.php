<?php

namespace BisonDigital\Variflow\Craft\web\assets;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * The Variflow Tokens CP pages' stylesheet and script: the EE add-on's own (copied into
 * resources/cp by tools/build.php, so both CMSs draw previews, diffs and scheme samples the same
 * way), plus a few rules that give EE's panels Craft's look.
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = dirname(__DIR__, 3) . '/resources/cp';
        $this->depends = [CraftCpAsset::class];
        $this->css = array_values(array_filter(['variflow-cp.css', 'craft-shim.css'], fn (string $f) => is_file($this->sourcePath . '/' . $f)));
        $this->js = is_file($this->sourcePath . '/variflow-cp.js') ? ['variflow-cp.js'] : [];
        parent::init();
    }
}
