<?php

namespace BisonDigital\Variflow\Platform\Build;

use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\TokenSources;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * The live build for the CP: its record, its manifest, and the token set it was built from
 * (loaded from the build's stored source.json through the core). The manifest has what list
 * pages need; the token set adds what only the source knows: alias targets by name, scheme
 * override references, dependents and line numbers. Each is read once.
 */
final class LiveSet
{
    private bool $loadedManifest = false;
    private bool $loadedSet = false;
    private ?BuildRecord $build = null;
    /** @var array<string, mixed>|null */
    private ?array $manifest = null;
    private ?TokenSet $set = null;

    public function __construct(
        private readonly Variflow $core,
        private readonly BuildStore $store,
        private readonly FileStore $files,
        private readonly SiteConfig $site,
    ) {
    }

    public function build(): ?BuildRecord
    {
        $this->loadManifest();

        return $this->build;
    }

    /** @return array<string, mixed>|null */
    public function manifest(): ?array
    {
        $this->loadManifest();

        return $this->manifest;
    }

    /** Null when there's no live build, its source file was pruned, or it no longer loads. */
    public function set(): ?TokenSet
    {
        if ($this->loadedSet) {
            return $this->set;
        }
        $this->loadedSet = true;
        $file = $this->build()?->sourceFile();
        $sources = TokenSources::fromSnapshot($file === null ? null : $this->files->read($this->site->path($file)));
        if ($sources === null) {
            return null;
        }
        try {
            $this->set = $sources->load($this->core);
        } catch (\Throwable) {
            $this->set = null;
        }

        return $this->set;
    }

    private function loadManifest(): void
    {
        if ($this->loadedManifest) {
            return;
        }
        $this->loadedManifest = true;
        $this->build = $this->store->live($this->site->siteId);
        $file = $this->build?->manifestFile;
        $json = $file === null ? null : $this->files->read($this->site->path($file));
        $manifest = $json === null ? null : json_decode($json, true);
        $this->manifest = is_array($manifest) ? $manifest : null;
    }
}
