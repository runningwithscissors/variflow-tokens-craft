<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Craft\jobs\UsageRebuild;
use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use Craft;
use craft\helpers\Queue;

/**
 * Rescans every Variflow field value (entries, Matrix nested entries and any element with the
 * field) and rebuilds the usage index, as EE's variflow:usage:rebuild.
 *
 *   php craft variflow/usage-rebuild [--site=<handle|id|all>] [--dry-run] [--queue]
 */
class UsageRebuildController extends SiteController
{
    /** @var bool Count without writing. */
    public $dryRun = false;

    /** @var bool Push a queue job per site instead of rebuilding now (big sites). */
    public $queue = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'dryRun', 'queue']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun']);
    }

    /** Rebuild the token usage index from field data. */
    public function actionIndex(): int
    {
        $code = 0;
        foreach ($this->selectedSites(true) as $site) {
            if ($this->queue) {
                $id = Queue::push(new UsageRebuild(['siteId' => $site->siteId]));
                $this->write(sprintf('[%s] Queued usage rebuild (job %s). Run php craft queue/run, or let the queue runner pick it up.', $site->shortName, (string) $id));
                continue;
            }
            try {
                $manifest = $this->plugin()->builds->live($site)->manifest();
                $resolves = $manifest === null ? null : (new ManifestView($manifest))->resolves(...);
                $result = $this->plugin()->usage->rebuild($site, (bool) $this->dryRun, $resolves);
            } catch (\Throwable $e) {
                Craft::error('Variflow usage rebuild: ' . $e->getMessage(), 'variflow');
                $this->error("[{$site->shortName}] " . $e->getMessage());
                $code = BuildResult::EXIT_PROBLEM;
                continue;
            }
            $this->write(sprintf('[%s] %s %d reference%s.', $site->shortName, $this->dryRun ? 'Would index' : 'Indexed', $result['rows'], $result['rows'] === 1 ? '' : 's'));
            foreach ($result['perSource'] as $source => $count) {
                $this->write(sprintf('  %s: %d', $source, $count));
            }
            foreach ($result['perField'] as $fieldId => $count) {
                $field = Craft::$app->getFields()->getFieldById((int) $fieldId);
                $this->write(sprintf('  field #%d%s: %d', $fieldId, $field === null ? '' : " ({$field->handle})", $count));
            }
            foreach ($result['unresolved'] as $ref => $count) {
                $this->write(sprintf('  Not in the live build: %s (%d use%s)', $ref, $count, $count === 1 ? '' : 's'));
            }
        }

        return $code;
    }
}
