<?php

namespace BisonDigital\Variflow\Platform\Assets;

use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Validate\Issue;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * Assets (1.4.0): every "/…" file the token file names, and each scheme's swap, must exist under
 * the site's webroot. Core can't check this (it has no webroot), so verify and build add these
 * issues to core's report. https:// URLs are never fetched. Values core already rejects are
 * skipped here, so each problem is reported once.
 */
final class AssetFileCheck
{
    public function __construct(private readonly FileStore $files)
    {
    }

    /** @return list<Issue> */
    public function check(TokenSet $set, SiteConfig $site): array
    {
        if ($site->webroot === null || $set->assets === []) {
            return [];
        }
        $issues = [];
        foreach ($set->assets as $name => $asset) {
            if (! Asset::isValidName($name)) {
                continue;
            }
            $issue = $this->missing($site, $asset->value, sprintf('Asset "%s"', $name), $name, null, [$asset->origin, $asset->pointer, $asset->line]);
            if ($issue !== null) {
                $issues[] = $issue;
            }
        }
        $schemes = array_keys($set->schemes);
        sort($schemes);
        foreach ($schemes as $scheme) {
            foreach ($set->schemes[$scheme]->assets as $name => $override) {
                if (! isset($set->assets[$name])) {
                    continue;
                }
                $issue = $this->missing($site, $override->value, sprintf('Scheme "%s"\'s file for asset "%s"', $scheme, $name), $name, $scheme, [$override->origin, $override->pointer, $override->line]);
                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }
        }

        return $issues;
    }

    /** @param array{0: \BisonDigital\Variflow\Core\Model\Origin, 1: string, 2: ?int} $at */
    private function missing(SiteConfig $site, mixed $value, string $what, string $asset, ?string $scheme, array $at): ?Issue
    {
        if (! Asset::isValidValue($value)) {
            return null;
        }
        $path = $site->assetPath((string) $value);
        if ($path === null || $this->files->exists($path)) {
            return null;
        }

        return Issue::error(
            'asset_file_missing',
            sprintf('%s is %s, but there\'s no file at %s.', $what, $value, $path),
            ['asset' => $asset, 'path' => $path],
            null,
            $scheme,
            ...$at,
        );
    }
}
