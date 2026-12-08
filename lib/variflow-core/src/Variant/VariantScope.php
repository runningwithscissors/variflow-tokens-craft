<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Variant;

use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\VariantGroup;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;

/**
 * What a component group's variants change (1.3.0): the tokens any variant overrides, plus
 * everything that depends on one (aliases, composite parts, derived colours, renames), in the
 * base graph and in each variant's. A variant block re-declares all of it, so a variant nested in
 * another of the same component resets everything the outer one changed, and derived colours
 * recompute from the variant's values.
 */
final class VariantScope
{
    /** @return list<string> token and renamed names, sorted */
    public static function changed(TokenSet $set, VariantGroup $group): array
    {
        $graphs = [DependencyGraph::build($set)];
        $overridden = [];
        foreach ($group->variants as $variant) {
            $graphs[] = DependencyGraph::withOverrides($set, $variant->overrides);
            foreach (array_keys($variant->overrides) as $token) {
                if ($set->has((string) $token)) {
                    $overridden[(string) $token] = true;
                }
            }
        }

        $changed = $overridden;
        foreach (array_keys($overridden) as $token) {
            foreach ($graphs as $graph) {
                foreach ($graph->dependentsOf((string) $token, true) as $dependent) {
                    if ($set->has($dependent) || isset($set->renames[$dependent])) {
                        $changed[$dependent] = true;
                    }
                }
            }
        }
        $names = array_map('strval', array_keys($changed));
        sort($names);

        return $names;
    }

    /**
     * Every token (not rename) any group's variants change, => the groups that change it.
     *
     * @return array<string, list<string>> token => group paths
     */
    public static function byToken(TokenSet $set): array
    {
        $out = [];
        foreach ($set->variantGroups as $path => $group) {
            foreach (self::changed($set, $group) as $name) {
                if ($set->has($name)) {
                    $out[$name][] = (string) $path;
                }
            }
        }

        return $out;
    }

    /** @return list<DependencyGraph> one graph per variant of every group */
    public static function graphs(TokenSet $set): array
    {
        $graphs = [];
        foreach ($set->variantGroups as $group) {
            foreach ($group->variants as $variant) {
                $graphs[] = DependencyGraph::withOverrides($set, $variant->overrides);
            }
        }

        return $graphs;
    }
}
