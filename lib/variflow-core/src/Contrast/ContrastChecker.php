<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Contrast;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Model\ContrastPair;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Model\Variant;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Variant\VariantScope;

/**
 * WCAG 2.x contrast for each declared pair in each scheme.
 *
 * Ratios are truncated to 2 dp before comparing (4.499 fails 4.5). A translucent foreground is
 * composited over the background; a translucent background over the scheme's
 * color.surface.default (else white), which is flagged as an assumed backdrop.
 *
 * A pair involving a token a component's variants change (1.3.0) is checked in every scheme ×
 * variant combination, the default variant included; each result names its combination
 * ("button:outline", or "button:outline card:flat" when the pair spans two components).
 */
final class ContrastChecker
{
    public const BACKDROP_TOKEN = 'color.surface.default';

    /**
     * A text pair below this ratio can't be read at all (1.00:1 is text the colour of its
     * background), so it's an error even with contrastStrict off. contrastStrict makes every
     * failing text pair an error.
     */
    public const TEXT_UNREADABLE_BELOW = 1.5;

    public function __construct(private readonly Resolver $resolver = new Resolver())
    {
    }

    public static function required(string $rule): float
    {
        return $rule === ContrastPair::RULE_TEXT ? 4.5 : 3.0;
    }

    public static function truncate(float $ratio): float
    {
        return floor($ratio * 100 + 1e-9) / 100;
    }

    /** @return list<ContrastResult> pairs in file order, schemes by name (null when there are none) */
    public function check(TokenSet $set): array
    {
        $schemes = array_keys($set->schemes);
        sort($schemes);
        if ($schemes === []) {
            $schemes = [null];
        }

        $byToken = $set->variantGroups === [] ? [] : VariantScope::byToken($set);

        $results = [];
        foreach ($set->contrastPairs as $pair) {
            if (! $set->resolvesToToken($pair->fg) || ! $set->resolvesToToken($pair->bg)) {
                continue;
            }
            $combos = $this->combinations($set, $pair, $byToken);
            foreach ($schemes as $scheme) {
                foreach ($combos as [$label, $variants]) {
                    $results[] = $this->checkPair($set, $pair, $scheme, $variants, $label);
                }
            }
        }

        return $results;
    }

    /**
     * The variant combinations a pair is checked in: [[null, []]] when no variant changes it.
     *
     * @param array<string, list<string>> $byToken
     * @return list<array{0: ?string, 1: list<Variant>}>
     */
    private function combinations(TokenSet $set, ContrastPair $pair, array $byToken): array
    {
        $groups = [];
        foreach ([$pair->fg, $pair->bg] as $name) {
            foreach ($byToken[(string) $set->followRenames($name)] ?? [] as $group) {
                $groups[$group] = true;
            }
        }
        $combos = [[[], []]];
        $paths = array_keys($groups);
        sort($paths);
        foreach ($paths as $path) {
            $group = $set->variantGroups[$path];
            $next = [];
            foreach ($combos as [$refs, $variants]) {
                foreach ($group->variants as $name => $variant) {
                    $next[] = [[...$refs, $group->ref((string) $name)], [...$variants, $variant]];
                }
            }
            $combos = $next;
        }

        return array_map(fn ($c) => [$c[0] === [] ? null : implode(' ', $c[0]), $c[1]], $combos);
    }

    /** @param list<Variant> $variants */
    private function checkPair(TokenSet $set, ContrastPair $pair, ?string $scheme, array $variants = [], ?string $label = null): ContrastResult
    {
        $fg = $this->rgba($set, $pair->fg, $scheme, $variants);
        $bg = $this->rgba($set, $pair->bg, $scheme, $variants);
        if (! is_array($fg) || ! is_array($bg)) {
            $status = ($fg === ContrastResult::UNSUPPORTED || $bg === ContrastResult::UNSUPPORTED) ? ContrastResult::UNSUPPORTED : ContrastResult::UNRESOLVED;

            return new ContrastResult($pair, $scheme, $status, null, false, $label);
        }

        $assumed = false;
        if ($bg[3] < 1) {
            $assumed = true;
            $backdrop = $set->has(self::BACKDROP_TOKEN) ? $this->rgba($set, self::BACKDROP_TOKEN, $scheme, $variants) : null;
            $white = [1.0, 1.0, 1.0, 1.0];
            $backdrop = is_array($backdrop) ? ColorMath::compositeOver($backdrop, $white) : $white;
            $bg = ColorMath::compositeOver($bg, $backdrop);
        }
        if ($fg[3] < 1) {
            $fg = ColorMath::compositeOver($fg, $bg);
        }

        $ratio = self::truncate(ColorMath::contrastRatio($fg, $bg));
        $status = $ratio >= self::required($pair->rule) ? ContrastResult::PASS : ContrastResult::FAIL;

        return new ContrastResult($pair, $scheme, $status, $ratio, $assumed, $label);
    }

    /**
     * @param list<Variant> $variants
     * @return array{0: float, 1: float, 2: float, 3: float}|string rgba, or a ContrastResult status
     */
    private function rgba(TokenSet $set, string $name, ?string $scheme, array $variants = []): array|string
    {
        $resolved = $variants === []
            ? $this->resolver->resolve($set, Reference::token((string) $set->followRenames($name)), $scheme)
            : $this->resolver->resolveWithVariants($set, (string) $set->followRenames($name), $scheme, $variants);
        if ($resolved->reason === \BisonDigital\Variflow\Core\Resolve\ResolvedValue::UNSUPPORTED_SPACE) {
            return ContrastResult::UNSUPPORTED;
        }
        if (! $resolved->resolved || ! $resolved->value instanceof Color) {
            return ContrastResult::UNRESOLVED;
        }
        $rgba = ColorMath::toSrgba($resolved->value);
        if ($rgba === null) {
            return ContrastResult::UNSUPPORTED;
        }

        return [max(0.0, min(1.0, $rgba[0])), max(0.0, min(1.0, $rgba[1])), max(0.0, min(1.0, $rgba[2])), $rgba[3]];
    }
}
