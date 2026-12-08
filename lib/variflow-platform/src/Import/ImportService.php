<?php

namespace BisonDigital\Variflow\Platform\Import;

use BisonDigital\Variflow\Core\Import\Classification;
use BisonDigital\Variflow\Core\Variflow;

/**
 * Import (Phase 6a): reads a site's CSS and turns it into a reviewed draft token file.
 *
 * Writes nothing. The CP hands the JSON over for download; variflow:import writes it to a draft
 * file next to the token file, never over it. Nothing about an import is stored: each review
 * round trip posts the CSS and the decisions back. EE-independent, so it's unit-tested.
 */
final class ImportService
{
    public const MAX_BYTES = 1048576;

    public function __construct(
        private readonly Variflow $core,
        private readonly string $siteRoot,
    ) {
    }

    /**
     * A .css file under the site root, after resolving "..", symlinks and relative paths.
     *
     * @return array{path: string, relative: string, css: string}
     * @throws ImportRefused
     */
    public function readPath(string $path): array
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, "\0")) {
            throw new ImportRefused('Enter the path of a .css file inside the site folder.');
        }
        $root = realpath($this->siteRoot);
        if ($root === false) {
            throw new ImportRefused('The site folder can\'t be read.');
        }
        $candidate = str_starts_with($path, '/') ? $path : $root . '/' . $path;
        $real = realpath($candidate);
        if ($real === false || ! is_file($real)) {
            throw new ImportRefused(sprintf('%s doesn\'t exist.', $path));
        }
        if (! str_starts_with($real, rtrim($root, '/') . '/')) {
            throw new ImportRefused(sprintf('%s is outside the site folder (%s), so it can\'t be imported from here. Use variflow:import on the command line instead.', $path, $root));
        }
        if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'css') {
            throw new ImportRefused(sprintf('%s isn\'t a .css file.', self::relative($real, $root)));
        }
        $size = filesize($real);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new ImportRefused(sprintf('%s is larger than 1 MB. Import it with variflow:import instead.', self::relative($real, $root)));
        }
        $css = file_get_contents($real);
        if ($css === false) {
            throw new ImportRefused(sprintf('%s can\'t be read.', self::relative($real, $root)));
        }

        return ['path' => $real, 'relative' => self::relative($real, $root), 'css' => $this->check($css)];
    }

    /**
     * Pasted (or read) CSS, checked for size and content.
     *
     * @throws ImportRefused
     */
    public function check(string $css, bool $limitSize = true): string
    {
        if ($limitSize && strlen($css) > self::MAX_BYTES) {
            throw new ImportRefused('That CSS is larger than 1 MB. Import it with variflow:import instead.');
        }
        if (trim($css) === '') {
            throw new ImportRefused('There\'s no CSS to import.');
        }
        if (! str_contains($css, '--')) {
            throw new ImportRefused('That CSS has no custom properties (--name: value), so there\'s nothing to import.');
        }

        return $css;
    }

    public function review(string $css, Classification $decisions): ImportReview
    {
        $fresh = $this->core->importCss($css);

        return new ImportReview($this->core, $fresh, $fresh->apply($decisions));
    }

    /** Where variflow:import writes by default: next to the token file, "<basename>.import.json". */
    public static function defaultOutput(string $tokensFile): string
    {
        $base = basename($tokensFile);
        $base = str_ends_with(strtolower($base), '.json') ? substr($base, 0, -5) : $base;

        return dirname($tokensFile) . '/' . $base . '.import.json';
    }

    public static function relative(string $path, string $root): string
    {
        $root = rtrim($root, '/') . '/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }
}
