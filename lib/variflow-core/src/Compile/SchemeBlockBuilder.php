<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Core\Variant\VariantScope;

/**
 * The varying set V: every token any scheme overrides, plus everything that depends on one
 * (aliases, composite parts, derived values, renames), in the base graph and in each scheme's.
 *
 * Every scheme block re-declares all of V. Custom properties resolve where they're declared, so a
 * dependent declared only on :root wouldn't pick up an override, and a Light section nested in a
 * Dark one must reset everything Dark changed.
 *
 * With component variants (1.3.0) each variant's graph counts too: an Outline override that
 * refers to a scheme-varying token makes the overridden token vary, so a scheme section inside an
 * Outline element re-declares it. A set without variants gets exactly the set it always did.
 */
final class SchemeBlockBuilder
{
    /** @return list<string> token and renamed names, sorted */
    public static function varyingSet(TokenSet $set, bool $withVariants = true): array
    {
        $graphs = [DependencyGraph::build($set), ...($withVariants ? VariantScope::graphs($set) : [])];
        $overridden = [];
        foreach ($set->schemes as $scheme) {
            $graphs[] = DependencyGraph::build($set, $scheme->name);
            foreach (array_keys($scheme->overrides) as $token) {
                if ($set->has($token)) {
                    $overridden[$token] = true;
                }
            }
        }

        $varying = $overridden;
        foreach (array_keys($overridden) as $token) {
            foreach ($graphs as $graph) {
                foreach ($graph->dependentsOf($token, true) as $dependent) {
                    if ($set->has($dependent) || isset($set->renames[$dependent])) {
                        $varying[$dependent] = true;
                    }
                }
            }
        }

        $names = array_keys($varying);
        sort($names);

        return $names;
    }
}
