<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Validate;

use BisonDigital\Variflow\Core\Compile\FrameworkMap;
use BisonDigital\Variflow\Core\Compile\MapPlanner;
use BisonDigital\Variflow\Core\Contrast\ContrastChecker;
use BisonDigital\Variflow\Core\Contrast\ContrastResult;
use BisonDigital\Variflow\Core\Grid\GridReader;
use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Core\Model\ContrastPair;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Scheme;
use BisonDigital\Variflow\Core\Model\SchemeOverride;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\CubicBezier;
use BisonDigital\Variflow\Core\Model\Value\Duration;
use BisonDigital\Variflow\Core\Model\Value\Raw;
use BisonDigital\Variflow\Core\Model\Value\Transition;
use BisonDigital\Variflow\Core\Model\Value\Value;
use BisonDigital\Variflow\Core\Motion\MotionReader;
use BisonDigital\Variflow\Core\Motion\SpringSampler;
use BisonDigital\Variflow\Core\Compile\CssCompiler;
use BisonDigital\Variflow\Core\Model\Value\Typography;
use BisonDigital\Variflow\Core\Model\Variant;
use BisonDigital\Variflow\Core\Model\VariantGroup;
use BisonDigital\Variflow\Core\Parser\ValueParser;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Core\Resolve\ResolvedValue;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Usage\RemovedInUse;
use BisonDigital\Variflow\Core\Usage\UsageProvider;
use BisonDigital\Variflow\Core\Variant\VariantScope;

/**
 * Checks a TokenSet. Errors are exactly the conditions that must block a build.
 *
 * Each problem is reported once, where it is: a broken reference on the token that holds it
 * (not on its dependents), a cycle once for the whole cycle, and an invalid value only as
 * value_invalid.
 */
final class Validator
{
    private ValueParser $values;
    private Resolver $resolver;

    public function __construct(?ValueParser $values = null, ?Resolver $resolver = null)
    {
        $this->values = $values ?? new ValueParser();
        $this->resolver = $resolver ?? new Resolver($this->values);
    }

    public function validate(TokenSet $set, ?UsageProvider $usage = null, string $prefix = 'vf', ?ValidateOptions $options = null): ValidationReport
    {
        $options ??= new ValidateOptions();
        // Fails fast on a bad prefix: that's a caller error, not a token-file error.
        Naming::cssName('x', $prefix);

        $issues = $set->parseIssues;

        $baseCycles = DependencyGraph::build($set)->cycles();
        $inCycle = [];
        foreach ($baseCycles as $cycle) {
            $issues[] = $this->cycleIssue($set, $cycle, 'reference_cycle', null);
            foreach ($cycle as $name) {
                $inCycle[$name] = true;
            }
        }

        array_push(
            $issues,
            ...$this->tokenIssues($set, $inCycle),
            ...$this->deriveIssues($set, $inCycle),
            ...$this->motionIssues($set, $inCycle),
            ...$this->contrastResultIssues($set, $options),
            ...$this->mapIssues($set, $options),
            ...$this->schemeIssues($set, $baseCycles),
            ...$this->variantIssues($set, $baseCycles),
            ...$this->renameIssues($set),
            ...$this->collisionIssues($set, $prefix),
            ...$this->assetIssues($set, $prefix),
            ...$this->contrastIssues($set),
            ...(new GridReader($this->resolver))->read($set)->issues,
            ...(new MotionReader($this->resolver))->read($set)->issues,
        );

        if ($set->defaultScheme !== null && $set->scheme($set->defaultScheme) === null) {
            $loc = $set->defaultSchemeLocation;
            $issues[] = Issue::error(
                'default_scheme_unknown',
                sprintf('defaultScheme is "%s", but there is no scheme with that name.', $set->defaultScheme),
                ['scheme' => $set->defaultScheme],
                null,
                $set->defaultScheme,
                $loc?->origin,
                $loc?->pointer ?? '/$extensions/variflow/defaultScheme',
                $loc?->line,
            );
        }

        if ($usage !== null) {
            array_push($issues, ...$this->usageIssues($set, $usage));
        }

        return new ValidationReport($issues);
    }

