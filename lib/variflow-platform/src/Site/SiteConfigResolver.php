<?php

namespace BisonDigital\Variflow\Platform\Site;

use BisonDigital\Variflow\Core\Compile\BuiltInMaps;
use BisonDigital\Variflow\Core\Model\Naming;

/**
 * Builds a SiteConfig from a CMS's config values. Settings have internal names ("tokens_file");
 * each CMS says what they're called in its config and passes its own defaults:
 * - EE (the defaults here): global keys are "variflow_<key>" in config.php; per-site overrides
 *   live in $config['variflow_sites'][<site short name>][<key>].
 * - Craft: config/variflow.php keys are camelCase ("tokensFile"), per-site overrides under
 *   "sites" by site handle, with the same camelCase keys.
 *
 * A few settings can also be set per site in the CP (variflow_settings). config.php always wins,
 * then the stored value, then the default. Paths, the prefix and the output folder are
 * config.php only: they differ between environments, and the database travels between them.
 */
final class SiteConfigResolver
{
    public const DEFAULTS = [
        'tokens_file' => 'system/user/config/tokens/site.tokens.json',
        'base_tokens_file' => null,
        'prefix' => 'vf',
        'output_dir' => 'themes/user/variflow-tokens',
        'output_url' => null,
        'contrast_strict' => false,
        'auto_build' => null,
        'maps' => [],
        'keep_builds' => 5,
        // 1.5.0: soften, off or none; null leaves it to the token file (motion › reducedMotion).
        'reduced_motion' => null,
        // Tailwind CSS v4: a .css path each build writes the theme to ("{site}" = the site's short
        // name), or null for none; "keep" adds tokens beside Tailwind's defaults, "replace" removes them.
        'tailwind_file' => null,
        'tailwind_defaults' => 'keep',
    ];

    /** The settings the CP may store (variflow_settings keys, without the "cp_" prefix). */
    public const CP_SETTINGS = ['auto_build', 'contrast_strict', 'keep_builds'];

    /** @var array<string, mixed> */
    private readonly array $defaults;

    /** @var \Closure(string): string */
    private readonly \Closure $globalKey;

    /** @var \Closure(string): string */
    private readonly \Closure $siteKey;

    /**
     * @param array<string, mixed>|null       $defaults  internal name => default (missing names fall back to DEFAULTS)
     * @param (callable(string): string)|null $globalKey internal name => its global config key (EE: "variflow_" . name)
     * @param (callable(string): string)|null $siteKey   internal name => its key inside one site's overrides (EE: the name)
     */
    public function __construct(?array $defaults = null, ?callable $globalKey = null, ?callable $siteKey = null)
    {
        $this->defaults = array_merge(self::DEFAULTS, $defaults ?? []);
        $this->globalKey = $globalKey === null ? static fn (string $key): string => 'variflow_' . $key : \Closure::fromCallable($globalKey);
        $this->siteKey = $siteKey === null ? static fn (string $key): string => $key : \Closure::fromCallable($siteKey);
    }

    /** What the CMS's config calls a setting (EE: "variflow_prefix"; Craft: "prefix"). */
    public function key(string $name): string
    {
        return ($this->globalKey)($name);
    }

