<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Resolve;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Scheme;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Variant;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Model\Value\Derive;
use BisonDigital\Variflow\Core\Model\Value\Raw;
use BisonDigital\Variflow\Core\Model\Value\Value;
use BisonDigital\Variflow\Core\Parser\ValueParser;

/**
 * Resolves a token or scheme reference to its final value, following aliases, nested aliases
 * in composites, renames and (optionally) one scheme's overrides.
 *
 * Overrides are looked up at every step, so a token that aliases an overridden token picks up
 * the scheme's value too.
 */
final class Resolver
{
    private ValueParser $values;

    public function __construct(?ValueParser $values = null)
    {
        $this->values = $values ?? new ValueParser();
    }

    public function resolve(TokenSet $set, Reference $reference, ?string $scheme = null): ResolvedValue
    {
        if ($reference->isScheme) {
            return $this->resolveScheme($set, $reference->name);
        }
        if ($reference->isVariant) {
            return $this->resolveVariant($set, $reference->name, $scheme);
        }
        if ($reference->isMotion) {
            // A motion preset (1.5.0) has no value of its own: it resolves when the file has it.
            return $set->hasMotionPreset($reference->name)
                ? new ResolvedValue($reference->toString(), true, null, null, [], null, $scheme)
                : ResolvedValue::fail($reference->toString(), ResolvedValue::MISSING, [$reference->toString()], $scheme);
        }

        $schemeModel = null;
        if ($scheme !== null) {
            $schemeModel = $set->scheme($scheme);
            if ($schemeModel === null) {
                return ResolvedValue::fail($reference->toString(), ResolvedValue::UNKNOWN_SCHEME, [$reference->name], $scheme);
            }
        }

        return $this->resolveName($set, $reference->name, $schemeModel, []);
    }

    /**
     * Resolve a token in a scheme with component variants applied (1.3.0). A variant's overrides
     * win over the scheme's (the validator keeps them apart: a scheme can't override what a
     * variant changes). With no variants this is resolve().
     *
     * @param list<Variant> $variants
     */
    public function resolveWithVariants(TokenSet $set, string $token, ?string $scheme, array $variants): ResolvedValue
    {
        if ($variants === []) {
            return $this->resolve($set, Reference::token($token), $scheme);
        }
        $schemeModel = null;
        if ($scheme !== null) {
            $schemeModel = $set->scheme($scheme);
            if ($schemeModel === null) {
                return ResolvedValue::fail($token, ResolvedValue::UNKNOWN_SCHEME, [$token], $scheme);
            }
        }

        $r = $this->resolveName($set, $token, self::overlay($schemeModel, $variants), []);

        return $scheme !== null ? $r : new ResolvedValue($r->reference, $r->resolved, $r->value, $r->type, $r->chain, $r->reason, null, $r->overrides, $r->missing);
    }

    /**
     * A scheme with variants' overrides laid over it, for resolving. Keeps the scheme's name
     * (null-named overlays report no scheme).
     *
     * @param list<Variant> $variants
     */
    public static function overlay(?Scheme $scheme, array $variants): Scheme
    {
        $overrides = $scheme?->overrides ?? [];
        foreach ($variants as $variant) {
            $overrides = array_merge($overrides, $variant->overrides);
        }

        return new Scheme($scheme?->name ?? '', $scheme?->label ?? '', null, $overrides, $scheme?->origin ?? \BisonDigital\Variflow\Core\Model\Origin::Site, $scheme?->pointer ?? '');
    }

    /**
     * The token's type: declared, or inherited from its alias target (in the base set).
     */
    public function typeOf(TokenSet $set, string $name): ?TokenType
    {
        $token = $set->get($name);
        if ($token?->type !== null) {
            return $token->type;
        }

        return $this->resolveName($set, $name, null, [])->type;
    }

    /**
     * @param list<string>        $chain
     * @param array<string, true> $active
     */
    private function resolveDerived(TokenSet $set, string $name, Derive $derive, array $chain, ?Scheme $scheme, array $active, ?TokenType $type): ResolvedValue
    {
        $schemeName = $scheme?->name;
        if ($derive->problems() !== []) {
            return ResolvedValue::fail($name, ResolvedValue::INVALID_VALUE, $chain, $schemeName, end($chain) ?: $name);
        }

        $from = $this->colorOf($set, (string) $derive->fromName(), $scheme, $active);
        if (! $from instanceof Color) {
            return ResolvedValue::fail($name, $from->reason ?? ResolvedValue::INVALID_VALUE, $chain, $schemeName, $from->missing ?? $derive->fromName());
        }

        $mix = match (true) {
            $derive->mixKeyword() === 'black' => ColorMath::black(),
            $derive->mixKeyword() === 'white' => ColorMath::white(),
            $derive->mixKeyword() === 'transparent' => ColorMath::transparent(),
            $derive->mixHex() !== null => $this->values->parse(TokenType::Color, $derive->mixHex())->value,
            default => $this->colorOf($set, (string) $derive->mixToken(), $scheme, $active),
        };
        if (! $mix instanceof Color) {
            return ResolvedValue::fail($name, $mix?->reason ?? ResolvedValue::INVALID_VALUE, $chain, $schemeName, $mix?->missing ?? $derive->mixToken());
        }

        $mixed = ColorMath::mix($from, $mix, $derive->amountValue(), $derive->spaceValue());
        if ($mixed === null) {
            return ResolvedValue::fail($name, ResolvedValue::UNSUPPORTED_SPACE, $chain, $schemeName);
        }

        return new ResolvedValue($name, true, $mixed, $type ?? TokenType::Color, $chain, null, $schemeName);
    }