    /**
     * @param array<string, true> $inCycle
     * @return list<Issue>
     */
    private function tokenIssues(TokenSet $set, array $inCycle): array
    {
        $issues = [];
        foreach ($set->tokens as $name => $token) {
            $at = [$token->origin, $token->pointer, $token->line];

            if (! Naming::isValidName($name)) {
                $issues[] = Issue::error('name_invalid', sprintf('"%s" isn\'t a valid token name. Each dot-separated part must start with a letter or digit and use only letters, digits, "-" and "_".', $name), [], $name, null, ...$at);
            }

            if ($token->type === null && $token->value instanceof Raw && $token->valid) {
                $issues[] = Issue::error('type_missing', sprintf('Token "%s" has no $type, and none is set on its groups.', $name), [], $name, null, ...$at);
            }

            if (isset($inCycle[$name]) || ! $token->valid) {
                continue;
            }
            foreach ($token->references() as $ref) {
                if ($set->resolvesToToken($ref) || isset($set->renames[$ref])) {
                    // A broken rename is reported on the rename itself.
                    continue;
                }
                $issues[] = Issue::error('reference_unresolved', sprintf('Token "%s" refers to "{%s}", which doesn\'t exist.', $name, $ref), ['target' => $ref], $name, null, ...$at);
            }

            if ($token->deprecated === true) {
                $issues[] = Issue::warning('deprecated_without_replacement', sprintf('Token "%s" is deprecated without a message. Say what to use instead, e.g. "$deprecated": "Use color.action.primary".', $name), [], $name, null, ...$at);
            }
        }

        return $issues;
    }

    /**
     * @param list<list<string>> $baseCycles
     * @return list<Issue>
     */
    private function schemeIssues(TokenSet $set, array $baseCycles): array
    {
        $issues = [];
        $known = array_flip(array_map(fn ($c) => implode("\0", $c), $baseCycles));

        foreach ($set->schemes as $scheme) {
            foreach ($scheme->overrides as $override) {
                $issue = $this->overrideIssue($set, $scheme, $override);
                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }

            foreach (DependencyGraph::build($set, $scheme->name)->cycles() as $cycle) {
                if (! isset($known[implode("\0", $cycle)])) {
                    $issues[] = $this->cycleIssue($set, $cycle, 'scheme_cycle', $scheme);
                }
            }
        }

        return $issues;
    }

    private function overrideIssue(TokenSet $set, Scheme $scheme, SchemeOverride $override): ?Issue
    {
        $at = [$override->origin, $override->pointer, $override->line];
        $token = $override->token;

        if (! $set->has($token)) {
            return Issue::error('scheme_unknown_token', sprintf('Scheme "%s" overrides "%s", which doesn\'t exist.', $scheme->name, $token), [], $token, $scheme->name, ...$at);
        }
        $problem = $this->overrideProblem($set, $override);

        return $problem === null ? null : Issue::error(
            'scheme_value_invalid',
            sprintf('Scheme "%s" gives "%s" an invalid value: %s.', $scheme->name, $token, $problem[0]),
            ['reason' => $problem[0]] + $problem[1],
            $token,
            $scheme->name,
            ...$at,
        );
    }

    /**
     * What's wrong with an override's value for its token (a scheme's or a variant's), or null.
     *
     * @return array{0: string, 1: array<string, mixed>}|null reason, params
     */
    private function overrideProblem(TokenSet $set, SchemeOverride $override): ?array
    {
        $token = $override->token;
        $type = $this->resolver->typeOf($set, $token);

        $target = is_string($override->raw) ? Reference::aliasTarget($override->raw) : null;
        if ($target !== null) {
            if (! $set->resolvesToToken($target)) {
                return [sprintf('"{%s}" doesn\'t exist', $target), ['target' => $target]];
            }
            $targetType = $this->resolver->typeOf($set, (string) $set->followRenames($target));
            if ($type !== null && $targetType !== null && $type !== $targetType) {
                return [sprintf('"{%s}" is a %s, but "%s" is a %s', $target, $targetType->value, $token, $type->value), ['target' => $target, 'expected' => $type->value, 'actual' => $targetType->value]];
            }

            return null;
        }

        if ($type === null || $type === TokenType::Unknown) {
            // The token's own problem is reported on the token.
            return null;
        }

        $parsed = $this->values->parse($type, $override->raw);
        if (! $parsed->isValid()) {
            return [(string) $parsed->error, ['expected' => $type->value]];
        }
        if ($parsed->value instanceof Transition) {
            $problem = $this->transitionProblems($set, $parsed->value)[0] ?? null;
            if ($problem !== null) {
                return [$problem['message'], ['target' => $problem['target'], 'expected' => $problem['expected'], 'actual' => $problem['actual']]];
            }
        }
        foreach ($parsed->value?->references() ?? [] as $ref) {
            if (! $set->resolvesToToken($ref)) {
                return [sprintf('"{%s}" doesn\'t exist', $ref), ['target' => $ref]];
            }
        }

        return null;
    }

