<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Platform\Build\ReportFormatter;
use craft\helpers\Console;

/**
 * Republishes an earlier successful build, without recompiling. --list shows the build history.
 *
 *   php craft variflow/rollback [<build id>|previous] [--site=<handle|id>]
 *   php craft variflow/rollback --to=<build id|previous> [--site=<handle|id>]
 *   php craft variflow/rollback --list [--json]
 */
class RollbackController extends SiteController
{
    /** @var string|null Build ID, or "previous" for the newest earlier build that still has its files. */
    public $to;

    /** @var bool Show the build history instead. */
    public $list = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'to', 'list', 'json']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['t' => 'to', 'l' => 'list']);
    }

    /**
     * Republish an earlier build.
     *
     * @param string|null $build Build ID, or "previous" (the same as --to).
     */
    public function actionIndex(?string $build = null): int
    {
        $site = $this->selectedSites(false)[0];
        $builds = $this->plugin()->builds;

        if ($this->list) {
            $history = $builds->history($site, 50);
            if ($this->json) {
                $this->stdout(json_encode(array_map(fn ($b) => $b->toArray(), $history), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

                return 0;
            }
            if ($history === []) {
                $this->info("[{$site->shortName}] No builds yet.");

                return 0;
            }
            [$headers, $rows] = (new ReportFormatter())->historyTable($history);
            Console::table($headers, $rows);

            return 0;
        }

        $to = $build ?? $this->to;
        if ($to === null || $to === '' || $to === true) {
            $this->fail('Say which build: --to=<build id> or --to=previous. Use --list to see builds.');
        }

        return $this->finish([[$builds->rollback($site, $to === 'previous' ? 'previous' : (int) $to), $site]], false);
    }
}