    /**
     * The resolved colour of a token, or the failed resolution (a non-colour is invalid).
     *
     * @param array<string, true> $active
     */
    private function colorOf(TokenSet $set, string $name, ?Scheme $scheme, array $active): Color|ResolvedValue
    {
        $resolved = $this->resolveName($set, $name, $scheme, $active);
        if ($resolved->resolved && $resolved->value instanceof Color) {
            return $resolved->value;
        }
        if ($resolved->resolved) {
            return ResolvedValue::fail($name, ResolvedValue::INVALID_VALUE, $resolved->chain, $scheme?->name, $name);
        }

        return $resolved;
    }

    /**
     * A variant reference ("button:outline"): resolved when the group has that variant, with each
     * token the group's variants change resolved under it (in $scheme, or the base).
     */
    private function resolveVariant(TokenSet $set, string $reference, ?string $scheme): ResolvedValue
    {
        $found = $set->variant($reference);
        if ($found === null) {
            return ResolvedValue::fail($reference, ResolvedValue::MISSING, [$reference], $scheme, $reference);
        }
        if ($scheme !== null && $set->scheme($scheme) === null) {
            return ResolvedValue::fail($reference, ResolvedValue::UNKNOWN_SCHEME, [$reference], $scheme);
        }
        [$group, $variant] = $found;
        $overrides = [];
        $allResolved = true;
        foreach (\BisonDigital\Variflow\Core\Variant\VariantScope::changed($set, $group) as $token) {
            if (! $set->has($token)) {
                continue;
            }
            $overrides[$token] = $this->resolveWithVariants($set, $token, $scheme, [$variant]);
            $allResolved = $allResolved && $overrides[$token]->resolved;
        }

        return new ResolvedValue($reference, $allResolved, null, null, [], $allResolved ? null : ResolvedValue::INVALID_VALUE, $scheme, $overrides);
    }

    private function resolveScheme(TokenSet $set, string $name): ResolvedValue
    {
        $scheme = $set->scheme($name);
        $reference = Reference::SCHEME_PREFIX . $name;
        if ($scheme === null) {
            return ResolvedValue::fail($reference, ResolvedValue::UNKNOWN_SCHEME, [], $name);
        }

        $overrides = [];
        $allResolved = true;
        foreach (array_keys($scheme->overrides) as $token) {
            $overrides[$token] = $this->resolveName($set, $token, $scheme, []);
            $allResolved = $allResolved && $overrides[$token]->resolved;
        }

        return new ResolvedValue($reference, $allResolved, null, null, [], $allResolved ? null : ResolvedValue::INVALID_VALUE, $name, $overrides);
    }

    /**
     * @param array<string, true> $active names being resolved further up the stack (cycle guard)
     */
    private function resolveName(TokenSet $set, string $name, ?Scheme $scheme, array $active): ResolvedValue
    {
        $chain = [$name];
        $current = $name;
        $schemeName = $scheme?->name;
        $declaredType = $set->get($name)?->type;

        while (true) {
            if (isset($active[$current])) {
                return ResolvedValue::fail($name, ResolvedValue::CYCLE, $chain, $schemeName, $current);
            }
            $active[$current] = true;

            $token = $set->get($current);
            if ($token === null) {
                $rename = $set->renames[$current] ?? null;
                if ($rename === null) {
                    return ResolvedValue::fail($name, ResolvedValue::MISSING, $chain, $schemeName, $current);
                }
                $current = $rename->to;
                $chain[] = $current;
                continue;
            }

            $override = $scheme?->override($current);
            if ($override !== null) {
                $type = $token->type ?? $this->resolveName($set, $current, null, [])->type;
                if ($type === null) {
                    // Untyped token: only an alias override can be followed.
                    $target = is_string($override->raw) ? Reference::aliasTarget($override->raw) : null;
                    if ($target === null) {
                        return ResolvedValue::fail($name, ResolvedValue::TYPE_MISSING, $chain, $schemeName);
                    }
                    $value = new Alias($target);
                } else {
                    $parsed = $this->values->parseField($type, $override->raw);
                    if (! $parsed->isValid()) {
                        return ResolvedValue::fail($name, ResolvedValue::INVALID_VALUE, $chain, $schemeName, $current);
                    }
                    $value = $parsed->value;
                }
            } else {
                if (! $token->valid) {
                    return ResolvedValue::fail($name, ResolvedValue::INVALID_VALUE, $chain, $schemeName, $current, $token->type);
                }
                if ($token->derive !== null) {
                    return $this->resolveDerived($set, $name, $token->derive, $chain, $scheme, $active, $declaredType ?? $token->type);
                }
                if ($token->type === TokenType::Unknown) {
                    return new ResolvedValue($name, false, $token->value, TokenType::Unknown, $chain, ResolvedValue::UNSUPPORTED_TYPE, $schemeName);
                }
                $value = $token->value;
                if ($token->type === null && $value instanceof Raw) {
                    return ResolvedValue::fail($name, ResolvedValue::TYPE_MISSING, $chain, $schemeName, $current);
                }
            }

            if ($value instanceof Alias) {
                $current = $value->target;
                $chain[] = $current;
                continue;
            }

            // Literal (possibly composite): resolve nested aliases.
            $failure = null;
            $resolved = $value->map(function (Value $field) use ($set, $scheme, $active, &$failure): Value {
                if (! $field instanceof Alias || $failure !== null) {
                    return $field;
                }
                $inner = $this->resolveName($set, $field->target, $scheme, $active);
                if (! $inner->resolved || $inner->value === null) {
                    $failure = $inner;

                    return $field;
                }

                return $inner->value;
            });
            if ($failure !== null) {
                return ResolvedValue::fail($name, (string) $failure->reason, $chain, $schemeName, $failure->missing);
            }

            return new ResolvedValue($name, true, $resolved, $declaredType ?? $token->type, $chain, null, $schemeName);
        }
    }
}
