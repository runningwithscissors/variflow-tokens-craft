<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

use BisonDigital\Variflow\Core\Model\Scheme;
use BisonDigital\Variflow\Core\Model\Origin;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Validate\Issue;

/**
 * Merges a base token set with a site token set. The site wins.
 */
final class Merger
{
    public function merge(TokenSet $base, TokenSet $site): TokenSet
    {
        // Tokens: base order, site replaces at the same path, new site tokens appended.
        $tokens = $base->tokens;
        foreach ($site->tokens as $name => $token) {
            $tokens[$name] = $token;
        }

        // Schemes: merge by name; per-token overrides, site wins.
        $schemes = $base->schemes;
        foreach ($site->schemes as $name => $scheme) {
            $existing = $schemes[$name] ?? null;
            $schemes[$name] = $existing === null ? $scheme : new Scheme(
                $name,
                // The parser defaults an unset label to the capitalised name; keep the base label then.
                $scheme->label === ucfirst($name) ? $existing->label : $scheme->label,
                $scheme->description ?? $existing->description,
                array_merge($existing->overrides, $scheme->overrides),
                $scheme->origin,
                $scheme->pointer,
                $scheme->line,
                // Asset swaps (1.4.0): per asset, site wins.
                array_merge($existing->assets, $scheme->assets),
            );
        }

        // Contrast pairs: concatenated, deduplicated on (fg, bg, rule).
        $pairs = [];
        foreach ([...$base->contrastPairs, ...$site->contrastPairs] as $pair) {
            $pairs[$pair->key()] ??= $pair;
        }

        // Base issues about tokens the site replaced no longer apply.
        $baseIssues = array_filter(
            $base->parseIssues,
            fn (Issue $i) => $i->token === null || ! isset($site->tokens[$i->token]),
        );

        return new TokenSet(
            $tokens,
            $schemes,
            $site->defaultScheme ?? $base->defaultScheme,
            $site->defaultScheme !== null ? $site->defaultSchemeLocation : $base->defaultSchemeLocation,
            array_values($pairs),
            array_merge($base->renames, $site->renames),
            $site->sourceFormat,
            [...array_values($baseIssues), ...$site->parseIssues],
            // Layout presets: the site's list replaces the base's whole.
            $site->presets ?? $base->presets,
            // Variant groups: a site group replaces the base's group of the same path whole.
            array_merge($base->variantGroups, $site->variantGroups),
            // Group labels: the site's win.
            array_merge($base->groups, $site->groups),
            // Assets (1.4.0): base order, the site's replaces at the same name, new ones appended.
            array_merge($base->assets, $site->assets),
            // Motion presets (1.5.0): the site's settings replace the base's whole, as layout presets.
            $site->motion ?? $base->motion,
        );
    }

    /**
     * Lays an assets file (1.4.0) over a loaded set: its assets replace the set's of the same
     * name (new ones are appended), and each scheme's swaps merge into that scheme, per asset.
     * Everything else is the set's. An assets file that holds tokens or other settings, or swaps
     * for a scheme the set doesn't have, gets a warning and those parts are left out: the file
     * is for assets, and a scheme only the token file can create.
     */
    public function layerAssets(TokenSet $set, TokenSet $layer): TokenSet
    {
        $issues = $layer->parseIssues;
        if ($layer->tokens !== [] || $layer->contrastPairs !== [] || $layer->renames !== [] || $layer->presets !== null || $layer->motion !== null || $layer->variantGroups !== [] || $layer->defaultScheme !== null) {
            $issues[] = Issue::warning('assets_file_extra', 'The assets file holds more than assets. Only its assets and schemes\' asset swaps are used; move the rest to the token file.', [], null, null, Origin::Assets, '', 1);
        }

        $schemes = $set->schemes;
        foreach ($layer->schemes as $name => $scheme) {
            $existing = $schemes[$name] ?? null;
            if ($existing === null) {
                if ($scheme->assets !== []) {
                    $issues[] = Issue::warning('assets_scheme_unknown', sprintf('The assets file swaps files for scheme "%s", which the token file doesn\'t have. Those swaps are ignored.', $name), ['scheme' => $name], null, $name, Origin::Assets, $scheme->pointer, $scheme->line);
                }
                continue;
            }
            if ($scheme->overrides !== []) {
                $issues[] = Issue::warning('assets_file_extra', sprintf('The assets file sets token overrides for scheme "%s". Only asset swaps are used; move the overrides to the token file.', $name), ['scheme' => $name], null, $name, Origin::Assets, $scheme->pointer, $scheme->line);
            }
            $schemes[$name] = new Scheme(
                $existing->name,
                $existing->label,
                $existing->description,
                $existing->overrides,
                $existing->origin,
                $existing->pointer,
                $existing->line,
                array_merge($existing->assets, $scheme->assets),
            );
        }

        return new TokenSet(
            $set->tokens,
            $schemes,
            $set->defaultScheme,
            $set->defaultSchemeLocation,
            $set->contrastPairs,
            $set->renames,
            $set->sourceFormat,
            [...$set->parseIssues, ...$issues],
            $set->presets,
            $set->variantGroups,
            $set->groups,
            array_merge($set->assets, $layer->assets),
            $set->motion,
        );
    }
}
