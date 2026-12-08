<?php

namespace BisonDigital\Variflow\Platform\Cp;

/**
 * What the CP draws for a token value: a colour square, a length bar, a radius corner, "Aa" in a
 * typeface, a shadow tile, an easing's curve or a duration's bar (1.4.0), or short text. Values
 * come from the live manifest and end up in style attributes, so every CSS value passes css()
 * (or Curve::easing()) first.
 */
final class Preview
{
    /**
     * @param array<string, mixed> $token a manifest token
     * @param mixed                $value a manifest value (defaults to the token's :root value)
     * @return array<string, mixed> kind + what the view needs; "text" is always set
     */
    public static function of(array $token, mixed $value = null): array
    {
        $isRoot = $value === null || $value === ($token['values']['root'] ?? null);
        $value ??= $token['values']['root'] ?? null;
        $type = (string) ($token['type'] ?? '');
        $text = self::text($value);

        switch ($type) {
            case 'color':
                $css = self::css($value);

                return $css === null ? ['kind' => 'text', 'text' => $text] : ['kind' => 'color', 'css' => $css, 'text' => $text];
            case 'dimension':
                $px = self::px($value);
                if ($px === null) {
                    return ['kind' => 'text', 'text' => $text];
                }
                $radius = preg_match('/(^|\.)radius(\.|$)/', (string) ($token['name'] ?? '')) === 1;

                return ['kind' => $radius ? 'radius' : 'length', 'px' => $px, 'text' => $text];
            case 'shadow':
                $css = self::css($value);

                return $css === null ? ['kind' => 'text', 'text' => $text] : ['kind' => 'shadow', 'css' => $css, 'text' => $text];
            case 'typography':
                $parts = is_array($value) ? $value : [];

                return ['kind' => 'type', 'family' => self::css($parts['fontFamily'] ?? null), 'weight' => self::css($parts['fontWeight'] ?? null), 'text' => $text];
            case 'fontFamily':
                return ['kind' => 'type', 'family' => self::css($value), 'weight' => null, 'text' => $text];
            case 'fontWeight':
                return ['kind' => 'type', 'family' => null, 'weight' => self::css($value), 'text' => $text];
            case 'duration':
                $ms = self::ms($value);

                return $ms === null ? ['kind' => 'text', 'text' => $text] : ['kind' => 'duration', 'ms' => $ms, 'text' => $text];
            case 'cubicBezier':
                return self::easingPreview($value, $isRoot ? ($token['motion'] ?? null) : null, $text);
            case 'transition':
                return self::transitionPreview($value, $isRoot ? ($token['motion'] ?? null) : null, $text);
            default:
                return ['kind' => 'text', 'text' => $text];
        }
    }

    /** Milliseconds for "150ms" or "0.2s", else null. */
    public static function ms(mixed $value): ?float
    {
        if (! is_string($value) || preg_match('/^\s*(-?\d*\.?\d+)(ms|s)\s*$/i', $value, $m) !== 1) {
            return null;
        }

        return strtolower($m[2]) === 's' ? (float) $m[1] * 1000 : (float) $m[1];
    }

    /**
     * An easing's curve. A spring's dot runs for its settle time; a plain curve's for 600ms.
     *
     * @param array<string, mixed>|null $motion the manifest's motion entry, for the root value
     * @return array<string, mixed>
     */
    private static function easingPreview(mixed $value, ?array $motion, string $text): array
    {
        $curve = Curve::of($value);
        if ($curve === null) {
            return ['kind' => 'text', 'text' => $text];
        }
        $settle = is_int($motion['settleMs'] ?? null) ? $motion['settleMs'] : null;
        $caption = $settle !== null ? sprintf('Spring · settles in %dms', $settle) : ($curve['spring'] ? 'linear()' : $text);

        return ['kind' => 'curve', 'ms' => $settle ?? 600, 'settleMs' => $settle, 'caption' => $caption, 'text' => $text] + $curve;
    }

