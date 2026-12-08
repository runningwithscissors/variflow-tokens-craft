<?php

namespace BisonDigital\Variflow\Platform\Assets;

use BisonDigital\Variflow\Core\Exception\InvalidTokenFile;
use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * The Assets page's model (1.4.0): what the site's assets are and where each comes from, and
 * the writes to the assets file (SiteConfig::assetsFile()). The token files are only ever read:
 * an asset the token file declares can be replaced (the assets file's entry wins) and the
 * replacement undone, but only the token file can drop it.
 *
 * Rows carry a source: "file" (the token file's), "page" (added on the Assets page) or
 * "replaced" (the token file's, replaced on the Assets page).
 */
final class AssetLibrary
{
    public const SOURCE_FILE = 'file';
    public const SOURCE_PAGE = 'page';
    public const SOURCE_REPLACED = 'replaced';

    private const DESCRIPTION = 'Written by the Variflow control panel (Tokens > Assets). Add and change assets there; builds lay this file over the token file. Commit it with the token file.';

    public function __construct(private readonly FileStore $files, private readonly Variflow $core)
    {
    }

    /**
     * Every asset, in build order, with each scheme's file.
     *
     * @return array{rows: list<array<string, mixed>>, schemes: array<string, string>, problem: ?string}
     *   schemes: name => label, in the token file's order. problem: why the token file couldn't be read.
     */
    public function overview(SiteConfig $site): array
    {
        $own = $this->ownSet($site);
        $layer = $this->readLayer($site);
        if ($own['set'] === null) {
            return ['rows' => [], 'schemes' => [], 'problem' => $own['problem']];
        }
        $set = $own['set'];
        $schemes = [];
        foreach ($set->schemes as $name => $scheme) {
            $schemes[$name] = $scheme->label;
        }

        $rows = [];
        foreach ($set->assets as $name => $asset) {
            $rows[$name] = $this->row($name, $asset->value, $asset->label, $asset->alt, $asset->description, self::SOURCE_FILE);
            foreach ($set->schemes as $schemeName => $scheme) {
                $swap = $scheme->asset($name);
                if ($swap !== null) {
                    $rows[$name]['swaps'][$schemeName] = ['value' => $swap->value, 'from' => self::SOURCE_FILE];
                }
            }
        }
        foreach ($layer['assets'] as $name => $entry) {
            $source = isset($rows[$name]) ? self::SOURCE_REPLACED : self::SOURCE_PAGE;
            $swaps = $rows[$name]['swaps'] ?? [];
            $rows[$name] = $this->row($name, $entry['value'], $entry['label'], $entry['alt'], $entry['description'], $source);
            $rows[$name]['swaps'] = $swaps;
            if ($source === self::SOURCE_REPLACED) {
                $rows[$name]['tokenFileValue'] = $set->asset($name)?->value;
            }
        }
        foreach ($layer['swaps'] as $schemeName => $swaps) {
            if (! isset($schemes[$schemeName])) {
                continue;
            }
            foreach ($swaps as $name => $value) {
                if (isset($rows[$name])) {
                    $rows[$name]['swaps'][$schemeName] = ['value' => $value, 'from' => self::SOURCE_PAGE];
                }
            }
        }

        return ['rows' => array_values($rows), 'schemes' => $schemes, 'problem' => null];
    }

    /** @return array<string, mixed>|null one row of overview() */
    public function find(SiteConfig $site, string $name): ?array
    {
        foreach ($this->overview($site)['rows'] as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Adds or changes an asset in the assets file. $was is the name being edited (null to add):
     * an asset added here can be renamed; a token file's keeps its name. $swaps is scheme =>
     * file ("" for none); a scheme the token file already swaps keeps the token file's file
     * unless a different one is given.
     *
     * @param array<string, string> $swaps
     * @return string|null the assets file as it was before (null: there wasn't one), for restore()
     *
     * @throws AssetRefused with a message for the editor
     */
    public function save(SiteConfig $site, ?string $was, string $name, string $value, string $label, ?string $alt, string $description, array $swaps): ?string
    {
        $name = trim($name);
        $value = trim($value);
        $own = $this->ownSet($site);
        if ($own['set'] === null) {
            throw new AssetRefused((string) $own['problem']);
        }
        $set = $own['set'];
        $layer = $this->readLayer($site);
        $inFile = $set->asset($was ?? $name) !== null;

        if ($was !== null && $was !== $name && $set->asset($was) !== null) {
            throw new AssetRefused(sprintf('"%s" comes from the token file, so it keeps its name.', $was));
        }
        if ($was !== null && ! $inFile && ! isset($layer['assets'][$was])) {
            throw new AssetRefused(sprintf('There\'s no asset called "%s" any more. Reload the page.', $was));
        }
        if (! Asset::isValidName($name)) {
            throw new AssetRefused(sprintf('"%s" can\'t be an asset name. Use lowercase letters, numbers and hyphens, starting with a letter (hero-image).', $name));
        }
        if (($was === null || $was !== $name) && ($set->asset($name) !== null || isset($layer['assets'][$name]))) {
            throw new AssetRefused(sprintf('There\'s already an asset called "%s". Pick another name, or edit that one.', $name));
        }
        $this->checkFile($site, $value, 'The file');

        $tokenSwaps = [];
        foreach ($set->schemes as $schemeName => $scheme) {
            $tokenSwaps[$schemeName] = $scheme->asset($was ?? $name)?->value;
        }
        $newSwaps = [];
        foreach ($swaps as $schemeName => $swap) {
            $swap = trim($swap);
            if (! array_key_exists($schemeName, $tokenSwaps)) {
                throw new AssetRefused(sprintf('There\'s no scheme called "%s".', $schemeName));
            }
            if ($swap === '' || $swap === $tokenSwaps[$schemeName]) {
                continue;
            }
            $this->checkFile($site, $swap, sprintf('The %s file', $set->schemes[$schemeName]->label));
            $newSwaps[$schemeName] = $swap;
        }

        $entry = ['value' => $value];
        if (trim($label) !== '') {
            $entry['label'] = trim($label);
        }
        if ($alt !== null) {
            $entry['alt'] = trim($alt);
        }
        if (trim($description) !== '') {
            $entry['description'] = trim($description);
        }

        // Renaming moves the entry and its swaps; editing keeps the entry's place.
        $assets = [];
        foreach ($layer['assets'] as $existing => $old) {
            $assets[$existing === $was ? $name : $existing] = $existing === $was ? $entry : $old;
        }
        $assets[$name] = $entry;
        $schemeSwaps = [];
        foreach ($layer['swaps'] as $schemeName => $list) {
            unset($list[$was ?? $name], $list[$name]);
            $schemeSwaps[$schemeName] = $list;
        }
        foreach ($newSwaps as $schemeName => $swap) {
            $schemeSwaps[$schemeName][$name] = $swap;
        }

        return $this->write($site, $assets, $schemeSwaps);
    }

    /**
     * Removes an asset added on the Assets page, or undoes the replacement of a token file's
     * (which comes back as the token file has it).
     *
     * @return string|null the assets file as it was before, for restore()
     *
     * @throws AssetRefused
     */
    public function remove(SiteConfig $site, string $name): ?string
    {
        $layer = $this->readLayer($site);
        $inLayer = isset($layer['assets'][$name]);
        $swapped = false;
        foreach ($layer['swaps'] as $list) {
            $swapped = $swapped || isset($list[$name]);
        }
        if (! $inLayer && ! $swapped) {
            $row = $this->find($site, $name);
            throw new AssetRefused($row === null
                ? sprintf('There\'s no asset called "%s" any more. Reload the page.', $name)
                : sprintf('"%s" is declared in the token file, so it can only be removed there.', $name));
        }
        unset($layer['assets'][$name]);
        foreach ($layer['swaps'] as $schemeName => $list) {
            unset($layer['swaps'][$schemeName][$name]);
        }

        return $this->write($site, $layer['assets'], $layer['swaps']);
    }

    /** Puts the assets file back as save() or remove() found it (null: delete it). */
    public function restore(SiteConfig $site, ?string $previous): void
    {
        if ($previous === null) {
            $this->files->delete($site->assetsFile());
        } else {
            $this->files->replace($site->assetsFile(), $previous);
        }
    }

    /**
     * A file's path from the site root ("/images/uploads/hero.jpg") for an absolute path, or
     * null when it isn't under the webroot.
     */
    public static function sitePath(SiteConfig $site, string $absolute): ?string
    {
        if ($site->webroot === null) {
            return null;
        }
        $root = realpath($site->webroot) ?: rtrim($site->webroot, '/');
        $file = realpath($absolute) ?: $absolute;
        if (! str_starts_with($file, rtrim($root, '/') . '/')) {
            return null;
        }

        return '/' . ltrim(substr($file, strlen(rtrim($root, '/'))), '/');
    }

    /** "hero-bison" from "Hero Bison (2).JPG". */
    public static function suggestName(string $filename): string
    {
        $stem = strtolower((string) pathinfo($filename, PATHINFO_FILENAME));
        $parts = array_values(array_filter(explode('-', (string) preg_replace('/[^a-z0-9]+/', '-', $stem))));
        // Leading parts with digits are numbering ("3a-", "2024-"), not the name.
        while ($parts !== [] && preg_match('/\d/', $parts[0]) === 1) {
            array_shift($parts);
        }

        return $parts === [] ? 'image' : implode('-', $parts);
    }

    // -- internals -----------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function row(string $name, mixed $value, ?string $label, ?string $alt, ?string $description, string $source): array
    {
        return [
            'name' => $name,
            'value' => is_string($value) ? $value : '',
            'label' => $label,
            'displayLabel' => $label ?? \BisonDigital\Variflow\Core\Model\Naming::label($name),
            'alt' => $alt,
            'description' => $description,
            'source' => $source,
            'swaps' => [],
        ];
    }

    /** @throws AssetRefused */
    private function checkFile(SiteConfig $site, string $value, string $what): void
    {
        if ($value === '') {
            throw new AssetRefused($what . ' is missing. Upload or choose one.');
        }
        if (! Asset::isValidValue($value)) {
            throw new AssetRefused(sprintf('%s must be a path from the site root (/images/hero.jpg) or an https:// address, without spaces or quotes. "%s" isn\'t.', $what, $value));
        }
        $path = $site->assetPath($value);
        if ($path !== null && ! $this->files->exists($path)) {
            throw new AssetRefused(sprintf('%s, %s, isn\'t on the server (looked for %s).', $what, $value, $path));
        }
    }

    /**
     * The token files' own set: what the site declares without the assets file.
     *
     * @return array{set: ?TokenSet, problem: ?string}
     */
    private function ownSet(SiteConfig $site): array
    {
        $json = $this->files->read($site->tokensFile);
        if ($json === null) {
            return ['set' => null, 'problem' => sprintf('The token file %s can\'t be read.', basename($site->tokensFile))];
        }
        $base = $site->baseTokensFile === null ? null : $this->files->read($site->baseTokensFile);
        try {
            return ['set' => $this->core->load($json, $base), 'problem' => null];
        } catch (InvalidTokenFile $e) {
            return ['set' => null, 'problem' => sprintf('The token file %s doesn\'t load: %s', basename($site->tokensFile), $e->getMessage())];
        }
    }

    /**
     * The assets file as plain data. An unreadable or malformed file reads as empty: the page
     * then shows what the token file has, and the next save writes a good file.
     *
     * @return array{assets: array<string, array{value: string, label: ?string, alt: ?string, description: ?string}>, swaps: array<string, array<string, string>>}
     */
    private function readLayer(SiteConfig $site): array
    {
        $out = ['assets' => [], 'swaps' => []];
        $json = $this->files->read($site->assetsFile());
        $data = $json === null ? null : json_decode($json, true);
        $root = is_array($data) ? ($data['$extensions']['variflow'] ?? null) : null;
        if (! is_array($root)) {
            return $out;
        }
        foreach ((array) ($root['assets'] ?? []) as $name => $entry) {
            if (is_string($entry)) {
                $entry = ['value' => $entry];
            }
            if (! is_array($entry) || ! is_string($entry['value'] ?? null)) {
                continue;
            }
            $out['assets'][(string) $name] = [
                'value' => $entry['value'],
                'label' => is_string($entry['label'] ?? null) ? $entry['label'] : null,
                'alt' => is_string($entry['alt'] ?? null) ? $entry['alt'] : null,
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : null,
            ];
        }
        foreach ((array) ($root['schemes'] ?? []) as $scheme => $block) {
            foreach ((array) (is_array($block) ? ($block['assets'] ?? []) : []) as $name => $value) {
                if (is_string($value)) {
                    $out['swaps'][(string) $scheme][(string) $name] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $assets
     * @param array<string, array<string, string>> $swaps
     */
    private function write(SiteConfig $site, array $assets, array $swaps): ?string
    {
        $previous = $this->files->read($site->assetsFile());
        if ($assets === [] && array_filter($swaps) === []) {
            // Nothing left: no file, so the site builds exactly as from the token file alone.
            $this->files->delete($site->assetsFile());

            return $previous;
        }
        $variflow = ['assets' => (object) array_map(fn (array $e) => array_filter($e, fn ($v) => $v !== null), $assets)];
        $schemes = [];
        foreach ($swaps as $scheme => $list) {
            if ($list !== []) {
                $schemes[$scheme] = ['assets' => $list];
            }
        }
        if ($schemes !== []) {
            $variflow['schemes'] = $schemes;
        }
        $json = json_encode(['$description' => self::DESCRIPTION, '$extensions' => ['variflow' => $variflow]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->files->replace($site->assetsFile(), (string) $json . "\n");

        return $previous;
    }
}
