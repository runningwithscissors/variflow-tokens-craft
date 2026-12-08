<?php

namespace BisonDigital\Variflow\Craft\config;

use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\SiteConfigResolver;

/**
 * Turns config/variflow.php into a platform SiteConfig for one Craft site. No Craft calls: the
 * caller passes Craft's alias and environment parsing in as $parse, so this can be tested alone.
 *
 * - Keys are camelCase (tokensFile); per-site overrides are under "sites" by site handle.
 * - Every string may be an environment variable or start with an alias, as Craft's own settings.
 * - "@web" means the web root on each site's own domain (the scheme and host of its base URL),
 *   so outputUrl works per site and from the console, where Craft can't tell which site @web is.
 *   Sites in a subfolder of one domain ("/de/") share the web root. A Craft install served from
 *   a subfolder sets outputUrl in full.
 * - Assets (C6): "a path from the site root" is a path from @webroot, and its URL is the same
 *   web root on the site's domain (the origin, as "@web" above), not the site's base URL: the
 *   "de" site at https://example.com/de/ serves /images/logo.svg from
 *   https://example.com/images/logo.svg, where the file is.
 */
final class SiteSettings
{
    /** Defaults before aliases are resolved. */
    public const DEFAULTS = [
        'tokens_file' => '@config/tokens/site.tokens.json',
        'output_dir' => '@webroot/variflow-tokens',
        'output_url' => '@web/variflow-tokens',
    ];

    /** @var \Closure(string): string */
    private readonly \Closure $parse;

    /**
     * @param callable(string): string $parse Craft's App::parseEnv(): environment variables and aliases
     */
    public function __construct(callable $parse)
    {
        $this->parse = \Closure::fromCallable($parse);
    }

    /** tokens_file → tokensFile */
    public static function key(string $name): string
    {
        return lcfirst(str_replace('_', '', ucwords($name, '_')));
    }

    public function resolver(string $siteUrl): SiteConfigResolver
    {
        $defaults = [];
        foreach (self::DEFAULTS as $name => $value) {
            $defaults[$name] = $this->value($value, $siteUrl);
        }

        return new SiteConfigResolver($defaults, [self::class, 'key'], [self::class, 'key']);
    }

    /**
     * @param array<string, mixed>  $config   Settings::configured()
     * @param array<string, string> $stored   CP settings for the site (none until C3)
     */
    public function resolve(array $config, int $siteId, string $handle, string $siteUrl, string $root, string $webroot, bool $devMode, array $stored = []): SiteConfig
    {
        return $this->resolver($siteUrl)->resolve($this->values($config, $siteUrl), $siteId, $handle, $root, self::origin($siteUrl), $devMode, $stored, $webroot);
    }

    /**
     * Every string resolved, at any depth.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private function values(array $config, string $siteUrl): array
    {
        foreach ($config as $key => $value) {
            $config[$key] = match (true) {
                is_array($value) => $this->values($value, $siteUrl),
                is_string($value) => $this->value($value, $siteUrl),
                default => $value,
            };
        }

        return $config;
    }

    private function value(string $value, string $siteUrl): string
    {
        if ($value === '@web' || str_starts_with($value, '@web/')) {
            return self::origin($siteUrl) . substr($value, 4);
        }
        $parsed = ($this->parse)($value);

        return is_string($parsed) ? $parsed : $value;
    }

    /** "https://example.com/de/" → "https://example.com"; a URL without a host stays as given. */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return rtrim($url, '/');
        }

        return (isset($parts['scheme']) ? $parts['scheme'] . ':' : '') . '//' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
