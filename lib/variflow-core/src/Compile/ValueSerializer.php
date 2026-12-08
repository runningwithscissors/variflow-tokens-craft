<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Model\Value\CubicBezier;
use BisonDigital\Variflow\Core\Model\Value\Dimension;
use BisonDigital\Variflow\Core\Model\Value\Duration;
use BisonDigital\Variflow\Core\Model\Value\FontFamily;
use BisonDigital\Variflow\Core\Model\Value\FontWeight;
use BisonDigital\Variflow\Core\Model\Value\NumberValue;
use BisonDigital\Variflow\Core\Model\Value\Shadow;
use BisonDigital\Variflow\Core\Model\Value\ShadowLayer;
use BisonDigital\Variflow\Core\Model\Value\Transition;
use BisonDigital\Variflow\Core\Model\Value\Typography;
use BisonDigital\Variflow\Core\Model\Value\Value;
use BisonDigital\Variflow\Core\Motion\SpringSampler;

/**
 * Turns value objects into CSS. Nested aliases become whatever $alias returns (a var()).
 */
final class ValueSerializer
{
    public const GENERIC_FAMILIES = [
        'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif',
        'ui-sans-serif', 'ui-monospace', 'ui-rounded', 'emoji', 'math', 'fangsong', '-apple-system',
    ];

    private const CSS_WIDE = ['inherit', 'initial', 'unset', 'default', 'revert', 'revert-layer'];

    /**
     * @param callable(string, ?string): string|null $alias target name, typography part => CSS
     * @param bool $bezierOnly springs and linear() easings as their Bézier: the @supports fallback (1.4.0)
     * @return string|array<string, string> a typography value gives part => CSS
     */
    public function serialize(Value $value, ?callable $alias = null, bool $bezierOnly = false): string|array
    {
        $alias ??= fn (string $target, ?string $part) => '{' . $target . '}';

        return match (true) {
            $value instanceof Alias => $alias($value->target, null),
            $value instanceof Color => self::color($value),
            $value instanceof Dimension => self::number($value->value) . $value->unit,
            $value instanceof Duration => self::number($value->value) . $value->unit,
            $value instanceof NumberValue => self::number($value->value),
            $value instanceof FontWeight => self::number($value->weight),
            $value instanceof FontFamily => self::fontFamily($value),
            $value instanceof Shadow => implode(', ', array_map(fn (ShadowLayer $l) => $this->layer($l, $alias), $value->layers)),
            $value instanceof Typography => $this->typography($value, $alias),
            $value instanceof CubicBezier => self::easing($value, $bezierOnly),
            $value instanceof Transition => implode(' ', array_map(fn (Value $v) => (string) $this->serialize($v, $alias, $bezierOnly), [$value->duration, $value->timingFunction, $value->delay])),
            default => throw new \InvalidArgumentException(sprintf('Values of %s don\'t compile to CSS.', $value::class)),
        };
    }

    public static function color(Color $color): string
    {
        $c = array_map(fn ($v) => $v === 'none' ? 'none' : (float) $v, $color->components);
        $alpha = $color->alpha < 1 ? ' / ' . self::number($color->alpha) : '';

        if ($color->colorSpace === 'srgb') {
            $hex = '#' . implode('', array_map(fn ($v) => sprintf('%02x', (int) round(max(0.0, min(1.0, $v === 'none' ? 0.0 : $v)) * 255)), $c));

            return $color->alpha < 1 ? $hex . sprintf('%02x', (int) round(max(0.0, $color->alpha) * 255)) : $hex;
        }

        $n = fn ($v) => $v === 'none' ? 'none' : self::number($v);
        $pct = fn ($v) => $v === 'none' ? 'none' : self::number($v) . '%';

        return match ($color->colorSpace) {
            'hsl' => sprintf('hsl(%s %s %s%s)', $n($c[0]), $pct($c[1]), $pct($c[2]), $alpha),
            'hwb' => sprintf('hwb(%s %s %s%s)', $n($c[0]), $pct($c[1]), $pct($c[2]), $alpha),
            'oklch', 'oklab', 'lab', 'lch' => sprintf('%s(%s %s %s%s)', $color->colorSpace, $n($c[0]), $n($c[1]), $n($c[2]), $alpha),
            default => sprintf('color(%s %s %s %s%s)', $color->colorSpace, $n($c[0]), $n($c[1]), $n($c[2]), $alpha),
        };
    }

    /**
     * An easing: cubic-bezier(), or for a spring its sampled linear() and for an imported linear()
     * the original (1.4.0). With $bezierOnly, always the Bézier.
     */
    public static function easing(CubicBezier $easing, bool $bezierOnly = false): string
    {
        if (! $bezierOnly && $easing->spring !== null) {
            return SpringSampler::linear($easing->spring);
        }
        if (! $bezierOnly && $easing->linear !== null) {
            return $easing->linear;
        }

        return 'cubic-bezier(' . implode(', ', array_map([self::class, 'number'], $easing->points())) . ')';
    }

    /** Shortest stable decimal: up to 6 places, trailing zeros trimmed, no "-0". */
    public static function number(int|float $value): string
    {
        $s = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

        return ($s === '-0' || $s === '') ? '0' : $s;
    }

    public static function fontFamily(FontFamily $family): string
    {
        return implode(', ', array_map([self::class, 'familyName'], $family->families));
    }

    public static function familyName(string $name): string
    {
        $lower = strtolower($name);
        if (in_array($lower, self::GENERIC_FAMILIES, true)) {
            return $lower;
        }
        if (preg_match('/^-?[_a-zA-Z][_a-zA-Z0-9-]*$/', $name) === 1 && ! in_array($lower, self::CSS_WIDE, true)) {
            return $name;
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $name) . '"';
    }

    /** @param callable(string, ?string): string $alias */
    private function layer(ShadowLayer $layer, callable $alias): string
    {
        $parts = array_map(fn (Value $v) => (string) $this->serialize($v, $alias), [$layer->offsetX, $layer->offsetY, $layer->blur, $layer->spread, $layer->color]);

        return ($layer->inset ? 'inset ' : '') . implode(' ', $parts);
    }

    /**
     * @param callable(string, ?string): string $alias
     * @return array<string, string>
     */
    private function typography(Typography $typography, callable $alias): array
    {
        $out = [];
        foreach ($typography->fields as $part => $value) {
            $out[$part] = $value instanceof Alias ? $alias($value->target, $part) : (string) $this->serialize($value, $alias);
        }

        return $out;
    }
}