    /**
     * Component variants (1.3.0): names, the default, each override, loops, and schemes that
     * would fight a variant over the same token.
     *
     * @param list<list<string>> $baseCycles
     * @return list<Issue>
     */
    private function variantIssues(TokenSet $set, array $baseCycles): array
    {
        $issues = [];
        $known = array_flip(array_map(fn ($c) => implode("\0", $c), $baseCycles));
        foreach ($set->variantGroups as $path => $group) {
            $at = [$group->origin, $group->pointer, $group->line];
            $params = ['group' => (string) $path];
            $key = $group->key();
            if (! Naming::isValidName($key) || $key === 'scheme' || $key === 'motion') {
                $issues[] = Issue::error('variant_group_invalid', sprintf('Group "%s" can\'t have variants: its key "%s" %s.', $path, $key, match ($key) {
                    'scheme' => 'is reserved for schemes',
                    'motion' => 'is reserved for motion presets ("motion:rise")',
                    default => 'isn\'t a valid name',
                }), $params, null, null, ...$at);
                continue;
            }
            if ($group->variants === []) {
                $issues[] = Issue::error('variant_group_empty', sprintf('Group "%s" declares variants but lists none.', $path), $params, null, null, ...$at);
                continue;
            }

            $names = array_keys($group->variants);
            $defaultAt = [$group->origin, $group->pointer === '' ? '' : substr($group->pointer, 0, (int) strrpos($group->pointer, '/')) . '/defaultVariant', $group->defaultLine];
            if ($group->defaultVariant === null) {
                $issues[] = Issue::error('variant_default_unknown', sprintf('Group "%s" has variants but no defaultVariant. Name the variant its tokens already are (one of %s).', $path, self::quoteList($names)), $params, null, null, ...$defaultAt);
            } elseif ($group->variant($group->defaultVariant) === null) {
                $issues[] = Issue::error('variant_default_unknown', sprintf('Group "%s" has defaultVariant "%s", but no variant with that name (it has %s).', $path, $group->defaultVariant, self::quoteList($names)), $params + ['variant' => $group->defaultVariant], null, null, ...$defaultAt);
            }

            $lower = [];
            foreach ($group->variants as $name => $variant) {
                $vAt = [$variant->origin, $variant->pointer, $variant->line];
                $vParams = $params + ['variant' => (string) $name];
                if (preg_match(Reference::VARIANT_NAME_PATTERN, (string) $name) !== 1) {
                    $issues[] = Issue::error('variant_name_invalid', sprintf('"%s" isn\'t a valid variant name for "%s": use lower-case letters, digits and "-" (a slug, e.g. "outline").', $name, $path), $vParams, null, null, ...$vAt);
                }
                $folded = strtolower((string) $name);
                if (isset($lower[$folded])) {
                    $issues[] = Issue::error('variant_name_duplicate', sprintf('Group "%s" has two variants named "%s".', $path, $folded), $vParams, null, null, ...$vAt);
                }
                $lower[$folded] = true;
                if ($name === $group->defaultVariant && $variant->overrides !== []) {
                    $issues[] = Issue::error('variant_default_overrides', sprintf('"%s" is the default variant of "%s", so it is the group\'s own values and can\'t have overrides. Change the tokens themselves, or make another variant the default.', $name, $path), $vParams, null, null, ...$vAt);
                }
                foreach ($variant->overrides as $override) {
                    $issue = $this->variantOverrideIssue($set, $group, $variant, $override);
                    if ($issue !== null) {
                        $issues[] = $issue;
                    }
                }
                foreach (DependencyGraph::withOverrides($set, $variant->overrides)->cycles() as $cycle) {
                    if (! isset($known[implode("\0", $cycle)])) {
                        $issues[] = Issue::error('variant_cycle', sprintf('Variant "%s" creates a loop: %s.', $group->ref((string) $name), implode(' → ', [...$cycle, $cycle[0]])), $vParams + ['path' => $cycle], $cycle[0], null, ...$vAt);
                    }
                }
            }

            // A scheme may not override a token the variants change: the variant's value has to
            // win inside a variant element, and the scheme's outside, whatever the nesting.
            $changed = array_flip(VariantScope::changed($set, $group));
            foreach ($set->schemes as $scheme) {
                foreach ($scheme->overrides as $token => $override) {
                    if (isset($changed[$token]) && $set->has((string) $token)) {
                        $issues[] = Issue::error(
                            'variant_scheme_conflict',
                            sprintf('Scheme "%s" overrides "%s", which the variants of "%s" change. Override the token it refers to instead (schemes set semantic colours; variants pick between them).', $scheme->name, $token, $path),
                            $params + ['scheme' => $scheme->name],
                            (string) $token,
                            $scheme->name,
                            $override->origin,
                            $override->pointer,
                            $override->line,
                        );
                    }
                }
            }
        }

        return $issues;
    }

