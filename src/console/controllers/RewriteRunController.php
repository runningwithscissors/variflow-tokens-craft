<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Changes\ChangeService;
use BisonDigital\Variflow\Platform\Changes\RewriteItem;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * Finish renames and deprecations the live build makes possible, rewriting content where asked:
 * what a publish does, for deploy scripts and recovery (EE's variflow:rewrite:run).
 *
 *   php craft variflow/rewrite-run [--site=<handle|id|all>] [--dry-run]
 */
class RewriteRunController extends SiteController
{
    /** @var bool Say what would run, without changing anything. */
    public $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'dryRun']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun']);
    }

    public function actionIndex(): int
    {
        $plugin = $this->plugin();
        $dry = (bool) $this->dryRun;
        $code = 0;
        foreach ($this->selectedSites(true) as $site) {
            $tag = '[' . $site->shortName . ']';
            $manifest = $plugin->builds->live($site)->manifest();
            if ($manifest === null) {
                $this->write($tag . ' No live build, so nothing can run.');
                continue;
            }
            $view = new ManifestView($manifest);
            try {
                $results = $plugin->changes->settle($site, $dry, $plugin->builds->store()->live($site->siteId)?->id);
            } catch (\Throwable $e) {
                $this->error($tag . ' ' . $e->getMessage());
                $code = BuildResult::EXIT_PROBLEM;
                continue;
            }
            if ($results === []) {
                $this->write($tag . ' Nothing queued or pending.');
                continue;
            }
            foreach ($results as ['item' => $item, 'action' => $action]) {
                $what = sprintf('#%d %s %s → %s', $item->id, $item->kind, $item->fromRef, $item->toRef === '' ? '(no replacement)' : $item->toRef);
                match ($action) {
                    'ran' => $this->write(sprintf('%s %s %s: %d reference%s in %d entr%s.', $tag, $dry ? 'Would rewrite' : 'Rewrote', $what, $item->referencesAffected, $item->referencesAffected === 1 ? '' : 's', $item->entriesAffected, $item->entriesAffected === 1 ? 'y' : 'ies')),
                    'done' => $this->write(sprintf('%s %s %s: the live build has the change.', $tag, $dry ? 'Would settle' : 'Settled', $what)),
                    'failed' => $this->error(sprintf('%s Failed %s: %s', $tag, $what, $item->note)),
                    default => $this->write(sprintf('%s Waiting %s%s: %s', $tag, $what, $item->status === RewriteItem::QUEUED ? ' (rewrite queued)' : '', ChangeService::waiting($item, $view))),
                };
            }
        }

        return $code;
    }
}
