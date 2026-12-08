<?php

namespace BisonDigital\Variflow\Craft\assets;

use BisonDigital\Variflow\Core\Model\Asset;

/**
 * Which templates name which asset (C6), for Tokens › Assets, as the EE add-on's TemplateUsage:
 * a variflowAsset('<name>') or craft.variflow.asset('<name>') call (also namedAsset()), or the
 * asset's CSS variable. A plain text search, so it can't see a name built at run time; the page
 * says "templates that name it", not "every use". No Craft calls, so it can be tested alone.
 */
final class TemplateUsage
{
    /** Template files read; anything else (images, fonts) is skipped. */
    private const EXTENSIONS = '/\.(twig|html|htm|css|js|xml|txt|json|svg)$/i';

    /** Files over this are skipped (a bundled script, not a template). */
    private const MAX_BYTES = 1048576;

    /**
     * @param list<string>          $names     asset names
     * @param array<string, string> $templates label ("_layouts/base") => template source
     * @return array<string, list<string>> asset name => labels of the templates that name it
     */
    public static function scan(array $names, string $prefix, array $templates): array
    {
        $out = array_fill_keys($names, []);
        foreach ($names as $name) {
            $quoted = preg_quote($name, '/');
            // variflowAsset('logo' …), craft.variflow.asset("logo" …), craft.variflow.namedAsset('asset:logo')
            $call = '/(?:\bvariflowAsset|\bcraft\.variflow\.(?:asset|namedAsset))\(\s*(["\'])(?:asset:)?' . $quoted . '\1/';
            $css = '/' . preg_quote(Asset::cssName($name, $prefix), '/') . '(?![\w-])/';
            foreach ($templates as $label => $source) {
                if (preg_match($call, $source) === 1 || preg_match($css, $source) === 1) {
                    $out[$name][] = (string) $label;
                }
            }
        }

        return $out;
    }

    /**
     * Every template file under a templates folder (Craft's site templates, @templates), labelled
     * as Twig names it: "_layouts/base" for _layouts/base.twig, "blog/index" for blog/index.html.
     * Sorted by label.
     *
     * @return array<string, string>
     */
    public static function templates(string $root): array
    {
        $root = rtrim($root, '/');
        if ($root === '' || ! is_dir($root)) {
            return [];
        }
        $templates = [];
        try {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file->isFile() || preg_match(self::EXTENSIONS, $file->getFilename()) !== 1 || $file->getSize() > self::MAX_BYTES) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                $label = (string) preg_replace('/\.(twig|html)$/i', '', $relative);
                $source = @file_get_contents($file->getPathname());
                if (is_string($source)) {
                    $templates[$label] = $source;
                }
            }
        } catch (\Throwable) {
            // The scan is a hint; never the thing that breaks the page.
        }
        ksort($templates, SORT_STRING);

        return $templates;
    }

    /** The Twig call for an asset, for Copy tag: the URL for an SVG, an <img> for anything else (as EE's tag). */
    public static function tag(string $name, string $value): string
    {
        $svg = str_ends_with(strtolower((string) parse_url($value, PHP_URL_PATH)), '.svg');

        return $svg ? sprintf("{{ variflowAsset('%s') }}", $name) : sprintf("{{ variflowAsset('%s', {as: 'img'}) }}", $name);
    }
}
