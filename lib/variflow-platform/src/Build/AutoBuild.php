<?php

namespace BisonDigital\Variflow\Platform\Build;

use BisonDigital\Variflow\Core\Usage\UsageProvider;
use BisonDigital\Variflow\Platform\Site\SettingsStore;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\TokenSources;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * The optional auto-build: on a CP request, rebuild when the token files changed.
 *
 * Cheap on every request: it compares the files' mtime and size with the last values seen and
 * only hashes them when those change. It builds only when the hash differs from the live build's.
 */
final class AutoBuild
{
    public const STAT_KEY = 'auto_build_stat';

    public function __construct(
        private readonly BuildService $builds,
        private readonly BuildStore $store,
        private readonly FileStore $files,
        private readonly SettingsStore $settings,
    ) {
    }

    public function run(SiteConfig $site, UsageProvider $usage): ?BuildResult
    {
        if (! $site->autoBuild || $site->problems !== []) {
            return null;
        }
        $stat = (string) json_encode([$this->files->stat($site->tokensFile), $site->baseTokensFile === null ? null : $this->files->stat($site->baseTokensFile), $this->files->stat($site->assetsFile())]);
        if ($this->settings->get($site->siteId, self::STAT_KEY) === $stat) {
            return null;
        }
        $this->settings->set($site->siteId, self::STAT_KEY, $stat);

        $sources = TokenSources::read($this->files, $site);
        if ($sources->site === null) {
            return null; // nothing to build yet; variflow:init or the CLI will say why
        }
        $hash = $sources->hash();
        if ($this->store->live($site->siteId)?->fileHash === $hash) {
            return null;
        }

        return $this->builds->build($site, $usage, 'auto');
    }
}
