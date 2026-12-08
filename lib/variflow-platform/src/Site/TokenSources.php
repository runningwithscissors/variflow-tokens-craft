<?php

namespace BisonDigital\Variflow\Platform\Site;

use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Build\BuildService;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * What a site builds from, read together: the site token file, the base file (when configured)
 * and the assets file (1.4.0, when it exists). One hash covers all three, so a change to any of
 * them is a change; with no assets file the hash is the one earlier versions recorded.
 */
final class TokenSources
{
    public function __construct(
        public readonly ?string $site,
        public readonly ?string $base,
        public readonly ?string $assets,
    ) {
    }

    public static function read(FileStore $files, SiteConfig $site): self
    {
        return new self(
            $files->read($site->tokensFile),
            $site->baseTokensFile === null ? null : $files->read($site->baseTokensFile),
            $files->read($site->assetsFile()),
        );
    }

    /** From a build's source snapshot; null when it isn't one. */
    public static function fromSnapshot(?string $json): ?self
    {
        $decoded = $json === null ? null : json_decode($json, true);
        if (! is_array($decoded) || ! is_string($decoded['site'] ?? null)) {
            return null;
        }

        return new self($decoded['site'], is_string($decoded['base'] ?? null) ? $decoded['base'] : null, is_string($decoded['assets'] ?? null) ? $decoded['assets'] : null);
    }

    /** The snapshot a build keeps beside its CSS. "assets" only when there is an assets file. */
    public function snapshot(): string
    {
        $data = ['base' => $this->base, 'site' => $this->site];
        if ($this->assets !== null) {
            $data['assets'] = $this->assets;
        }

        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function hash(): string
    {
        return BuildService::fileHash($this->base, (string) $this->site, $this->assets);
    }

    /** @throws \BisonDigital\Variflow\Core\Exception\InvalidTokenFile */
    public function load(Variflow $core): TokenSet
    {
        return $core->load((string) $this->site, $this->base, $this->assets);
    }
}