    private function variantOverrideIssue(TokenSet $set, VariantGroup $group, Variant $variant, SchemeOverride $override): ?Issue
    {
        $at = [$override->origin, $override->pointer, $override->line];
        $token = $override->token;
        $ref = $group->ref($variant->name);
        $params = ['group' => $group->group, 'variant' => $variant->name];

        if (! $group->owns($token)) {
            return Issue::error('variant_override_outside', sprintf('Variant "%s" overrides "%s", which isn\'t in "%s". A variant can only change its own group\'s tokens.', $ref, $token, $group->group), $params, $token, null, ...$at);
        }
        if (! $set->has($token)) {
            return Issue::error('variant_unknown_token', sprintf('Variant "%s" overrides "%s", which doesn\'t exist.', $ref, $token), $params, $token, null, ...$at);
        }
        if ($this->resolver->typeOf($set, $token) === TokenType::Typography) {
            return Issue::error('variant_type_unsupported', sprintf('Variant "%s" overrides the typography token "%s". Variants can\'t change typography composites yet; give the group a font-size or font-weight token instead.', $ref, $token), $params, $token, null, ...$at);
        }
        $problem = $this->overrideProblem($set, $override);

        return $problem === null ? null : Issue::error(
            'variant_value_invalid',
            sprintf('Variant "%s" gives "%s" an invalid value: %s.', $ref, $token, $problem[0]),
            ['reason' => $problem[0]] + $problem[1] + $params,
            $token,
            null,
            ...$at,
        );
    }

    /** @return list<Issue> */
    private function renameIssues(TokenSet $set): array
    {
        $issues = [];
        foreach ($set->renames as $from => $rename) {
            $at = [$rename->origin, $rename->pointer, $rename->line];
            if (! $set->has($rename->to) && ! isset($set->renames[$rename->to])) {
                $issues[] = Issue::error('rename_target_missing', sprintf('"%s" is renamed to "%s", which doesn\'t exist.', $from, $rename->to), ['from' => $from, 'to' => $rename->to], $from, null, ...$at);
            }
            if ($set->has($from)) {
                $issues[] = Issue::warning('rename_source_still_defined', sprintf('"%s" is renamed to "%s" but is still defined. References to it use the old token; remove it to finish the rename.', $from, $rename->to), ['from' => $from, 'to' => $rename->to], $from, null, ...$at);
            }
        }

        return $issues;
    }

