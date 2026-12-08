<?php

namespace BisonDigital\Variflow\Platform\Build;

use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Platform\Assets\InlineSvg;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * The live build for one site, read once per request: what the template tags output.
 * Reads files only; never recompiles, never checks the licence, never throws.
 */
final class LiveBuild
{
    private bool $loaded = false;
    private ?BuildRecord $build = null;
    /** @var array<string, mixed>|null */
    private ?array $manifest = null;
    /** @var array<string, array<string, mixed>> */
    private array $tokens = [];
    /** @var array<string, string|null> SVG files read for inline output, by real path, once per request (1.3.0) */
    private array $inline = [];

    public function __construct(
        private readonly BuildStore $store,
        private readonly FileStore $files,
        private readonly SiteConfig $site,
    ) {
    }

    public function build(): ?BuildRecord
    {
        $this->load();

        return $this->build;
    }

    public function cssUrl(): ?string
    {
        $build = $this->build();

        return $build?->cssFile === null ? null : $this->site->url($build->cssFile);
    }

    public function css(): ?string
    {
        $build = $this->build();

        return $build?->cssFile === null ? null : $this->files->read($this->site->path($build->cssFile));
    }

    /**
     * The layout stylesheet's URL (1.3.0): null when there's no live build or its token file has
     * no grid (so no layout stylesheet).
     */
    public function layoutUrl(): ?string
    {
        $file = $this->layoutFile();

        return $file === null ? null : $this->site->url($file);
    }

    public function layoutCss(): ?string
    {
        $file = $this->layoutFile();

        return $file === null ? null : $this->files->read($this->site->path($file));
    }

    private function layoutFile(): ?string
    {
        $this->load();

        return is_array($this->manifest['grid'] ?? null) ? $this->build?->layoutFile() : null;
    }

    /**
     * The motion stylesheet's URL (1.5.0): null when there's no live build or its token file has
     * no motion presets.
     */
    public function motionUrl(): ?string
    {
        $file = $this->motionFile(false);

        return $file === null ? null : $this->site->url($file);
    }

    public function motionCss(): ?string
    {
        $file = $this->motionFile(false);

        return $file === null ? null : $this->files->read($this->site->path($file));
    }

    /** The motion script's URL (1.5.0), beside the stylesheet. */
    public function motionScriptUrl(): ?string
    {
        $file = $this->motionFile(true);

        return $file === null ? null : $this->site->url($file);
    }

    public function motionScript(): ?string
    {
        $file = $this->motionFile(true);

        return $file === null ? null : $this->files->read($this->site->path($file));
    }

    /**
     * What {exp:variflow:motion_css} and variflowMotionCss() output (1.5.0): a <link> to the
     * motion stylesheet and a deferred <script> for the reveal script, or with $inline both in
     * the page (the script then waits for the DOM itself). "" with $reason set when the live
     * build has no motion presets.
     */
    public function motionHtml(bool $inline, ?string &$reason = null, string $tag = '{exp:variflow:motion_css}'): string
    {
        $reason = null;
        $none = sprintf('no motion stylesheet in the live build (no build yet, or the token file has no motion presets), so %s output nothing.', $tag);
        if ($inline) {
            $css = $this->motionCss();
            $js = $this->motionScript();
            if ($css === null || $js === null) {
                $reason = $none;

                return '';
            }

            return '<style>' . str_ireplace('</style', '<\/style', $css) . '</style>' . "\n" . '<script>' . str_ireplace('</script', '<\/script', $js) . '</script>';
        }
        $css = $this->motionUrl();
        $js = $this->motionScriptUrl();
        if ($css === null || $js === null) {
            $reason = $none;

            return '';
        }

        return '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES) . '">' . "\n" . '<script src="' . htmlspecialchars($js, ENT_QUOTES) . '" defer></script>';
    }

    private function motionFile(bool $script): ?string
    {
        $this->load();
        if (! is_array($this->manifest['motion']['presets'] ?? null) || $this->manifest['motion']['presets'] === []) {
            return null;
        }

        return $script ? $this->build?->motionScriptFile() : $this->build?->motionFile();
    }

    /** @return array<string, mixed>|null */
    public function manifest(): ?array
    {
        $this->load();

        return $this->manifest;
    }

