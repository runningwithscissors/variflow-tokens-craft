<?php

namespace BisonDigital\Variflow\Craft\jobs;

use BisonDigital\Variflow\Craft\Plugin;
use craft\queue\BaseJob;

/**
 * After a build publishes from the CP (EE's PublishHook): finish the site's renames and
 * deprecations the new build makes possible, rewriting content where asked. Console builds
 * settle at once instead, so deploy scripts don't need a queue runner.
 */
class SettleChanges extends BaseJob
{
    public int $siteId = 0;

    public ?int $buildId = null;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $this->setProgress($queue, 0.1, 'Settling token changes');
        $plugin->changes->settle($plugin->siteConfigs->forSite($this->siteId), false, $this->buildId);
        $this->setProgress($queue, 1);
    }

    protected function defaultDescription(): ?string
    {
        return 'Settling Variflow token changes';
    }
}
