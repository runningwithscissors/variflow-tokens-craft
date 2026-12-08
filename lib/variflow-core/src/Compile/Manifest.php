<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Contrast\ContrastResult;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\CubicBezier;
use BisonDigital\Variflow\Core\Model\Value\Duration;
use BisonDigital\Variflow\Core\Model\Value\Transition;
use BisonDigital\Variflow\Core\Motion\LinearEasing;
use BisonDigital\Variflow\Core\Motion\SpringSampler;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Variant\VariantScope;
use BisonDigital\Variflow\Core\Version;

/**
 * The manifest the CP and pickers read instead of re-parsing the token file. Format version 1;
 * keys are always in the same order.
 */
final class Manifest
{
    public const FORMAT_VERSION = 1;

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly Resolver $resolver = new Resolver(),
        private readonly ValueSerializer $serializer = new ValueSerializer(),
    ) {
    }

    /**
     * @param list<string>          $varying  the varying set V
     * @param array<string, true>   $skipped  tokens left out of the CSS
     * @param list<ContrastResult>  $contrast
     * @param list<array<string, mixed>> $maps framework map coverage (MapPlan::summary()); only written when there are maps
     * @param array<string, mixed>|null  $grid the grid and its presets (Grid::toArray()); only written when the set has one
     * @param array<string, mixed>|null  $motionPresets the motion presets (Motion::toArray(), 1.5.0); only written when the set has motion settings
     * @return array<string, mixed>
     */
    public function build(TokenSet $set, string $prefix, array $varying, array $skipped, array $contrast, string $hash, array $maps = [], ?array $grid = null, ?array $motionPresets = null): array
    {
        $graph = DependencyGraph::build($set);
        // A variant override is a reference too (1.3.0): a token an Outline override names counts
        // the overridden token among its dependants. Without variants this is the base graph alone.
        $variantGraphs = VariantScope::graphs($set);
        $dependents = function (string $name) use ($graph, $variantGraphs, $set): int {
            $all = $graph->dependentsOf($name, true);
            foreach ($variantGraphs as $g) {
                $all = [...$all, ...$g->dependentsOf($name, true)];
            }

            return count(array_filter(array_unique($all), fn ($n) => $set->has($n)));
        };
        $varies = array_flip($varying);
        $schemeNames = array_keys($set->schemes);
        sort($schemeNames);
        $rootScheme = $set->defaultScheme !== null && $set->scheme($set->defaultScheme) !== null ? $set->defaultScheme : null;

        // File order (1.3.0): pickers list a group's tokens as the file has them.
        $position = array_flip(array_keys($set->tokens));
        $names = array_keys($set->tokens);
        sort($names);
        $tokens = [];
        foreach ($names as $name) {
            if (isset($skipped[$name])) {
                continue;
            }
            $token = $set->tokens[$name];
            $schemes = [];
            foreach ($schemeNames as $scheme) {
                $schemes[$scheme] = $this->valueOf($set, $name, $scheme);
            }
            $entry = [
                'name' => $name,
                'cssName' => Naming::cssName($name, $prefix),
                'type' => $this->resolver->typeOf($set, $name)?->value,
                'tier' => $token->tier->value,
                'label' => $token->label,
                'description' => $token->description,
                'deprecated' => $token->isDeprecated(),
                'deprecatedMessage' => is_string($token->deprecated) ? $token->deprecated : null,
                'hidden' => $token->hidden,
                'position' => $position[$name],
                'aliasOf' => $token->value instanceof Alias && $token->derive === null ? $token->value->target : null,
                'origin' => $token->origin->value,
                'varies' => isset($varies[$name]),
                'dependents' => $dependents($name),
                'values' => [
                    'base' => $this->valueOf($set, $name, null),
                    'root' => $this->valueOf($set, $name, $rootScheme),
                    'schemes' => $schemes === [] ? new \stdClass() : $schemes,
                ],
            ];
            // Motion (1.4.0): what the CP draws for an easing or a transition. Only these tokens get it.
            $motion = $this->motion($set, $name, $rootScheme);
            if ($motion !== null) {
                $entry['motion'] = $motion;
            }
            $tokens[] = $entry;
        }

        $schemes = [];
        foreach ($schemeNames as $name) {
            $scheme = $set->schemes[$name];
            $overrides = array_keys($scheme->overrides);
            sort($overrides);
            $schemes[] = ['name' => $name, 'label' => $scheme->label, 'description' => $scheme->description, 'overrides' => $overrides];
        }

        $renames = [];
        foreach ($set->renames as $from => $rename) {
            $renames[$from] = $rename->to;
        }
        ksort($renames, SORT_STRING);

        $manifest = [
            'formatVersion' => self::FORMAT_VERSION,
            'coreVersion' => Version::VERSION,
            'prefix' => $prefix,
            'hash' => $hash,
            'defaultScheme' => $set->defaultScheme,
            'tokens' => $tokens,
            'schemes' => $schemes,
        ];
        // Groups with a label or a $description (1.3.0), in file order: picker group headings.
        // Only written when the set has some.
        if ($set->groups !== []) {
            $manifest['groups'] = $set->groups;
        }
        // Component variants (1.3.0): only written when the set has some.
        if ($set->variantGroups !== []) {
            $manifest['variants'] = $this->variants($set, $skipped, $schemeNames, $rootScheme);
        }
        $manifest += [
            'renames' => $renames === [] ? new \stdClass() : $renames,
            'contrast' => array_map(fn (ContrastResult $r) => $r->toArray(), $contrast),
        ];
        if ($grid !== null) {
            $manifest['grid'] = $grid;
        }
        // Assets (1.4.0): only written when the set has some.
        if ($set->assets !== []) {
            $manifest['assets'] = $this->assets($set, $prefix, $schemeNames, $rootScheme);
        }
        if ($maps !== []) {
            $manifest['maps'] = $maps;
        }
        // Motion presets (1.5.0): only written when the set has motion settings.
        if ($motionPresets !== null) {
            $manifest['motion'] = $motionPresets;
        }

        return $manifest;
    }

    /**
     * name => what templates need, in file order: the file at the root and under each scheme
     * that swaps it.
     *
     * @param list<string> $schemeNames
     * @return array<string, array<string, mixed>>
     */
    private function assets(TokenSet $set, string $prefix, array $schemeNames, ?string $rootScheme): array
    {
        $out = [];
        foreach ($set->assets as $name => $asset) {
            $schemes = [];
            foreach ($schemeNames as $scheme) {
                if ($set->schemes[$scheme]->asset($name) !== null) {
                    $schemes[$scheme] = $set->assetFor($name, $scheme);
                }
            }
            $out[$name] = [
                'cssName' => \BisonDigital\Variflow\Core\Model\Asset::cssName($name, $prefix),
                'value' => $asset->value,
                'root' => $set->assetFor($name, $rootScheme),
                'label' => $asset->displayLabel(),
                'alt' => $asset->alt,
                'description' => $asset->description,
                'origin' => $asset->origin->value,
                'schemes' => $schemes === [] ? new \stdClass() : $schemes,
            ];
        }

        return $out;
    }

    /**
     * Each variant group: its key, label, default, the tokens its variants change, and each
     * variant's values for those tokens (root and per scheme), which pickers preview and the CP
     * shows per variant.
     *
     * @param array<string, true> $skipped
     * @param list<string>        $schemeNames
     * @return list<array<string, mixed>>
     */
    private function variants(TokenSet $set, array $skipped, array $schemeNames, ?string $rootScheme): array
    {
        $paths = array_keys($set->variantGroups);
        sort($paths);
        $out = [];
        foreach ($paths as $path) {
            $group = $set->variantGroups[$path];
            $changed = array_values(array_filter(VariantScope::changed($set, $group), fn ($n) => $set->has($n) && ! isset($skipped[$n])));
            $variants = [];
            foreach ($group->variants as $name => $variant) {
                $values = [];
                foreach ($changed as $token) {
                    $schemes = [];
                    foreach ($schemeNames as $scheme) {
                        $schemes[$scheme] = $this->variantValue($set, $token, $scheme, [$variant]);
                    }
                    $values[$token] = ['root' => $this->variantValue($set, $token, $rootScheme, [$variant]), 'schemes' => $schemes === [] ? new \stdClass() : $schemes];
                }
                $overrides = array_keys($variant->overrides);
                sort($overrides);
                $variants[] = [
                    'name' => (string) $name,
                    'ref' => $group->ref((string) $name),
                    'label' => $variant->label,
                    'description' => $variant->description,
                    'default' => $name === $group->defaultVariant,
                    'overrides' => $overrides,
                    'values' => $values === [] ? new \stdClass() : $values,
                ];
            }
            $out[] = [
                'group' => (string) $path,
                'key' => $group->key(),
                'label' => $group->label,
                'defaultVariant' => $group->defaultVariant,
                'tokens' => $changed,
                'variants' => $variants,
            ];
        }

        return $out;
    }

    /**
     * @param list<\BisonDigital\Variflow\Core\Model\Variant> $variants
     * @return string|array<string, string>|null
     */
    private function variantValue(TokenSet $set, string $name, ?string $scheme, array $variants): string|array|null
    {
        $resolved = $this->resolver->resolveWithVariants($set, $name, $scheme, $variants);

        return $resolved->resolved && $resolved->value !== null ? $this->serializer->serialize($resolved->value) : null;
    }

    /**
     * An easing's Bézier, spring and settle time, or a transition's durations and easing, resolved
     * at the root. Null for every other type, so sets without motion keep their manifest.
     *
     * @return array<string, mixed>|null
     */
    private function motion(TokenSet $set, string $name, ?string $rootScheme): ?array
    {
        $type = $this->resolver->typeOf($set, $name);
        if ($type !== TokenType::CubicBezier && $type !== TokenType::Transition) {
            return null;
        }
        $resolved = $this->resolver->resolve($set, Reference::token($name), $rootScheme);
        $value = $resolved->resolved ? $resolved->value : null;
        if ($value instanceof Transition) {
            $easing = $value->timingFunction instanceof CubicBezier ? self::easing($value->timingFunction) : null;

            // The easing token the transition names, for "150ms · Enter · 0ms".
            $own = $set->get($name)?->value;
            for ($i = 0; $own instanceof Alias && $i < 20; $i++) {
                $own = $set->get((string) $set->followRenames($own->target))?->value;
            }
            $easingToken = $own instanceof Transition && $own->timingFunction instanceof Alias ? $own->timingFunction->target : null;

            return [
                'durationMs' => $value->duration instanceof Duration ? self::ms($value->duration) : null,
                'delayMs' => $value->delay instanceof Duration ? self::ms($value->delay) : null,
                'easing' => $easing,
                'easingToken' => $easingToken,
            ];
        }

        return $value instanceof CubicBezier ? self::easing($value) : null;
    }

    /** @return array<string, mixed> */
    private static function easing(CubicBezier $easing): array
    {
        $spring = $easing->spring;

        return [
            'bezier' => $easing->points(),
            'spring' => $spring === null ? null : ['kind' => $spring->kind] + $spring->toArray(),
            'settleMs' => $spring === null ? null : SpringSampler::settleMs($spring),
            'points' => match (true) {
                $spring !== null => SpringSampler::points($spring),
                $easing->linear !== null => LinearEasing::parse($easing->linear),
                default => null,
            },
        ];
    }

    private static function ms(Duration $d): float
    {
        return $d->unit === 's' ? $d->value * 1000 : $d->value;
    }

    /** @param array<string, mixed> $manifest */
    public static function encode(array $manifest): string
    {
        return json_encode($manifest, self::JSON_FLAGS) . "\n";
    }

    /** @return string|array<string, string>|null serialised resolved value; null when it can't be resolved */
    private function valueOf(TokenSet $set, string $name, ?string $scheme): string|array|null
    {
        $resolved = $this->resolver->resolve($set, Reference::token($name), $scheme);

        return $resolved->resolved && $resolved->value !== null ? $this->serializer->serialize($resolved->value) : null;
    }
}
