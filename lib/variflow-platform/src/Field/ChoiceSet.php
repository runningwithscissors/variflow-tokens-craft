<?php

namespace BisonDigital\Variflow\Platform\Field;

/**
 * What a field offers: from the live manifest, through the field's filters. A choice's `ref` is
 * what gets stored: "scheme:dark", "color.surface.inverse", (1.3.0) "button:outline" or (1.5.0)
 * "motion:rise".
 */
final class ChoiceSet
{
    /** @param list<array<string, mixed>> $choices */
    private function __construct(public readonly array $choices)
    {
    }

    /**
     * @param bool $hideDeprecated apply the field's hide-deprecated setting (false = everything resolvable)
     */
    public static function for(FieldSettings $settings, ManifestView $manifest, bool $hideDeprecated = true): self
    {
        $hide = $hideDeprecated && $settings->hideDeprecated;

        return new self(match (true) {
            $settings->isScheme() => self::schemes($settings, $manifest, $hide),
            $settings->isVariant() => self::variants($settings, $manifest),
            $settings->isMotion() => self::motions($settings, $manifest),
            default => self::tokens($settings, $manifest, $hide),
        });
    }

    public function has(string $ref): bool
    {
        return $this->find($ref) !== null;
    }

    /** @return array<string, mixed>|null */
    public function find(string $ref): ?array
    {
        foreach ($this->choices as $choice) {
            if ($choice['ref'] === $ref) {
                return $choice;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->choices);
    }

    /** @return list<array<string, mixed>> */
    private static function schemes(FieldSettings $settings, ManifestView $manifest, bool $hideDeprecated): array
    {
        $out = [];
        foreach ($manifest->schemes() as $name => $scheme) {
            if ($settings->allowedSchemes !== null && ! in_array($name, $settings->allowedSchemes, true)) {
                continue;
            }
            $choice = self::schemeChoice($manifest, $name);
            if ($hideDeprecated && $choice['deprecated']) {
                continue;
            }
            $out[] = $choice;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function schemeChoice(ManifestView $manifest, string $name): array
    {
        $scheme = $manifest->scheme($name);
        $preview = ['kind' => 'scheme'];
        $colours = $manifest->schemeColours($name);
        foreach (['surface', 'text', 'muted', 'action'] as $key) {
            $preview[$key] = $colours[$key];
        }
        $hint = $scheme['description'] ?? null;

        // The token format can't retire a scheme yet; a manifest that says so is honoured.
        $replacement = is_string($scheme['replacement'] ?? null) ? 'scheme:' . $scheme['replacement'] : null;

        return ['ref' => 'scheme:' . $name, 'label' => (string) ($scheme['label'] ?? ucfirst($name)), 'hint' => is_string($hint) && $hint !== '' ? $hint : null, 'deprecated' => (bool) ($scheme['deprecated'] ?? false), 'replacement' => $replacement, 'preview' => $preview];
    }

    /** @return list<array<string, mixed>> the configured group's variants, in file order */
    private static function variants(FieldSettings $settings, ManifestView $manifest): array
    {
        $group = $settings->component === '' ? null : $manifest->variantGroup($settings->component);
        $out = [];
        foreach ($group['variants'] ?? [] as $variant) {
            $out[] = self::variantChoice($manifest, $group, $variant);
        }

        return $out;
    }

    /**
     * A variant as a choice. Its preview draws the component in the variant's colours, as :root
     * shows them: the page surface behind a chip with the variant's fill, edge and label colour,
     * and its shadow when the group has one.
     *
     * @param array<string, mixed> $group
     * @param array<string, mixed> $variant
     * @return array<string, mixed>
     */
    public static function variantChoice(ManifestView $manifest, array $group, array $variant): array
    {
        $hint = $variant['description'] ?? null;

        return [
            'ref' => (string) $variant['ref'],
            'label' => (string) $variant['label'],
            'hint' => is_string($hint) && $hint !== '' ? $hint : null,
            'deprecated' => false,
            'replacement' => null,
            'preview' => self::variantPreview($manifest, $group, $variant),
        ];
    }

    /** @return list<array<string, mixed>> the token file's motion presets (1.5.0), of the field's kind, in file order */
    private static function motions(FieldSettings $settings, ManifestView $manifest): array
    {
        $out = [];
        foreach ($manifest->motionPresets() as $preset) {
            if ($settings->motionKind === '' || $preset['kind'] === $settings->motionKind) {
                $out[] = self::motionChoice($preset);
            }
        }

        return $out;
    }

    /**
     * A motion preset as a choice (1.5.0). Its preview is what a card plays on hover, ending on
     * the resting state: an entrance's start (opacity, translate, scale), an interaction's hover
     * and press states, with the duration, delay and easing, all resolved at the root.
     *
     * @param array<string, mixed> $preset
     * @return array<string, mixed>
     */
    public static function motionChoice(array $preset): array
    {
        $hint = $preset['description'] ?? null;

        return [
            'ref' => 'motion:' . $preset['name'],
            'label' => (string) $preset['label'],
            'hint' => is_string($hint) && $hint !== '' ? $hint : null,
            'deprecated' => false,
            'replacement' => null,
            'preview' => self::motionPreview($preset),
        ];
    }

    /**
     * @param array<string, mixed> $preset
     * @return array<string, mixed>
     */
    public static function motionPreview(array $preset): array
    {
        $p = is_array($preset['preview'] ?? null) ? $preset['preview'] : [];
        $out = ['kind' => 'motion', 'motion' => (string) $preset['kind'], 'duration' => $p['duration'] ?? null, 'delay' => $p['delay'] ?? null, 'easing' => $p['easing'] ?? null];
        if ($preset['kind'] === 'entrance') {
            $out['from'] = array_filter(['opacity' => $p['opacity'] ?? null, 'translate' => $p['translate'] ?? null, 'scale' => $p['scale'] ?? null], fn ($v) => $v !== null);
        } else {
            foreach (['hover', 'press'] as $state) {
                if (is_array($p[$state] ?? null)) {
                    $out[$state] = $p[$state];
                }
            }
        }

        return $out;
    }

    /** Token-name endings that say which part of a component a colour paints. */
    private const VARIANT_ROLES = [
        'fill' => ['background', 'bg', 'fill', 'surface'],
        'text' => ['text', 'label', 'foreground', 'fg', 'color', 'icon'],
        'border' => ['border', 'edge', 'outline', 'stroke'],
    ];

    /**
     * @param array<string, mixed> $group
     * @param array<string, mixed> $variant
     * @return array<string, mixed>
     */
    public static function variantPreview(ManifestView $manifest, array $group, array $variant): array
    {
        $preview = ['kind' => 'variant', 'surface' => $manifest->schemeColours(null)['surface'], 'fill' => null, 'text' => null, 'border' => null, 'shadow' => null];
        $values = is_array($variant['values'] ?? null) ? $variant['values'] : [];
        // The group's tokens, in manifest order: the variant's value where it changes one, else the
        // token's own. The first match for a role wins.
        foreach ($manifest->tokens() as $name => $token) {
            if (! str_starts_with((string) $name, $group['group'] . '.')) {
                continue;
            }
            $value = $values[$name]['root'] ?? $token['values']['root'] ?? null;
            if (! is_string($value)) {
                continue;
            }
            $last = strtolower((string) substr((string) $name, (int) strrpos((string) $name, '.') + 1));
            if ($token['type'] === 'shadow') {
                $preview['shadow'] ??= str_contains($last, 'hover') ? null : $value;
                continue;
            }
            if ($token['type'] !== 'color' || preg_match('/(hover|pressed|active|focus|disabled)/', $last) === 1) {
                continue;
            }
            foreach (self::VARIANT_ROLES as $role => $words) {
                if ($preview[$role] === null && in_array($last, $words, true)) {
                    $preview[$role] = $value;
                }
            }
        }
        $preview['fill'] ??= $preview['surface'];

        return $preview;
    }

    /**
     * An explicit list in its own order; otherwise the token file's order (1.3.0; older builds
     * keep the manifest's, by name). Hidden tokens (1.3.0) are never offered.
     *
     * @return list<array<string, mixed>>
     */
    private static function tokens(FieldSettings $settings, ManifestView $manifest, bool $hideDeprecated): array
    {
        if ($settings->explicit !== []) {
            $names = array_map([$manifest, 'follow'], $settings->explicit);
        } else {
            $names = array_keys($manifest->tokens());
            $position = array_map(fn ($t) => is_int($t['position'] ?? null) ? $t['position'] : PHP_INT_MAX, $manifest->tokens());
            usort($names, fn ($a, $b) => $position[$a] <=> $position[$b]);
        }
        $out = [];
        foreach (array_values(array_unique($names)) as $name) {
            $token = $manifest->token($name);
            if ($token === null || ! empty($token['hidden'])) {
                continue;
            }
            if ($settings->explicit === [] && ! self::passes($settings, $token)) {
                continue;
            }
            if ($hideDeprecated && $token['deprecated']) {
                continue;
            }
            $out[] = self::tokenChoice($manifest, $token);
        }

        return $out;
    }

    /**
     * A token as a choice. `hidden` (1.3.0) is only there, and true, for a hidden token: one a
     * picker shows only because it's the saved value.
     *
     * @param array<string, mixed> $token
     */
    public static function tokenChoice(ManifestView $manifest, array $token): array
    {
        return [
            'ref' => $token['name'],
            'label' => (string) $token['label'],
            'deprecated' => (bool) $token['deprecated'],
            'replacement' => $token['deprecated'] ? $manifest->replacementFor($token['name']) : null,
            'preview' => self::preview((string) $token['type'], $token['values']['root'] ?? null, (string) $token['name']),
        ] + (empty($token['hidden']) ? [] : ['hidden' => true]);
    }

    /** @param array<string, mixed> $token */
    private static function passes(FieldSettings $settings, array $token): bool
    {
        if ($settings->tiers !== [] && ! in_array($token['tier'], $settings->tiers, true)) {
            return false;
        }
        if ($settings->types !== [] && ! in_array($token['type'], $settings->types, true)) {
            return false;
        }
        if ($settings->groups !== []) {
            foreach ($settings->groups as $group) {
                if ($token['name'] === $group || str_starts_with($token['name'], rtrim($group, '.') . '.')) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * What the picker draws. Dimensions say whether they're a radius (drawn as a corner) or a
     * length (drawn as a bar).
     *
     * @return array<string, mixed>
     */
    public static function preview(string $type, mixed $value, string $name = ''): array
    {
        return match ($type) {
            'color' => ['kind' => 'color', 'value' => $value],
            'dimension' => ['kind' => 'dimension', 'value' => $value, 'shape' => preg_match('/(^|\.)radius(\.|$)/', $name) === 1 ? 'radius' : 'length'],
            'typography' => ['kind' => 'typography', 'parts' => is_array($value) ? $value : []],
            'cubicBezier', 'transition' => self::curvePreview($type, $value),
            default => ['kind' => 'text', 'value' => is_string($value) ? $value : null],
        };
    }

    /**
     * An easing's curve (1.4.0): the SVG path the picker draws. A transition draws its easing.
     *
     * @return array<string, mixed>
     */
    private static function curvePreview(string $type, mixed $value): array
    {
        $easing = $value;
        if ($type === 'transition' && is_string($value) && preg_match('/((?:cubic-bezier|linear)\([^)]*\))/i', $value, $m) === 1) {
            $easing = $m[1];
        }
        $curve = \BisonDigital\Variflow\Platform\Cp\Curve::of($easing);

        return $curve === null
            ? ['kind' => 'text', 'value' => is_string($value) ? \BisonDigital\Variflow\Platform\Cp\Preview::text($value) : null]
            : ['kind' => 'curve', 'd' => $curve['d'], 'value' => \BisonDigital\Variflow\Platform\Cp\Preview::text($value)];
    }
}