    /** @return list<Issue> */
    private function collisionIssues(TokenSet $set, string $prefix): array
    {
        $byCss = [];
        foreach ($set->tokens as $name => $token) {
            if ($token->type === TokenType::Unknown || ! Naming::isValidName($name)) {
                continue;
            }
            foreach ($this->cssNamesOf($set, $name, $prefix) as $css) {
                $byCss[$css][] = $token;
            }
        }

        $issues = [];
        foreach ($byCss as $css => $tokens) {
            if (count($tokens) < 2) {
                continue;
            }
            $names = array_map(fn ($t) => $t->name, $tokens);
            $second = $tokens[1];
            $issues[] = Issue::error(
                'css_name_collision',
                sprintf('%s all compile to %s. Rename one of them.', self::quoteList($names), $css),
                ['css' => $css, 'tokens' => $names],
                $second->name,
                null,
                $second->origin,
                $second->pointer,
                $second->line,
            );
        }

        return $issues;
    }

    /**
     * Assets (1.4.0): names, value forms, scheme swaps of assets that don't exist, and asset
     * variables that would collide with a token's. File existence is the platform's to check:
     * core has no webroot.
     *
     * @return list<Issue>
     */
    private function assetIssues(TokenSet $set, string $prefix): array
    {
        $issues = [];
        $byCss = [];
        foreach ($set->assets as $name => $asset) {
            $at = [$asset->origin, $asset->pointer, $asset->line];
            if (! Asset::isValidName($name)) {
                $issues[] = Issue::error('asset_name_invalid', sprintf('"%s" isn\'t a valid asset name. Use lowercase letters, digits and "-", starting with a letter; dots group ("logo.reversed").', $name), ['asset' => $name], null, null, ...$at);
                continue;
            }
            if (! Asset::isValidValue($asset->value)) {
                $issues[] = Issue::error('asset_value_invalid', sprintf('Asset "%s" must be a site path starting with "/" or an https:// URL, without spaces%s.', $name, is_string($asset->value) ? sprintf(' ("%s" isn\'t)', $asset->value) : ''), ['asset' => $name], null, null, ...$at);
            }
            if ($asset->label !== null && $asset->alt === null) {
                $issues[] = Issue::warning('asset_alt_missing', sprintf('Asset "%s" has no alt text. Add "alt", or "alt": "" if it\'s decorative.', $name), ['asset' => $name], null, null, ...$at);
            }
            $byCss[Asset::cssName($name, $prefix)] = $name;
        }

        $schemeNames = array_keys($set->schemes);
        sort($schemeNames);
        foreach ($schemeNames as $schemeName) {
            foreach ($set->schemes[$schemeName]->assets as $name => $override) {
                $at = [$override->origin, $override->pointer, $override->line];
                if (! isset($set->assets[$name])) {
                    $issues[] = Issue::error('scheme_asset_unknown', sprintf('Scheme "%s" swaps the asset "%s", which isn\'t declared under $extensions.variflow.assets.', $schemeName, $name), ['asset' => $name], null, $schemeName, ...$at);
                    continue;
                }
                if (! Asset::isValidValue($override->value)) {
                    $issues[] = Issue::error('asset_value_invalid', sprintf('Scheme "%s"\'s file for asset "%s" must be a site path starting with "/" or an https:// URL, without spaces.', $schemeName, $name), ['asset' => $name], null, $schemeName, ...$at);
                }
            }
        }

        if ($byCss !== []) {
            foreach ($set->tokens as $tokenName => $token) {
                if ($token->type === TokenType::Unknown || ! Naming::isValidName($tokenName)) {
                    continue;
                }
                foreach ($this->cssNamesOf($set, $tokenName, $prefix) as $css) {
                    if (isset($byCss[$css])) {
                        $asset = $set->assets[$byCss[$css]];
                        $issues[] = Issue::error('css_name_collision', sprintf('Token "%s" and asset "%s" both compile to %s. Rename one of them.', $tokenName, $asset->name, $css), ['css' => $css, 'tokens' => [$tokenName], 'asset' => $asset->name], $tokenName, null, $token->origin, $token->pointer, $token->line);
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * Every CSS variable a token compiles to: one, or one per typography part.
     *
     * @return list<string>
     */
    public function cssNamesOf(TokenSet $set, string $name, string $prefix): array
    {
        $css = Naming::cssName($name, $prefix);
        $value = $set->get($name)?->value;
        if ($value instanceof CubicBezier && $value->spring !== null) {
            // A spring's settle time sits beside it (1.4.0).
            return [$css, $css . CssCompiler::SPRING_DURATION_SUFFIX];
        }
        if ($this->resolver->typeOf($set, $name) !== TokenType::Typography) {
            return [$css];
        }
        $resolved = $this->resolver->resolve($set, Reference::token($name));
        $parts = $resolved->value instanceof Typography ? array_keys($resolved->value->fields) : array_keys(Naming::TYPOGRAPHY_SUFFIXES);

        return array_map(fn ($part) => Naming::typographyVar($css, $part), $parts);
    }

    /**
     * @param array<string, true> $inCycle
     * @return list<Issue>
     */
    private function deriveIssues(TokenSet $set, array $inCycle): array
    {
        $issues = [];
        foreach ($set->tokens as $name => $token) {
            $derive = $token->derive;
            if ($derive === null || isset($inCycle[$name])) {
                continue;
            }
            $at = [$token->origin, $token->pointer . '/$extensions/variflow/derive', $token->line];
            $problems = $derive->problems();
            if ($token->type !== TokenType::Color) {
                array_unshift($problems, 'only colour tokens can be derived');
            }
            foreach ([$derive->fromName(), $derive->mixToken()] as $ref) {
                if ($ref === null) {
                    continue;
                }
                if (! $set->resolvesToToken($ref)) {
                    $problems[] = sprintf('"%s" doesn\'t exist', $ref);
                } elseif ($this->resolver->typeOf($set, (string) $set->followRenames($ref)) !== TokenType::Color) {
                    $problems[] = sprintf('"%s" isn\'t a colour', $ref);
                }
            }

            if ($problems !== []) {
                $issues[] = Issue::error('derive_invalid', sprintf('Token "%s" has an invalid derived value: %s.', $name, implode('; ', $problems)), ['problems' => $problems], $name, null, ...$at);
                continue;
            }
            if ($this->resolver->resolve($set, Reference::token($name))->reason === ResolvedValue::UNSUPPORTED_SPACE) {
                $issues[] = Issue::warning('color_space_unsupported', sprintf('Token "%s" mixes a colour in a space Variflow can\'t calculate; it compiles, but has no value for contrast or the manifest.', $name), [], $name, null, ...$at);
            }
        }

        return $issues;
    }

    /**
     * Motion (1.4.0): a transition's references must be a duration and an easing; and two
     * warnings from docs/motion.md: long motion durations and slow springs.
     *
     * @param array<string, true> $inCycle
     * @return list<Issue>
     */
    private function motionIssues(TokenSet $set, array $inCycle): array
    {
        $issues = [];
        foreach ($set->tokens as $name => $token) {
            if (isset($inCycle[$name]) || ! $token->valid) {
                continue;
            }
            $at = [$token->origin, $token->pointer, $token->line];
            $value = $token->value;
            if ($value instanceof Transition) {
                foreach ($this->transitionProblems($set, $value) as $p) {
                    $issues[] = Issue::error('reference_type_mismatch', sprintf('Token "%s": %s.', $name, $p['message']), ['field' => $p['field'], 'target' => $p['target'], 'expected' => $p['expected'], 'actual' => $p['actual']], $name, null, ...$at);
                }
            }

            $duration = match (true) {
                $value instanceof Duration => $value,
                $value instanceof Transition && $value->duration instanceof Duration => $value->duration,
                default => null,
            };
            if ($duration !== null && str_starts_with($name, 'motion.')) {
                $ms = $duration->unit === 's' ? $duration->value * 1000 : $duration->value;
                if ($ms > 1000) {
                    $issues[] = Issue::warning('motion_duration_long', sprintf('Token "%s" is %s%s. Motion longer than 1s feels slow; keep motion durations to 1s or less.', $name, \BisonDigital\Variflow\Core\Compile\ValueSerializer::number($duration->value), $duration->unit), ['ms' => $ms], $name, null, ...$at);
                }
            }

            $easings = match (true) {
                $value instanceof CubicBezier => [$value],
                $value instanceof Transition && $value->timingFunction instanceof CubicBezier => [$value->timingFunction],
                default => [],
            };
            foreach ($easings as $easing) {
                if ($easing->spring === null) {
                    continue;
                }
                $settle = SpringSampler::settleMs($easing->spring);
                if ($settle > 1500) {
                    $issues[] = Issue::warning('spring_slow', sprintf('Token "%s" is a spring that settles after %ss. Springs that take longer than 1.5s feel slow; raise its stiffness or damping, or shorten it.', $name, rtrim(rtrim(sprintf('%.2F', $settle / 1000), '0'), '.')), ['settleMs' => $settle], $name, null, ...$at);
                }
            }
        }

        return $issues;
    }

    /**
     * A transition's references that point at the wrong type: its duration and delay must be
     * durations and its timing function an easing (cubicBezier).
     *
     * @return list<array{field: string, target: string, expected: string, actual: ?string, message: string}>
     */
    private function transitionProblems(TokenSet $set, Transition $transition): array
    {
        $out = [];
        foreach ($transition->fields() as $field => $part) {
            if (! $part instanceof Alias || ! $set->resolvesToToken($part->target)) {
                continue;
            }
            $expected = Transition::FIELDS[$field];
            $actual = $this->resolver->typeOf($set, (string) $set->followRenames($part->target));
            if ($actual !== null && $actual !== $expected) {
                $out[] = [
                    'field' => $field,
                    'target' => $part->target,
                    'expected' => $expected->value,
                    'actual' => $actual->value,
                    'message' => sprintf('its transition %s refers to "{%s}", which is a %s; it must be a %s', $field, $part->target, $actual->value, $expected->value),
                ];
            }
        }

        return $out;
    }

    /** @return list<Issue> */
    private function contrastResultIssues(TokenSet $set, ValidateOptions $options): array
    {
        $issues = [];
        foreach ((new ContrastChecker($this->resolver))->check($set) as $result) {
            $pair = $result->pair;
            $at = [$pair->origin, $pair->pointer, $pair->line];
            $where = ($result->scheme === null ? '' : sprintf(' in scheme "%s"', $result->scheme))
                . ($result->variant === null ? '' : sprintf(' with %s', $result->variant));
            $params = ['fg' => $pair->fg, 'bg' => $pair->bg, 'rule' => $pair->rule, 'scheme' => $result->scheme] + ($result->variant === null ? [] : ['variant' => $result->variant]);

            if ($result->status === ContrastResult::UNSUPPORTED) {
                $issues[] = Issue::warning('color_space_unsupported', sprintf('Contrast for %s on %s%s can\'t be calculated: a colour uses a space Variflow can\'t convert.', $pair->fg, $pair->bg, $where), $params, $pair->fg, $result->scheme, ...$at);
                continue;
            }
            if ($result->assumedBackdrop) {
                $issues[] = Issue::warning('contrast_assumed_backdrop', sprintf('%s is translucent%s; contrast for %s assumes it sits on %s.', $pair->bg, $where, $pair->fg, ContrastChecker::BACKDROP_TOKEN), $params, $pair->bg, $result->scheme, ...$at);
            }
            if ($result->status !== ContrastResult::FAIL) {
                continue;
            }
            $params += ['ratio' => $result->ratio, 'required' => $result->required()];
            $message = sprintf('%s on %s%s has contrast %.2f:1; %s needs %s:1.', $pair->fg, $pair->bg, $where, $result->ratio, $pair->rule, $pair->rule === 'text' ? '4.5' : '3');
            $text = $pair->rule === ContrastPair::RULE_TEXT;
            $unreadable = $text && $result->ratio < ContrastChecker::TEXT_UNREADABLE_BELOW;
            if ($unreadable && ! $options->contrastStrict) {
                $message .= sprintf(' Below %s:1 text can\'t be read, so this fails the build even with contrastStrict off.', ContrastChecker::TEXT_UNREADABLE_BELOW);
            }
            $issues[] = ($text && ($options->contrastStrict || $unreadable))
                ? Issue::error('contrast_text_fail', $message, $params, $pair->fg, $result->scheme, ...$at)
                : Issue::warning('contrast_low', $message, $params, $pair->fg, $result->scheme, ...$at);
        }

        return $issues;
    }

    /** @return list<Issue> */
    private function mapIssues(TokenSet $set, ValidateOptions $options): array
    {
        $issues = [];
        $planner = new MapPlanner($this->resolver);
        foreach ($options->maps as $i => $json) {
            try {
                $map = FrameworkMap::parse($json);
            } catch (\InvalidArgumentException $e) {
                $issues[] = Issue::error('map_invalid', sprintf('Framework map %d is invalid: %s', $i + 1, $e->getMessage()), ['map' => $i]);
                continue;
            }
            array_push($issues, ...$planner->plan($set, $map)->issues);
        }

        return $issues;
    }

    /** @return list<Issue> */
    private function contrastIssues(TokenSet $set): array
    {
        $issues = [];
        foreach ($set->contrastPairs as $pair) {
            $missing = array_values(array_filter([$pair->fg, $pair->bg], fn ($n) => ! $set->resolvesToToken($n)));
            if ($missing !== []) {
                $issues[] = Issue::warning(
                    'contrast_pair_unknown_token',
                    sprintf('Contrast pair %s on %s refers to %s, which doesn\'t exist; it will be skipped.', $pair->fg, $pair->bg, self::quoteList($missing)),
                    ['fg' => $pair->fg, 'bg' => $pair->bg, 'missing' => $missing],
                    null,
                    null,
                    $pair->origin,
                    $pair->pointer,
                    $pair->line,
                );
            }
        }

        return $issues;
    }

    /** @return list<Issue> */
    private function usageIssues(TokenSet $set, UsageProvider $usage): array
    {
        $issues = [];
        foreach (RemovedInUse::find($set, $usage) as $removed) {
            $issues[] = $this->removedInUse($removed['reference'], $removed['count']);
        }

        $counts = $usage->directCounts();
        ksort($counts, SORT_STRING);
        foreach ($counts as $reference => $count) {
            $token = is_int($count) && $count > 0 ? $set->get((string) $reference) : null;
            if ($token === null || ! $token->isDeprecated()) {
                continue;
            }
            $issues[] = Issue::warning(
                'deprecated_in_use',
                sprintf('"%s" is deprecated and used %d %s in content.', $token->name, $count, $count === 1 ? 'time' : 'times'),
                ['count' => $count, 'deprecated' => $token->deprecated],
                $token->name,
                null,
                $token->origin,
                $token->pointer,
                $token->line,
            );
        }

        return $issues;
    }

    private function removedInUse(string $reference, int $count): Issue
    {
        return Issue::error(
            'removed_in_use',
            sprintf('"%s" is used %d %s in content but no longer exists. Restore it, or add a rename to its replacement.', $reference, $count, $count === 1 ? 'time' : 'times'),
            ['count' => $count, 'reference' => $reference],
            $reference,
        );
    }

    /** @param list<string> $cycle */
    private function cycleIssue(TokenSet $set, array $cycle, string $code, ?Scheme $scheme): Issue
    {
        $first = $set->get($cycle[0]);
        $rename = $set->renames[$cycle[0]] ?? null;
        $path = implode(' → ', [...$cycle, $cycle[0]]);
        $message = $scheme === null
            ? sprintf('Tokens refer to each other in a loop: %s.', $path)
            : sprintf('Scheme "%s" creates a loop: %s.', $scheme->name, $path);

        return Issue::error(
            $code,
            $message,
            ['path' => $cycle],
            $cycle[0],
            $scheme?->name,
            $first?->origin ?? $rename?->origin,
            $first?->pointer ?? $rename?->pointer ?? '',
            $first?->line ?? $rename?->line,
        );
    }

    /** @param list<string> $names */
    private static function quoteList(array $names): string
    {
        return implode(', ', array_map(fn ($n) => '"' . $n . '"', $names));
    }
}
