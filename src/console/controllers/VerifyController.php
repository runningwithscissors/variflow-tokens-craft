<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use Craft;

/**
 * For deploy scripts: exit 0 when a build would publish, 1 on validation errors, 2 on config or
 * file problems. Writes nothing.
 *
 *   php craft variflow/verify [--site=<handle|id|all>] [--file=<draft.json>] [--json] [-v]
 */
class VerifyController extends SiteController
{
    /** @var string|null Check this file instead of the token file, e.g. a draft. It isn't used for anything else. */
    public $file;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'file', 'json', 'verbose']);
    }

    /** Check the token file without publishing. */
    public function actionIndex(): int
    {
        $builds = $this->plugin()->builds;
        $file = $this->file;
        if (is_string($file) && trim($file) !== '') {
            $site = $this->selectedSites(false)[0];
            $path = str_starts_with($file, '/') ? $file : (file_exists($file) ? (string) realpath($file) : Craft::getAlias('@root') . '/' . $file);
            if (! is_file($path)) {
                $this->error("Can't read {$file}.");

                return BuildResult::EXIT_PROBLEM;
            }

            return $this->finish([[$builds->verify(self::withFile($site, $path)), $site]], (bool) $this->json);
        }
        $results = [];
        foreach ($this->selectedSites(true) as $site) {
            $results[] = [$builds->verify($site), $site];
        }

        return $this->finish($results, (bool) $this->json);
    }

    /** The site's settings with another token file: verify only reads it. */
    public static function withFile(SiteConfig $site, string $path): SiteConfig
    {
        return new SiteConfig(
            $site->siteId,
            $site->shortName,
            $path,
            $site->baseTokensFile,
            $site->prefix,
            $site->outputDir,
            $site->outputUrl,
            $site->contrastStrict,
            $site->autoBuild,
            $site->maps,
            $site->problems,
            $site->keepBuilds,
            $site->sources,
            $site->webroot,
            $site->siteUrl,
        );
    }
}