    /**
     * @param array<string, mixed> $config   config items, e.g. ['variflow_prefix' => 'vf', 'variflow_sites' => [...]]
     * @param string               $sitePath the site root, which relative paths start from (EE: the folder that holds system/)
     * @param array<string, string> $stored   CP settings for this site (keys from CP_SETTINGS)
     * @param string|null          $webroot  where "/…" asset paths live, when it isn't $sitePath (Craft: @webroot)
     */
    public function resolve(array $config, int $siteId, string $shortName, string $sitePath, string $baseUrl, bool $devHost, array $stored = [], ?string $webroot = null): SiteConfig
    {
        $sites = $config[$this->key('sites')] ?? null;
        $perSite = is_array($sites[$shortName] ?? null) ? $sites[$shortName] : [];
        $sources = [];
        $get = function (string $key) use ($perSite, $config, $stored, &$sources) {
            if (array_key_exists(($this->siteKey)($key), $perSite)) {
                $sources[$key] = 'config';

                return $perSite[($this->siteKey)($key)];
            }
            if (array_key_exists($this->key($key), $config)) {
                $sources[$key] = 'config';

                return $config[$this->key($key)];
            }
            if (in_array($key, self::CP_SETTINGS, true) && isset($stored[$key]) && $stored[$key] !== '') {
                $sources[$key] = 'settings';

                return $stored[$key];
            }
            $sources[$key] = 'default';

            return $this->defaults[$key] ?? null;
        };
        $problems = [];

        $prefix = (string) $get('prefix');
        if (preg_match(Naming::PREFIX_PATTERN, $prefix) !== 1) {
            $problems[] = sprintf('%s "%s" must start with a lowercase letter and use only a-z, 0-9 and "-".', $this->key('prefix'), $prefix);
            $prefix = 'vf';
        }

        $outputSetting = trim((string) $get('output_dir'), '/') === '' ? (string) $this->defaults['output_dir'] : (string) $get('output_dir');
        $outputUrl = $get('output_url');
        if ($outputUrl === null) {
            if ($this->isAbsolute($outputSetting)) {
                $problems[] = sprintf('%s is an absolute path, so %s must say where it is served from.', $this->key('output_dir'), $this->key('output_url'));
                $outputUrl = '';
            } else {
                $outputUrl = rtrim($baseUrl, '/') . '/' . trim($outputSetting, '/');
            }
        }

        $base = $get('base_tokens_file');
        $maps = $get('maps');
        $keep = filter_var($get('keep_builds'), FILTER_VALIDATE_INT);
        if ($keep === false || $keep < 1) {
            $problems[] = sprintf('%s must be a whole number of at least 1.', $this->key('keep_builds'));
            $keep = (int) $this->defaults['keep_builds'];
        }
        $mapPaths = [];
        foreach (is_array($maps) ? array_values($maps) : [] as $map) {
            $map = trim((string) $map);
            if (self::isBuiltInName($map)) {
                $path = BuiltInMaps::path($map);
                if ($path === null) {
                    $problems[] = sprintf('%s: "%s" isn\'t a built-in map. Built-in maps: %s. Anything else must be a path to a .json map file.', $this->key('maps'), $map, implode(', ', BuiltInMaps::names()));
                    continue;
                }
                $mapPaths[] = $path;
                continue;
            }
            $mapPaths[] = $this->absolute($map, $sitePath);
        }
        $tokensFile = $this->absolute((string) $get('tokens_file'), $sitePath);
        $contrastStrict = self::bool($get('contrast_strict'));
        $autoBuild = $get('auto_build');
        $reducedMotion = $get('reduced_motion');
        // false (EE: $config['variflow_reduced_motion'] = false;) leaves it to the token file, as unset does.
        $reducedMotion = $reducedMotion === null || $reducedMotion === '' || $reducedMotion === false ? null : strtolower(trim((string) $reducedMotion));
        if ($reducedMotion !== null && ! in_array($reducedMotion, \BisonDigital\Variflow\Core\Motion\Motion::MODES, true)) {
            $problems[] = sprintf('%s must be "soften", "off" or "none" (or left out, so the token file decides); it is "%s".', $this->key('reduced_motion'), $reducedMotion);
            $reducedMotion = null;
        }

        $tailwindFile = $get('tailwind_file');
        $tailwindFile = $tailwindFile === null || $tailwindFile === '' || $tailwindFile === false ? null : trim((string) $tailwindFile);
        if ($tailwindFile !== null) {
            $tailwindFile = $this->absolute(str_replace('{site}', $shortName, $tailwindFile), $sitePath);
            if (! str_ends_with(strtolower($tailwindFile), '.css')) {
                $problems[] = sprintf('%s must be a path to a .css file; it is "%s".', $this->key('tailwind_file'), $tailwindFile);
                $tailwindFile = null;
            }
        }
        $tailwindDefaults = strtolower(trim((string) ($get('tailwind_defaults') ?? 'keep')));
        if (! in_array($tailwindDefaults, ['keep', 'replace'], true)) {
            $problems[] = sprintf('%s must be "keep" or "replace"; it is "%s".', $this->key('tailwind_defaults'), $tailwindDefaults);
            $tailwindDefaults = 'keep';
        }

        return new SiteConfig(
            $siteId,
            $shortName,
            $tokensFile,
            $base === null || $base === '' ? null : $this->absolute((string) $base, $sitePath),
            $prefix,
            $this->absolute($outputSetting, $sitePath) . '/' . $shortName,
            rtrim((string) $outputUrl, '/') . '/' . rawurlencode($shortName),
            $contrastStrict,
            $autoBuild === null ? $devHost : self::bool($autoBuild),
            $mapPaths,
            $problems,
            $keep,
            $sources,
            rtrim($webroot ?? $sitePath, '/'),
            $baseUrl,
            $reducedMotion,
            $tailwindFile,
            $tailwindDefaults === 'replace',
        );
    }

    /** "bootstrap-5.3": a name with no folder and no .json extension means a built-in map. */
    public static function isBuiltInName(string $map): bool
    {
        return $map !== '' && ! str_contains($map, '/') && ! str_contains($map, '\\') && ! str_ends_with(strtolower($map), '.json');
    }

    public static function bool(mixed $value): bool
    {
        return in_array(is_string($value) ? strtolower($value) : $value, [true, 1, '1', 'y', 'yes', 'true', 'on'], true);
    }

    private function absolute(string $path, string $root): string
    {
        return $this->isAbsolute($path) ? rtrim($path, '/') : rtrim($root, '/') . '/' . ltrim($path, '/');
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
