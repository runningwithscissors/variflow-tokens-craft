<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Contrast\ContrastChecker;
use BisonDigital\Variflow\Core\Grid\GridReader;
use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Core\Grid\LayoutCompiler;
use BisonDigital\Variflow\Core\Grid\Preset;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Scheme;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Variant;
use BisonDigital\Variflow\Core\Model\VariantGroup;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\CubicBezier;
use BisonDigital\Variflow\Core\Model\Value\Derive;
use BisonDigital\Variflow\Core\Model\Value\Typography;
use BisonDigital\Variflow\Core\Motion\Motion;
use BisonDigital\Variflow\Core\Motion\MotionCompiler;
use BisonDigital\Variflow\Core\Motion\MotionReader;
use BisonDigital\Variflow\Core\Motion\MotionScript;
use BisonDigital\Variflow\Core\Motion\SpringSampler;
use BisonDigital\Variflow\Core\Parser\ValueParser;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Validate\ValidateOptions;
use BisonDigital\Variflow\Core\Validate\Validator;
use BisonDigital\Variflow\Core\Variant\VariantScope;
use BisonDigital\Variflow\Core\Version;

/**
 * Compiles a TokenSet to CSS custom properties and a manifest.
 *
 * Output: the layer statement, :root in variflow.tokens, one block per scheme (by name) in
 * variflow.schemes, map rules in variflow.maps. Aliases stay var() references; derived values
 * compile to color-mix(). The same input always gives the same bytes and hash.
 *
 * Component variants (1.3.0) add a variflow.variants layer, after the schemes: one block per
 * variant, [data-vf-variant~="button:outline"], re-declaring everything the group's variants
 * change. Values stay var() references, so a variant inside a scheme section takes that scheme's
 * colours where it's declared. The other nesting order, a scheme section inside a variant, needs
 * the scheme block to know which variant is active: for a variant-overridden token the scheme
 * block varies, it declares "space toggles" instead of a plain value:
 *
 *   --vf-component-button-background--outline: var(--vf-component-button--is-outline) var(--vf-color-surface-default);
 *   --vf-component-button-background: var(--vf-component-button-background--outline, var(--vf-color-action-primary));
 *
 * The variant block sets --vf-component-button--is-outline to an empty value (on) and the
 * group's other flags to `initial` (off). Flags inherit, so the nearest variant ancestor decides
 * and the scheme block evaluates that variant's expression with its own colours. A set without
 * variants compiles exactly as before.
 *
 * Motion (1.4.0): a spring or an imported linear() easing compiles to linear(), and its Bézier
 * goes in an `@supports not (transition-timing-function: linear(0, 1))` block at the end of the
 * same layer, for the same selector. A spring also gets "<name>-duration", its settle time, which
 * the linear() is drawn over. A set without either compiles exactly as before.
 *
 * Motion presets (1.5.0) compile to a separate, opt-in stylesheet (MotionCompiler) and script.
 * Reduced-motion values (a Figma "Reduced" mode) are token values, so they go here: one
 * `@media (prefers-reduced-motion: reduce)` block at the end of the last token layer, which
 * re-declares them on :root and every scheme and variant element. A set without either compiles
 * exactly as before.
 */
final class CssCompiler
{
    public const LAYERS = ['variflow.tokens', 'variflow.schemes', 'variflow.maps'];
    public const LAYERS_WITH_VARIANTS = ['variflow.tokens', 'variflow.schemes', 'variflow.variants', 'variflow.maps'];
    public const SCHEME_ATTRIBUTE = 'data-vf-scheme';
    public const VARIANT_ATTRIBUTE = 'data-vf-variant';
    public const SURFACE_TOKEN = 'color.surface.default';
    public const TEXT_TOKEN = 'color.text.default';
    public const LINEAR_SUPPORTS = '@supports not (transition-timing-function: linear(0, 1))';
    public const SPRING_DURATION_SUFFIX = '-duration';

    private Resolver $resolver;
    private ValueParser $values;
    private ValueSerializer $serializer;
    private Validator $validator;