    /**
     * A transition: its easing's curve, run for its duration, and "150ms · Enter · 0ms".
     *
     * @param array<string, mixed>|null $motion
     * @return array<string, mixed>
     */
    private static function transitionPreview(mixed $value, ?array $motion, string $text): array
    {
        if (! is_string($value) || preg_match('/^\s*(\S+)\s+((?:cubic-bezier|linear)\([^)]*\))\s+(\S+)\s*$/i', $value, $m) !== 1) {
            return ['kind' => 'text', 'text' => $text];
        }
        $curve = Curve::of($m[2]);
        $duration = self::ms($m[1]);
        if ($curve === null || $duration === null) {
            return ['kind' => 'text', 'text' => $text];
        }
        $ref = is_string($motion['easingToken'] ?? null) ? $motion['easingToken'] : null;
        $settle = is_int($motion['easing']['settleMs'] ?? null) ? $motion['easing']['settleMs'] : null;
        $caption = sprintf('%s · %s · %s', $m[1], self::easingName($m[2], $ref, $settle !== null || $curve['spring']), $m[3]);

        return ['kind' => 'curve', 'ms' => $duration > 0 ? $duration : 600, 'settleMs' => $settle, 'caption' => $caption, 'text' => $caption] + $curve;
    }

    /** "Enter" for {motion.easing.enter}, "Ease out" for the keyword's curve, else "Spring" or "Custom". */
    private static function easingName(string $css, ?string $ref, bool $spring): string
    {
        if ($ref !== null) {
            $last = substr($ref, (int) strrpos('.' . $ref, '.'));

            return ucfirst(str_replace(['-', '_'], ' ', $last));
        }
        foreach (\BisonDigital\Variflow\Core\Motion\Bezier::KEYWORDS as $keyword => $points) {
            if (Curve::easing($keyword) === Curve::easing($css)) {
                return ucfirst(str_replace('-', ' ', $keyword));
            }
        }

        return $spring ? 'Spring' : 'Custom';
    }

    /** One line for a value: typography as "Inter 400 · 1rem/1.5"; a linear() easing shortened. */
    public static function text(mixed $value): string
    {
        if (is_array($value)) {
            if (isset($value['fontFamily']) || isset($value['fontSize'])) {
                $family = trim(explode(',', (string) ($value['fontFamily'] ?? ''))[0], " \"'");
                $size = (string) ($value['fontSize'] ?? '');
                $line = isset($value['lineHeight']) ? '/' . $value['lineHeight'] : '';

                return trim(sprintf('%s %s · %s%s', $family, $value['fontWeight'] ?? '', $size, $line), ' ·');
            }

            return implode(' ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '…', $value));
        }

        $text = is_scalar($value) ? (string) $value : '';

        // A spring's linear() runs to 40 points: "linear(…)" reads better in a list.
        return str_contains($text, 'linear(') ? (string) preg_replace('/linear\([^)]*\)/', 'linear(…)', $text) : $text;
    }

    /**
     * A CSS value that's safe inside a style attribute, or null. Rejects anything that could end
     * the declaration or load something: ; { } < > \ and url()/expression()/image functions.
     */
    public static function css(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = trim((string) $value);
        if ($value === '' || strlen($value) > 300 || preg_match('/[;{}<>\\\\]|url\s*\(|expression\s*\(|image\s*\(|@/i', $value) === 1) {
            return null;
        }

        return $value;
    }

    /** px for a length ("24px", "1.5rem", "1em" at 16px; "0"), else null. */
    public static function px(mixed $value): ?float
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        if (preg_match('/^\s*(-?\d*\.?\d+)\s*(px|rem|em)?\s*$/i', (string) $value, $m) !== 1) {
            return null;
        }
        $n = (float) $m[1];
        $unit = strtolower($m[2] ?? '');
        if ($unit === '' && $n != 0.0) {
            return null;
        }

        return $unit === 'rem' || $unit === 'em' ? $n * 16 : $n;
    }
}