    /**
     * {exp:variflow:value}: var(--…) by default; with $raw, the resolved value for $scheme
     * (or what :root shows). Follows renames. Null when the name is unknown.
     *
     * @param string|null $part a typography part, kebab-case ("font-size")
     */
    public function value(string $name, ?string $part = null, bool $raw = false, ?string $scheme = null): ?string
    {
        $this->load();
        if ($this->manifest === null) {
            return null;
        }
        $name = $this->follow($name);
        $token = $this->tokens[$name] ?? null;
        if ($token === null) {
            return null;
        }
        $camel = $part === null ? null : lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $part))));

        if (! $raw) {
            if ($token['type'] === 'typography') {
                if ($camel === null || ! isset(Naming::TYPOGRAPHY_SUFFIXES[$camel])) {
                    return null;
                }

                return 'var(' . Naming::typographyVar($token['cssName'], $camel) . ')';
            }

            return 'var(' . $token['cssName'] . ')';
        }

        $values = $token['values'];
        $value = $scheme === null ? ($values['root'] ?? null) : ($values['schemes'][$scheme] ?? null);
        if (is_array($value)) {
            $value = $camel === null ? null : ($value[$camel] ?? null);
        }

        return is_string($value) ? $value : null;
    }

    /**
     * An asset from the live build (1.4.0), with the file for $scheme (null: the default scheme's,
     * as :root has it; a scheme that doesn't swap it: the asset's own). Null when the build has
     * no asset by that name.
     *
     * @return array{name: string, value: string, url: string, path: ?string, alt: ?string, label: string, cssName: string, description: ?string}|null
     */
    public function asset(string $name, ?string $scheme = null): ?array
    {
        $this->load();
        $asset = $this->manifest['assets'][$name] ?? null;
        if (! is_array($asset)) {
            return null;
        }
        $value = $scheme === null ? ($asset['root'] ?? $asset['value'] ?? null) : ($asset['schemes'][$scheme] ?? $asset['value'] ?? null);
        if (! is_string($value) || $value === '') {
            return null;
        }

        return [
            'name' => $name,
            'value' => $value,
            'url' => $this->site->assetUrl($value),
            'path' => $this->site->assetPath($value),
            'alt' => is_string($asset['alt'] ?? null) ? $asset['alt'] : null,
            'label' => (string) ($asset['label'] ?? $name),
            'cssName' => (string) ($asset['cssName'] ?? ''),
            'description' => is_string($asset['description'] ?? null) ? $asset['description'] : null,
        ];
    }

    /** True when the live build has a scheme by this name. */
    public function hasScheme(string $scheme): bool
    {
        $this->load();
        foreach ($this->manifest['schemes'] ?? [] as $s) {
            if (($s['name'] ?? null) === $scheme) {
                return true;
            }
        }

        return false;
    }

    /**
     * An asset's SVG markup for inline output (1.4.0), or null with $reason set. Only .svg files
     * under the webroot; the file is read once per request.
     *
     * @param array<string, mixed> $asset as asset() returns it
     */
    public function inlineSvg(array $asset, string $class = '', ?string &$reason = null): ?string
    {
        $reason = null;
        $path = $asset['path'] ?? null;
        if (! is_string($path)) {
            $reason = 'only a site path ("/…") can be inlined, not a URL';

            return null;
        }
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'svg') {
            $reason = 'only .svg files can be inlined';

            return null;
        }
        $root = $this->site->webroot === null ? false : realpath($this->site->webroot);
        $real = realpath($path);
        if ($root === false || $real === false || ! str_starts_with($real, rtrim($root, '/') . '/')) {
            $reason = sprintf('there\'s no file at %s under the webroot', $path);

            return null;
        }
        if (! array_key_exists($real, $this->inline)) {
            $this->inline[$real] = $this->files->read($real);
        }
        $svg = $this->inline[$real];
        if ($svg === null) {
            $reason = sprintf('can\'t read %s', $path);

            return null;
        }
        $renderer = new InlineSvg();
        $out = $renderer->render($svg, $asset['alt'] ?? null, $class);
        if ($out === null) {
            $reason = sprintf('%s was refused: %s', $asset['value'] ?? $path, $renderer->refusal);
        }

        return $out;
    }

    private function follow(string $name): string
    {
        $renames = $this->manifest['renames'] ?? [];
        for ($hops = 0; $hops < 20 && ! isset($this->tokens[$name]) && isset($renames[$name]); $hops++) {
            $name = $renames[$name];
        }

        return $name;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        try {
            $this->build = $this->store->live($this->site->siteId);
            if ($this->build?->manifestFile === null) {
                return;
            }
            $json = $this->files->read($this->site->path($this->build->manifestFile));
            $manifest = $json === null ? null : json_decode($json, true);
            if (is_array($manifest)) {
                $this->manifest = $manifest;
                foreach ($manifest['tokens'] ?? [] as $token) {
                    $this->tokens[$token['name']] = $token;
                }
            }
        } catch (\Throwable) {
            // Front-end output must never break: behave as if there's no live build.
            $this->build = null;
            $this->manifest = null;
        }
    }
}
