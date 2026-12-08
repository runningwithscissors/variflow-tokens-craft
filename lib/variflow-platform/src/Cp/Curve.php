<?php

namespace BisonDigital\Variflow\Platform\Cp;

use BisonDigital\Variflow\Core\Motion\Bezier;
use BisonDigital\Variflow\Core\Motion\LinearEasing;

/**
 * An easing drawn as a small graph (1.4.0): time across, progress up, in a 100 × 100 box with
 * room for overshoot. The CP's token browser and detail, and the picker, draw it as an inline
 * SVG path; a dot can run along it with the easing itself (CSS only: one element moves across
 * linearly, the dot inside it moves up with the easing).
 */
final class Curve
{
    private const PAD = 8;
    private const SIZE = 84;

    /**
     * @return array{d: string, easing: string, y0: float, y1: float, spring: bool}|null the SVG path, the CSS easing, where progress 0 and 1 sit (% from the bottom); null when it isn't an easing
     */
    public static function of(mixed $css): ?array
    {
        $easing = self::easing($css);
        if ($easing === null) {
            return null;
        }
        if (str_starts_with($easing, 'cubic-bezier(')) {
            $p = array_map('floatval', explode(',', substr($easing, 13, -1)));
            if (count($p) !== 4) {
                return null;
            }
            [$lo, $hi] = [min(0.0, $p[1], $p[3]), max(1.0, $p[1], $p[3])];
            $pt = fn (float $x, float $y) => self::x($x) . ',' . self::y($y, $lo, $hi);
            $d = 'M' . $pt(0, 0) . ' C' . $pt($p[0], $p[1]) . ' ' . $pt($p[2], $p[3]) . ' ' . $pt(1, 1);

            return ['d' => $d, 'easing' => $easing, 'y0' => self::level(0, $lo, $hi), 'y1' => self::level(1, $lo, $hi), 'spring' => false];
        }
        $points = LinearEasing::parse($easing);
        if ($points === null) {
            return null;
        }
        $ys = array_column($points, 1);
        [$lo, $hi] = [min(0.0, ...$ys), max(1.0, ...$ys)];
        $d = '';
        foreach ($points as $i => [$x, $y]) {
            $d .= ($i === 0 ? 'M' : ' L') . self::x($x) . ',' . self::y($y, $lo, $hi);
        }

        return ['d' => $d, 'easing' => $easing, 'y0' => self::level(0, $lo, $hi), 'y1' => self::level(1, $lo, $hi), 'spring' => true];
    }

    /**
     * A CSS easing that's safe in a style attribute: cubic-bezier() or linear() with numbers,
     * percentages, commas and spaces only; a keyword becomes its cubic-bezier().
     */
    public static function easing(mixed $css): ?string
    {
        if (! is_string($css)) {
            return null;
        }
        $css = strtolower(trim($css));
        if (isset(Bezier::KEYWORDS[$css])) {
            return 'cubic-bezier(' . implode(', ', array_map(fn ($n) => rtrim(rtrim(sprintf('%.3F', $n), '0'), '.') ?: '0', Bezier::KEYWORDS[$css])) . ')';
        }
        if (strlen($css) > 2000 || preg_match('/^(cubic-bezier|linear)\([0-9.,%\s+-]+\)$/', $css) !== 1) {
            return null;
        }

        return $css;
    }

    private static function x(float $x): string
    {
        return self::num(self::PAD + $x * self::SIZE);
    }

    private static function y(float $y, float $lo, float $hi): string
    {
        return self::num(100 - self::PAD - ($y - $lo) / ($hi - $lo) * self::SIZE);
    }

    /** Progress $y's height as a % from the bottom of the box. */
    private static function level(float $y, float $lo, float $hi): float
    {
        return round(self::PAD + ($y - $lo) / ($hi - $lo) * self::SIZE, 2);
    }

    private static function num(float $n): string
    {
        $s = rtrim(rtrim(sprintf('%.2F', $n), '0'), '.');

        return $s === '-0' || $s === '' ? '0' : $s;
    }
}
