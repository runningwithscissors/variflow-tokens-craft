<?php

namespace BisonDigital\Variflow\Craft\jobs;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Changes\RewriteItem;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use craft\queue\BaseJob;

/**
 * A deprecate-with-swap or a remap too big to run in a CP request (Phase C5: about 45 ms a
 * reference through the element API; 2,000 took 93 s). The CP queues it above
 * RunChange::INLINE_LIMIT references; the queued-changes panel on Builds shows the result.
 */
class RunChange extends BaseJob
{
    /** References a CP request rewrites itself; more are queued. */
    public const INLINE_LIMIT = 200;

    public int $siteId = 0;

    /** "swap" (deprecate and swap) or "remap". */
    public string $kind = 'swap';

    public string $from = '';

    public string $to = '';

    public ?string $patchJson = null;

    public int $userId = 0;

    /** Remap: build from the file afterwards. */
    public bool $rebuild = false;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $site = $plugin->siteConfigs->forSite($this->siteId);
        $raw = $plugin->builds->live($site)->manifest();
        $live = $raw === null ? null : new ManifestView($raw);
        $service = $plugin->changes->service();
        $this->setProgress($queue, 0.05, 'Rewriting content');
        $this->kind === 'remap'
            ? $service->remap($this->siteId, $this->from, $this->to, $this->userId, $live)
            : $service->requestDeprecate($this->siteId, $this->from, $this->to, true, $this->patchJson, $this->userId, $live);
        if ($this->rebuild) {
            $this->setProgress($queue, 0.9, 'Building');
            $plugin->builds->build($site, 'cp');
        }
        $this->setProgress($queue, 1);
    }

    protected function defaultDescription(): ?string
    {
        return sprintf('Variflow: %s %s → %s', $this->kind === 'remap' ? 'remap' : 'deprecate and swap', $this->from, $this->to);
    }
}
