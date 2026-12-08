<?php

namespace BisonDigital\Variflow\Platform\Site;

/** Resolved settings for one site. Paths are absolute. */
final class SiteConfig
{
    /**
     * @param list<string> $maps     absolute paths of framework map files
     * @param list<string> $problems configuration problems; a site with problems can't build
     * @param array<string, string> $sources where each setting came from: "config", "settings" or "default"
     * @param string|null $webroot  the site's base path, absolute: where "/…" asset paths live (1.4.0)
     * @param string|null $siteUrl  the site's base URL, which "/…" asset paths are appended to (1.4.0)
     * @param string|null $reducedMotion soften, off or none: overrides the token file's reducedMotion (1.5.0); null = the file's
     * @param string|null $tailwindFile  where each build writes the Tailwind CSS v4 theme (TailwindTheme), absolute; null = not written
     * @param bool        $tailwindReplace the theme removes Tailwind's own values in the namespaces tokens fill
     */
    public function __construct(
        public readonly int $siteId,
        public readonly string $shortName,
        public readonly string $tokensFile,
        public readonly ?string $baseTokensFile,
        public readonly string $prefix,
        public readonly string $outputDir,
        public readonly string $outputUrl,
        public readonly bool $contrastStrict,
        public readonly bool $autoBuild,
        public readonly array $maps = [],
        public readonly array $problems = [],
        public readonly int $keepBuilds = 5,
        public readonly array $sources = [],
        public readonly ?string $webroot = null,
        public readonly ?string $siteUrl = null,
        public readonly ?string $reducedMotion = null,
        public readonly ?string $tailwindFile = null,
        public readonly bool $tailwindReplace = false,
    ) {
    }

    /**
     * The file an asset path names under the webroot (1.4.0), or null for an https:// URL or
     * when the webroot isn't known.
     */
    public function assetPath(string $value): ?string
    {
        if ($this->webroot === null || ! str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return null;
        }

        return rtrim($this->webroot, '/') . $value;
    }

    /** An asset's public URL (1.4.0): "/…" paths on the site URL; https:// URLs as they are. */
    public function assetUrl(string $value): string
    {
        if (! str_starts_with($value, '/') || $this->siteUrl === null || $this->siteUrl === '') {
            return $value;
        }

        return rtrim($this->siteUrl, '/') . $value;
    }

    /**
     * The assets file (1.4.0): beside the token file, named after it ("site.tokens.json" →
     * "site.assets.json", "tokens.json" → "tokens.assets.json"). The control panel's Assets page
     * writes it; builds lay it over the token files. It needn't exist.
     */
    public function assetsFile(): string
    {
        $name = basename($this->tokensFile);
        $stem = preg_replace('/(\.tokens)?\.json$/i', '', $name) ?? $name;

        return dirname($this->tokensFile) . '/' . ($stem === '' ? 'tokens' : $stem) . '.assets.json';
    }

    public function path(string $file): string
    {
        return $this->outputDir . '/' . $file;
    }

    /** True when config.php sets $key, so the CP shows it locked. */
    public function fromConfig(string $key): bool
    {
        return ($this->sources[$key] ?? 'default') === 'config';
    }

    public function url(string $file): string
    {
        return $this->outputUrl . '/' . $file;
    }
}
