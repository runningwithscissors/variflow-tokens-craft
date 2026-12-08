<?php

namespace BisonDigital\Variflow\Craft\jobs;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use craft\queue\BaseJob;

/** variflow/usage-rebuild --queue: one site's usage rebuild, for sites too big to do it in one console run. */
class UsageRebuild extends BaseJob
{
    public int $siteId = 0;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $site = $plugin->siteConfigs->forSite($this->siteId);
        $this->setProgress($queue, 0.05, 'Reading content');
        $manifest = $plugin->builds->live($site)->manifest();
        $result = $plugin->usage->rebuild($site, false, $manifest === null ? null : (new ManifestView($manifest))->resolves(...));
        $this->setProgress($queue, 1, sprintf('Indexed %d references', $result['rows']));
    }

    protected function defaultDescription(): ?string
    {
        return 'Rebuilding the Variflow usage index';
    }
}