    // Per-compile state.
    private TokenSet $set;
    private string $prefix;
    /** @var array<string, true> */
    private array $skipped = [];
    /** @var array<string, array{group: VariantGroup, variants: list<Variant>}> token => its toggles in scheme blocks */
    private array $toggled = [];
    /** @var array<string, Scheme> */
    private array $variantSchemes = [];
    /** Declaring the @supports fallback: easings as their Bézier (1.4.0). */
    private bool $bezierOnly = false;
    /** Whether a declaration so far compiled to linear(), so a fallback may be needed. */
    private bool $sawLinear = false;
    /** @var array<string, bool> token => a spring in some block (springSomewhere()) */
    private array $springs = [];
    /** @var array<string, array<string, string>> variant selector => its fallback declarations */
    private array $variantFallbacks = [];

    public function __construct(?Resolver $resolver = null, ?Validator $validator = null)
    {
        $this->values = new ValueParser();
        $this->resolver = $resolver ?? new Resolver($this->values);
        $this->serializer = new ValueSerializer();
        $this->validator = $validator ?? new Validator($this->values, $this->resolver);
    }

    /**
     * @throws CompileRefused when the set has validation errors
     */
    public function compile(TokenSet $set, CompileOptions $options = new CompileOptions()): CompileResult
    {
        $report = $this->validator->validate($set, null, $options->prefix, new ValidateOptions($options->contrastStrict, $options->maps));
        if ($report->hasErrors()) {
            throw new CompileRefused($report);
        }

        $this->set = $set;
        $this->prefix = $options->prefix;
        $this->bezierOnly = false;
        $this->sawLinear = false;
        $this->springs = [];
        $notes = $this->findSkipped();

        $varying = array_values(array_filter(SchemeBlockBuilder::varyingSet($set), fn ($n) => ! isset($this->skipped[$n])));
        // What varies by scheme alone, for the manifest (the same list when there are no variants).
        $schemeVarying = $set->variantGroups === [] ? $varying : array_values(array_filter(SchemeBlockBuilder::varyingSet($set, false), fn ($n) => ! isset($this->skipped[$n])));
        $default = $set->defaultScheme === null ? null : $set->scheme($set->defaultScheme);
        $variantBlocks = $this->variantBlocks($varying);

        // :root declares every token; varying tokens use the default scheme's expressions.
        $rootTokens = function () use ($set, $default): array {
            $out = [];
            foreach (array_keys($set->tokens) as $name) {
                if (! isset($this->skipped[$name])) {
                    $out += $this->declarations($name, $default);
                }
            }

            return $out;
        };
        $root = $rootTokens();
        $fallbacks = ['tokens' => [], 'schemes' => [], 'variants' => $this->variantFallbacks];
        $rootFallback = $this->fallback($rootTokens, $root);
        if ($rootFallback !== []) {
            $fallbacks['tokens'][':root'] = $rootFallback;
        }
        foreach (array_keys($set->renames) as $old) {
            $root += $this->renameDeclarations($old);
        }
        // Assets (1.4.0): url() variables, the default scheme's file in :root.
        foreach (array_keys($set->assets) as $asset) {
            $root[Asset::cssName($asset, $this->prefix)] = self::url($set->assetFor($asset, $default?->name));
        }
        $varyingAssets = $set->varyingAssets();

        // Framework maps: which rules apply, and the "r, g, b" helpers that {token|rgb} needs.
        $planner = new MapPlanner($this->resolver);
        $plans = array_map(fn (string $json) => $planner->plan($set, FrameworkMap::parse($json)), $options->maps);
        $rgbTokens = [];
        foreach ($plans as $plan) {
            $rgbTokens += $plan->rgb;
        }
        ksort($rgbTokens, SORT_STRING);
        $rgbSchemes = [];
        foreach (array_keys($rgbTokens) as $token) {
            [$rootTriplet, $perScheme] = $this->triplets($planner, (string) $token);
            $root[$this->rgbName((string) $token)] = $rootTriplet;
            if (count(array_unique([$rootTriplet, ...array_values($perScheme)])) > 1) {
                foreach ($perScheme as $scheme => $triplet) {
                    $rgbSchemes[$scheme][$this->rgbName((string) $token)] = $triplet;
                }
            }
        }
        ksort($root, SORT_STRING);

        // Every scheme block declares all of V.
        $schemeNames = array_keys($set->schemes);
        sort($schemeNames);
        $blocks = [];
        foreach ($schemeNames as $schemeName) {
            $scheme = $set->schemes[$schemeName];
            $schemeTokens = function () use ($varying, $set, $scheme): array {
                $out = [];
                foreach ($varying as $name) {
                    $out += match (true) {
                        ! $set->has($name) => $this->renameDeclarations($name),
                        isset($this->toggled[$name]) => $this->toggleDeclarations($name, $scheme),
                        default => $this->declarations($name, $scheme),
                    };
                }

                return $out;
            };
            $declarations = $schemeTokens();
            $schemeFallback = $this->fallback($schemeTokens, $declarations);
            $declarations += $rgbSchemes[$schemeName] ?? [];
            foreach ($varyingAssets as $asset) {
                $declarations[Asset::cssName($asset, $this->prefix)] = self::url($set->assetFor($asset, $schemeName));
            }
            if ($this->usable(self::SURFACE_TOKEN) && $this->usable(self::TEXT_TOKEN)) {
                $declarations['background-color'] = $this->var(self::SURFACE_TOKEN);
                $declarations['color'] = $this->var(self::TEXT_TOKEN);
            }
            ksort($declarations, SORT_STRING);
            // The attribute (data-vf-scheme, always) or the class a scheme field's :class outputs.
            $selector = sprintf('[%s="%s"], .%s-scheme-%s', self::SCHEME_ATTRIBUTE, $schemeName, $options->prefix, $schemeName);
            $blocks[$selector] = $declarations;
            if ($schemeFallback !== []) {
                $fallbacks['schemes'][$selector] = $schemeFallback;
            }
        }

        // Reduced-motion values (1.5.0): unless the mode is "none", which leaves reduced motion to the site.
        $motionRead = $set->motion === null ? null : (new MotionReader($this->resolver))->read($set)->motion;
        if ($motionRead !== null && $options->reducedMotion !== null && in_array($options->reducedMotion, Motion::MODES, true)) {
            $motionRead = $motionRead->withMode($options->reducedMotion);
        }
        $reduced = $motionRead === null || $motionRead->reducedMotion === Motion::NONE ? [] : $this->reducedDeclarations($motionRead);

        $maps = (new MapCompiler())->compile($plans, fn (string $token) => $this->var($token), fn (string $token) => 'var(' . $this->rgbName($token) . ')');
        $css = $options->minify ? $this->renderMinified($root, $blocks, $maps, $variantBlocks, $fallbacks, $reduced) : $this->render($root, $blocks, $maps, $variantBlocks, $fallbacks, $reduced);

        // The grid (1.3.0): its manifest entry and the opt-in layout stylesheet. A set without one
        // compiles exactly as before.
        $grid = (new GridReader($this->resolver))->read($set)->grid;
        $layout = $grid === null ? null : (new LayoutCompiler())->compile($grid, $options->prefix, $options->minify);
        if ($set->variantGroups !== []) {
            $paths = array_keys($set->variantGroups);
            sort($paths);
            $notes[] = 'Component variants: ' . implode('; ', array_map(fn ($p) => sprintf('%s (%s)', $set->variantGroups[$p]->key(), implode(', ', array_keys($set->variantGroups[$p]->variants))), $paths)) . '.';
        }
        if ($grid !== null && $grid->presetsDefault) {
            $notes[] = sprintf('No layout presets in the token file: using the defaults (%s).', implode(', ', array_map(fn (Preset $p) => $p->name, $grid->presets)));
        }

        // Hash over CSS + manifest (with the hash blank) [+ layout CSS] [+ motion CSS and script],
        // then write the hash into the manifest. The script is in it so that a release that changes
        // only the script still gets new file names, and so a new build (build files are never
        // overwritten with different content).
        $contrast = (new ContrastChecker($this->resolver))->check($set);
        $builder = new Manifest($this->resolver, $this->serializer);
        // Motion presets (1.5.0): the manifest's motion entry and the opt-in motion stylesheet.
        $motionCss = $motionRead !== null && $motionRead->hasPresets() ? (new MotionCompiler())->compile($motionRead, $options->prefix, $options->minify) : null;
        if ($motionCss !== null) {
            $notes[] = sprintf('Motion presets: %s (reduced motion: %s).', implode(', ', array_map(fn ($p) => $p->name, $motionRead->presets())), $motionRead->reducedMotion);
        }
        $manifest = $builder->build($set, $options->prefix, $schemeVarying, $this->skipped, $contrast, '', array_map(fn (MapPlan $p) => $p->summary(), $plans), $grid?->toArray($options->prefix), $motionRead?->toArray());
        $hash = substr(hash('sha256', $css . "\n" . Manifest::encode($manifest) . ($layout === null ? '' : "\n" . $layout) . ($motionCss === null ? '' : "\n" . $motionCss . "\n" . MotionScript::source())), 0, 7);
        $manifest['hash'] = $hash;

        return new CompileResult($css, Manifest::encode($manifest), $hash, $notes, $report, $layout, $motionCss, $motionCss === null ? null : MotionScript::source());
    }

