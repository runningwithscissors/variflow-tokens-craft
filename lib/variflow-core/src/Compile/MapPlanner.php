<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Validate\Issue;

/**
 * Decides which rules of a framework map apply to a token set. The validator reports the plan's
 * issues and the compiler compiles its applied rules, so the two can't disagree.
 *
 * - A rule whose tokens are missing: optional → skipped with map_rule_skipped (a warning);
 *   otherwise map_reference_unresolved (an error).
 * - {token|rgb} needs an opaque colour in the base and every scheme, convertible to sRGB. When it
 *   isn't: optional → skipped with a warning; otherwise map_filter_invalid. An unknown filter is
 *   always map_filter_invalid: that's a mistake in the map, not in the site's tokens.
 */
final class MapPlanner
{
    public function __construct(private readonly Resolver $resolver = new Resolver())
    {
    }

    public function plan(TokenSet $set, FrameworkMap $map): MapPlan
    {
        $applied = [];
        $skipped = [];
        $issues = [];
        $rgb = [];

        foreach ($map->rules as $rule) {
            $refs = FrameworkMap::referencesIn($rule);
            $bad = false;
            foreach ($refs as $ref) {
                if ($ref['filter'] !== null && ! in_array($ref['filter'], FrameworkMap::FILTERS, true)) {
                    $issues[] = Issue::error('map_filter_invalid', sprintf('Map "%s" sets %s on %s with the filter "|%s"; the only filter is "|rgb".', $map->name, $ref['property'], $ref['selector'], $ref['filter']), $ref + ['map' => $map->name], $ref['target']);
                    $bad = true;
                }
            }
            if ($bad) {
                $skipped[] = ['selector' => $rule['selector'], 'missing' => [], 'reason' => 'unknown filter'];
                continue;
            }

            $missing = array_values(array_unique(array_map(fn ($r) => $r['target'], array_filter($refs, fn ($r) => ! $set->resolvesToToken($r['target'])))));
            if ($missing !== []) {
                if ($rule['optional']) {
                    $skipped[] = ['selector' => $rule['selector'], 'missing' => $missing, 'reason' => 'missing token'];
                    $issues[] = Issue::warning('map_rule_skipped', sprintf('Map "%s" skipped %s: %s doesn\'t exist.', $map->name, $rule['selector'], implode(', ', $missing)), ['map' => $map->name, 'selector' => $rule['selector'], 'missing' => $missing]);
                } else {
                    foreach ($refs as $ref) {
                        if (in_array($ref['target'], $missing, true)) {
                            $issues[] = Issue::error(
                                'map_reference_unresolved',
                                sprintf('Map "%s" sets %s on %s from "{%s}", which doesn\'t exist.', $map->name, $ref['property'], $ref['selector'], $ref['target']),
                                ['map' => $map->name, 'selector' => $ref['selector'], 'property' => $ref['property'], 'target' => $ref['target']],
                                $ref['target'],
                            );
                        }
                    }
                    $skipped[] = ['selector' => $rule['selector'], 'missing' => $missing, 'reason' => 'missing token'];
                }
                continue;
            }

            $problems = [];
            $wanted = [];
            foreach ($refs as $ref) {
                if ($ref['filter'] !== 'rgb') {
                    continue;
                }
                $problem = $this->rgbProblem($set, $ref['target']);
                if ($problem !== null) {
                    $problems[] = ['ref' => $ref, 'problem' => $problem];
                } else {
                    $wanted[$ref['target']] = true;
                }
            }
            if ($problems !== []) {
                $reason = implode('; ', array_unique(array_map(fn ($p) => $p['problem'], $problems)));
                $skipped[] = ['selector' => $rule['selector'], 'missing' => [], 'reason' => $reason];
                if ($rule['optional']) {
                    $issues[] = Issue::warning('map_rule_skipped', sprintf('Map "%s" skipped %s: %s.', $map->name, $rule['selector'], $reason), ['map' => $map->name, 'selector' => $rule['selector'], 'reason' => $reason]);
                } else {
                    foreach ($problems as $p) {
                        $issues[] = Issue::error('map_filter_invalid', sprintf('Map "%s" sets %s on %s from "{%s|rgb}", but %s.', $map->name, $p['ref']['property'], $p['ref']['selector'], $p['ref']['target'], $p['problem']), $p['ref'] + ['map' => $map->name], $p['ref']['target']);
                    }
                }
                continue;
            }

            $applied[] = $rule;
            $rgb += $wanted;
        }

        return new MapPlan($map, $applied, $skipped, $issues, $rgb);
    }

    /**
     * The token's colour as integer sRGB [r, g, b] in one scheme (null = base), or a reason it
     * can't be one.
     *
     * @return list<int>|string
     */
    public function triplet(TokenSet $set, string $name, ?string $scheme): array|string
    {
        $final = (string) $set->followRenames($name);
        if ($this->resolver->typeOf($set, $final) !== TokenType::Color) {
            return sprintf('%s isn\'t a colour', $name);
        }
        $resolved = $this->resolver->resolve($set, Reference::token($final), $scheme);
        if (! $resolved->resolved || ! $resolved->value instanceof Color) {
            return sprintf('%s doesn\'t resolve%s', $name, $scheme === null ? '' : sprintf(' in scheme "%s"', $scheme));
        }
        $rgba = ColorMath::toSrgba($resolved->value);
        if ($rgba === null) {
            return sprintf('%s is in the %s colour space, which can\'t be written as r, g, b', $name, $resolved->value->colorSpace);
        }
        if ($rgba[3] < 1.0) {
            return sprintf('%s is translucent%s, and r, g, b would drop its alpha', $name, $scheme === null ? '' : sprintf(' in scheme "%s"', $scheme));
        }

        return array_map(fn ($v) => (int) round(max(0.0, min(1.0, $v)) * 255), array_slice($rgba, 0, 3));
    }

    private function rgbProblem(TokenSet $set, string $name): ?string
    {
        $schemes = array_keys($set->schemes);
        sort($schemes);
        foreach ([null, ...$schemes] as $scheme) {
            $t = $this->triplet($set, $name, $scheme);
            if (is_string($t)) {
                return $t;
            }
        }

        return null;
    }
}
