<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

/**
 * Validates, diffs and compiles the token file, and publishes the CSS only when there are no
 * errors.
 *
 *   php craft variflow/build [--site=<handle|id|all>] [--force] [--dry-run] [--json] [-v]
 */
class BuildController extends SiteController
{
    /** @var bool Publish even when the output matches the live build. */
    public $force = false;

    /** @var bool Check only, as variflow/verify: validate and diff, write nothing. */
    public $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'force', 'dryRun', 'json', 'verbose']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['f' => 'force']);
    }

    /** Build and publish the token CSS. */
    public function actionIndex(): int
    {
        $builds = $this->plugin()->builds;
        $results = [];
        foreach ($this->selectedSites(true) as $site) {
            $results[] = [$this->dryRun ? $builds->verify($site) : $builds->build($site, 'cli', (bool) $this->force), $site];
        }

        return $this->finish($results, (bool) $this->json);
    }
}