    /** An asset's value as a CSS url(). Values are validated (no spaces or control characters). */
    public static function url(mixed $value): string
    {
        return 'url("' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value) . '")';
    }

    /**
     * The reduced-motion values' declarations (1.5.0), compiled as a scheme's overrides would be.
     *
     * @return array<string, string>
     */
    private function reducedDeclarations(Motion $motion): array
    {
        if ($motion->reduced === [] || $this->set->motion === null) {
            return [];
        }
        $scheme = new Scheme('reduced', 'Reduced motion', null, $motion->reduced, $this->set->motion->origin, $this->set->motion->pointer);
        $out = [];
        foreach (array_keys($motion->reduced) as $name) {
            if ($this->set->has((string) $name) && ! isset($this->skipped[$name])) {
                $out += $this->declarations((string) $name, $scheme);
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** The selector the reduced-motion values are declared on: :root and every element that re-declares tokens. */
    private function reducedSelector(bool $schemes, bool $variants): string
    {
        return implode(', ', array_filter([':root', $schemes ? '[' . self::SCHEME_ATTRIBUTE . ']' : null, $variants ? '[' . self::VARIANT_ATTRIBUTE . ']' : null]));
    }

    // -- variants (1.3.0) --------------------------------------------------------------------------

    /**
     * One block per variant of every group (groups by path, variants in file order, the default
     * included: it resets an outer variant of the same component). Also works out which tokens
     * scheme blocks declare as toggles: those a variant overrides and that vary by scheme.
     *
     * @param list<string> $varying
     * @return array<string, array<string, string>> selector => declarations
     */
    private function variantBlocks(array $varying): array
    {
        $this->toggled = [];
        $this->variantSchemes = [];
        $this->variantFallbacks = [];
        if ($this->set->variantGroups === []) {
            return [];
        }
        $varies = array_flip($varying);
        $paths = array_keys($this->set->variantGroups);
        sort($paths);
        $blocks = [];
        foreach ($paths as $path) {
            $group = $this->set->variantGroups[$path];
            $changed = array_values(array_filter(VariantScope::changed($this->set, $group), fn ($n) => ! isset($this->skipped[$n])));
            $others = array_values(array_filter($group->variants, fn (Variant $v) => $v->name !== $group->defaultVariant));

            $toggles = false;
            foreach ($group->overridden() as $token) {
                if (! isset($varies[$token]) || ! $this->set->has($token)) {
                    continue;
                }
                $by = array_values(array_filter($others, fn (Variant $v) => $v->override($token) !== null));
                if ($by !== []) {
                    $this->toggled[$token] = ['group' => $group, 'variants' => $by];
                    $toggles = true;
                }
            }

            foreach ($group->variants as $variant) {
                $declarations = [];
                if ($toggles) {
                    foreach ($others as $other) {
                        $declarations[$this->flag($group, $other)] = $other->name === $variant->name ? '' : 'initial';
                    }
                }
                $variantTokens = function () use ($changed, $variant): array {
                    $out = [];
                    foreach ($changed as $name) {
                        $out += $this->set->has($name) ? $this->declarations($name, $this->variantScheme($variant)) : $this->renameDeclarations($name);
                    }

                    return $out;
                };
                $tokens = $variantTokens();
                $declarations += $tokens;
                ksort($declarations, SORT_STRING);
                $selector = sprintf('[%s~="%s"]', self::VARIANT_ATTRIBUTE, $group->ref($variant->name));
                $blocks[$selector] = $declarations;
                $fallback = $this->fallback($variantTokens, $tokens);
                if ($fallback !== []) {
                    $this->variantFallbacks[$selector] = $fallback;
                }
            }
        }

        return $blocks;
    }

    /**
     * A variant-overridden token in a scheme block: one helper per variant that overrides it
     * (its value when that variant's flag is on, invalid otherwise), and the token as the first
     * helper that's valid, else the scheme's own value.
     *
     * @return array<string, string>
     */
    private function toggleDeclarations(string $name, Scheme $scheme): array
    {
        ['group' => $group, 'variants' => $variants] = $this->toggled[$name];
        $css = Naming::cssName($name, $this->prefix);
        $out = [];
        $value = $this->declarations($name, $scheme)[$css];
        foreach (array_reverse($variants) as $variant) {
            $helper = $css . '--' . $variant->name;
            $out[$helper] = 'var(' . $this->flag($group, $variant) . ') ' . $this->declarations($name, $this->variantScheme($variant))[$css];
            $value = 'var(' . $helper . ', ' . $value . ')';
        }
        $out[$css] = $value;

        return $out;
    }

    /** "--vf-component-button--is-outline": empty inside an Outline element, `initial` (off) in the group's other variants. */
    private function flag(VariantGroup $group, Variant $variant): string
    {
        return Naming::cssName($group->group, $this->prefix) . '--is-' . $variant->name;
    }

    /** A variant's overrides as a scheme, so declarations() can compile them. */
    private function variantScheme(Variant $variant): Scheme
    {
        return $this->variantSchemes[spl_object_id($variant)] ??= new Scheme($variant->name, $variant->label, null, $variant->overrides, $variant->origin, $variant->pointer);
    }

    // -- declarations ----------------------------------------------------------------------------

    /**
     * The helper a map's {token|rgb} compiles to: "--vf-color-action-primary--rgb". The double
     * dash keeps it apart from token names, which never produce one.
     */
    private function rgbName(string $token): string
    {
        return Naming::cssName((string) $this->set->followRenames($token), $this->prefix) . '--rgb';
    }

    /**
     * The token's "r, g, b" on :root (the default scheme's, as :root uses) and in each scheme.
     * MapPlanner has already checked every one resolves to an opaque sRGB colour.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function triplets(MapPlanner $planner, string $token): array
    {
        $format = fn ($t) => is_array($t) ? implode(', ', $t) : '0, 0, 0';
        $default = $this->set->defaultScheme !== null && $this->set->scheme($this->set->defaultScheme) !== null ? $this->set->defaultScheme : null;
        $schemes = [];
        foreach ($this->set->schemes as $name => $scheme) {
            $schemes[$name] = $format($planner->triplet($this->set, $token, $name));
        }

        return [$format($planner->triplet($this->set, $token, $default)), $schemes];
    }

    /**
     * CSS declarations for one token, as the given scheme (or the base, with null) defines it.
     *
     * @return array<string, string> property => value
     */
    private function declarations(string $name, ?Scheme $scheme): array
    {
        $token = $this->set->tokens[$name];
        $css = Naming::cssName($name, $this->prefix);
        $type = $this->resolver->typeOf($this->set, $name);
        $override = $scheme?->override($name);

        if ($override !== null) {
            $value = $type === null
                ? new Alias((string) Reference::aliasTarget((string) $override->raw))
                : $this->values->parseField($type, $override->raw)->value;
        } elseif ($token->derive !== null) {
            return [$css => $this->colorMix($token->derive)];
        } else {
            $value = $token->value;
        }

        if ($value instanceof Alias) {
            $out = $this->aliasDeclarations($css, $value->target, $type);
            // A spring elsewhere (another scheme, the base) declared "-duration"; this block
            // takes the target's, or none (an undefined var() is guaranteed-invalid), not the
            // outer block's stale one.
            if ($scheme !== null && $this->springSomewhere($name)) {
                $out[$css . self::SPRING_DURATION_SUFFIX] = 'var(' . Naming::cssName($value->target, $this->prefix) . self::SPRING_DURATION_SUFFIX . ')';
            }

            return $out;
        }

        $serialized = $this->serializer->serialize($value, fn (string $target, ?string $part) => $this->var($target, $part), $this->bezierOnly);
        if (is_string($serialized) && ! $this->bezierOnly && str_contains($serialized, 'linear(')) {
            $this->sawLinear = true;
        }
        if ($value instanceof CubicBezier && $value->spring !== null) {
            return [$css => $serialized, $css . self::SPRING_DURATION_SUFFIX => SpringSampler::settleMs($value->spring) . 'ms'];
        }
        if ($value instanceof CubicBezier && $scheme !== null && $this->springSomewhere($name)) {
            // A plain curve where another block has a spring: reset "-duration" so this block
            // doesn't inherit that spring's settle time ("initial" is guaranteed-invalid, so a
            // var() fallback applies).
            return [$css => $serialized, $css . self::SPRING_DURATION_SUFFIX => 'initial'];
        }
        if (is_array($serialized)) {
            $out = [];
            foreach ($serialized as $part => $expression) {
                $out[Naming::typographyVar($css, $part)] = $expression;
            }

            return $out;
        }

        return [$css => $serialized];
    }

    /**
     * Whether the token is a spring in its base value or in any scheme or variant override, so
     * blocks where it isn't must reset its "-duration".
     */
    private function springSomewhere(string $name): bool
    {
        if (isset($this->springs[$name])) {
            return $this->springs[$name];
        }
        $type = $this->resolver->typeOf($this->set, $name);
        $isSpring = function (mixed $value): bool {
            return $value instanceof CubicBezier && $value->spring !== null;
        };
        $found = $isSpring($this->set->tokens[$name]->value);
        $overrides = [];
        foreach ($this->set->schemes as $scheme) {
            $overrides[] = $scheme->override($name);
        }
        foreach ($this->set->variantGroups as $group) {
            foreach ($group->variants as $variant) {
                $overrides[] = $variant->override($name);
            }
        }
        foreach ($overrides as $override) {
            if ($found || $override === null || $type === null) {
                continue;
            }
            try {
                $found = $isSpring($this->values->parseField($type, $override->raw)->value);
            } catch (\Throwable) {
            }
        }

        return $this->springs[$name] = $found;
    }

    /** @return array<string, string> */
    private function aliasDeclarations(string $css, string $target, ?TokenType $type): array
    {
        if ($type !== TokenType::Typography) {
            return [$css => $this->var($target)];
        }
        $out = [];
        foreach ($this->typographyParts($target) as $part) {
            $out[Naming::typographyVar($css, $part)] = $this->var($target, $part);
        }

        return $out;
    }

    /**
     * The @supports fallback for a block (1.4.0): its declarations again with every easing as its
     * Bézier, keeping only those that changed. Nothing to do until something compiled to linear().
     *
     * @param callable(): array<string, string> $make the block's token declarations
     * @param array<string, string>             $normal what $make gave the first time
     * @return array<string, string>
     */
    private function fallback(callable $make, array $normal): array
    {
        if (! $this->sawLinear) {
            return [];
        }
        $this->bezierOnly = true;
        try {
            $bezier = $make();
        } finally {
            $this->bezierOnly = false;
        }
        $out = [];
        foreach ($bezier as $property => $value) {
            if (($normal[$property] ?? null) !== $value) {
                $out[$property] = $value;
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** @return array<string, string> "--old: var(--new)" for a rename, unless the old name is still a token */
    private function renameDeclarations(string $old): array
    {
        $rename = $this->set->renames[$old] ?? null;
        if ($rename === null || $this->set->has($old) || ! $this->set->resolvesToToken($old)) {
            return [];
        }
        $final = (string) $this->set->followRenames($old);
        if (isset($this->skipped[$final])) {
            return [];
        }

        return $this->aliasDeclarations(Naming::cssName($old, $this->prefix), $rename->to, $this->resolver->typeOf($this->set, $final));
    }

    private function colorMix(Derive $derive): string
    {
        $mix = $derive->mixKeyword() ?? $derive->mixHex() ?? $this->var((string) $derive->mixToken());

        return sprintf(
            'color-mix(in %s, %s, %s %s%%)',
            $derive->spaceValue(),
            $this->var((string) $derive->fromName()),
            $mix,
            ValueSerializer::number($derive->amountValue() * 100),
        );
    }

    /** var() of a token, or of one typography part when the token is typography. */
    private function var(string $target, ?string $part = null): string
    {
        $css = Naming::cssName($target, $this->prefix);
        $final = (string) $this->set->followRenames($target);
        if ($part !== null && $this->resolver->typeOf($this->set, $final) === TokenType::Typography) {
            $css = Naming::typographyVar($css, $part);
        }

        return 'var(' . $css . ')';
    }

    /** @return list<string> */
    private function typographyParts(string $name): array
    {
        $resolved = $this->resolver->resolve($this->set, Reference::token((string) $this->set->followRenames($name)));

        return $resolved->value instanceof Typography ? array_keys($resolved->value->fields) : [];
    }

    private function usable(string $name): bool
    {
        return $this->set->has($name) && ! isset($this->skipped[$name]);
    }

    /**
     * Unsupported-type tokens and everything that depends on them are left out of the CSS.
     *
     * @return list<string> notes
     */
    private function findSkipped(): array
    {
        $this->skipped = [];
        $notes = [];
        $graph = DependencyGraph::build($this->set);
        $names = array_keys($this->set->tokens);
        sort($names);
        foreach ($names as $name) {
            if ($this->set->tokens[$name]->type !== TokenType::Unknown) {
                continue;
            }
            $this->skipped[$name] = true;
            $notes[] = sprintf('Skipped "%s": its type isn\'t supported.', $name);
            foreach ($graph->dependentsOf($name, true) as $dependent) {
                if (! isset($this->skipped[$dependent]) && ($this->set->has($dependent) || isset($this->set->renames[$dependent]))) {
                    $this->skipped[$dependent] = true;
                    $notes[] = sprintf('Skipped "%s": it depends on "%s".', $dependent, $name);
                }
            }
        }
        sort($notes);

        return $notes;
    }

    // -- rendering ---------------------------------------------------------------------------------

    /**
     * @param array<string, string>                $root
     * @param array<string, array<string, string>> $blocks
     * @param list<array{comment: string, selector: string, declarations: array<string, string>}> $maps
     * @param array<string, array<string, string>> $variants
     * @param array<string, array<string, array<string, string>>> $fallbacks layer => selector => Bézier declarations
     * @param array<string, string> $reduced reduced-motion values (1.5.0), declared at the end of the last token layer
     */
    private function render(array $root, array $blocks, array $maps, array $variants = [], array $fallbacks = [], array $reduced = []): string
    {
        $last = $variants !== [] ? 'variants' : ($blocks !== [] ? 'schemes' : 'tokens');
        $reducedBlock = function (string $layer) use ($reduced, $blocks, $variants, $last): string {
            if ($reduced === [] || $layer !== $last) {
                return '';
            }

            return "\n  @media (prefers-reduced-motion: reduce) {\n" . $this->rule($this->reducedSelector($blocks !== [], $variants !== []), $reduced, '    ') . "  }\n";
        };
        $out = '/* Variflow Tokens · core ' . Version::VERSION . " */\n";
        $out .= '@layer ' . implode(', ', $variants === [] ? self::LAYERS : self::LAYERS_WITH_VARIANTS) . ";\n";

        $out .= "\n@layer variflow.tokens {\n" . $this->rule(':root', $root) . $this->supports($fallbacks['tokens'] ?? []) . $reducedBlock('tokens') . "}\n";

        if ($blocks !== []) {
            $rules = [];
            foreach ($blocks as $selector => $declarations) {
                $rules[] = $this->rule($selector, $declarations);
            }
            $out .= "\n@layer variflow.schemes {\n" . implode("\n", $rules) . $this->supports($fallbacks['schemes'] ?? []) . $reducedBlock('schemes') . "}\n";
        }

        if ($variants !== []) {
            $rules = [];
            foreach ($variants as $selector => $declarations) {
                $rules[] = $this->rule($selector, $declarations);
            }
            $out .= "\n@layer variflow.variants {\n" . implode("\n", $rules) . $this->supports($fallbacks['variants'] ?? []) . $reducedBlock('variants') . "}\n";
        }

        $layered = array_values(array_filter($maps, fn ($r) => $r['layered']));
        if ($layered !== []) {
            $out .= "\n@layer variflow.maps {\n" . $this->mapRules($layered, '  ') . "}\n";
        }
        $unlayered = array_values(array_filter($maps, fn ($r) => ! $r['layered']));
        if ($unlayered !== []) {
            $out .= "\n/* Unlayered, so these beat the framework's own unlayered rules. Load this file after the framework's CSS. */\n";
            $out .= $this->mapRules($unlayered, '');
        }

        return $out;
    }

    /**
     * The @supports block for browsers without linear() (1.4.0), or "" when there's nothing in it.
     *
     * @param array<string, array<string, string>> $rules selector => declarations
     */
    private function supports(array $rules): string
    {
        if ($rules === []) {
            return '';
        }
        $inner = [];
        foreach ($rules as $selector => $declarations) {
            $inner[] = $this->rule($selector, $declarations, '    ');
        }

        return "\n  " . self::LINEAR_SUPPORTS . " {\n" . implode("\n", $inner) . "  }\n";
    }

    /** @param list<array{comment: string, selector: string, declarations: array<string, string>}> $maps */
    private function mapRules(array $maps, string $indent): string
    {
        $rules = [];
        $lastComment = null;
        foreach ($maps as $rule) {
            $prefix = $rule['comment'] !== $lastComment ? $indent . '/* ' . str_replace('*/', '* /', $rule['comment']) . " */\n" : '';
            $lastComment = $rule['comment'];
            $rules[] = $prefix . $this->rule($rule['selector'], $rule['declarations'], $indent);
        }

        return implode("\n", $rules);
    }

    /** @param array<string, string> $declarations */
    private function rule(string $selector, array $declarations, string $indent = '  '): string
    {
        $out = $indent . $selector . " {\n";
        foreach ($declarations as $property => $value) {
            $out .= $indent . '  ' . $property . ': ' . $value . ";\n";
        }

        return $out . $indent . "}\n";
    }

    /**
     * @param array<string, string>                $root
     * @param array<string, array<string, string>> $blocks
     * @param list<array{comment: string, selector: string, declarations: array<string, string>}> $maps
     * @param array<string, array<string, string>> $variants
     * @param array<string, array<string, array<string, string>>> $fallbacks
     * @param array<string, string> $reduced
     */
    private function renderMinified(array $root, array $blocks, array $maps, array $variants = [], array $fallbacks = [], array $reduced = []): string
    {
        $last = $variants !== [] ? 'variants' : ($blocks !== [] ? 'schemes' : 'tokens');
        // A variant flag that's on is an empty value; keep a space so it reads as one.
        $rule = fn (string $selector, array $d) => $selector . '{' . implode(';', array_map(fn ($p, $v) => $p . ':' . ($v === '' ? ' ' : $v), array_keys($d), $d)) . '}';
        $supports = fn (array $rules) => $rules === [] ? '' : '@supports not (transition-timing-function:linear(0,1)){' . implode('', array_map($rule, array_keys($rules), $rules)) . '}';
        $reduce = fn (string $layer) => $reduced === [] || $layer !== $last ? '' : '@media (prefers-reduced-motion:reduce){' . $rule(str_replace(', ', ',', $this->reducedSelector($blocks !== [], $variants !== [])), $reduced) . '}';

        $out = '@layer ' . implode(',', $variants === [] ? self::LAYERS : self::LAYERS_WITH_VARIANTS) . ';';
        $out .= '@layer variflow.tokens{' . $rule(':root', $root) . $supports($fallbacks['tokens'] ?? []) . $reduce('tokens') . '}';
        if ($blocks !== []) {
            $out .= '@layer variflow.schemes{' . implode('', array_map($rule, array_keys($blocks), $blocks)) . $supports($fallbacks['schemes'] ?? []) . $reduce('schemes') . '}';
        }
        if ($variants !== []) {
            $out .= '@layer variflow.variants{' . implode('', array_map($rule, array_keys($variants), $variants)) . $supports($fallbacks['variants'] ?? []) . $reduce('variants') . '}';
        }
        $layered = array_filter($maps, fn ($r) => $r['layered']);
        if ($layered !== []) {
            $out .= '@layer variflow.maps{' . implode('', array_map(fn ($r) => $rule($r['selector'], $r['declarations']), $layered)) . '}';
        }
        $out .= implode('', array_map(fn ($r) => $rule($r['selector'], $r['declarations']), array_filter($maps, fn ($r) => ! $r['layered'])));

        return $out . "\n";
    }
}
