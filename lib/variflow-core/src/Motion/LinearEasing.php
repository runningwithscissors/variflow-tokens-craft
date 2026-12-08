<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

/**
 * Reads a CSS linear() easing (1.4.0): "linear(0, 0.25 10%, 0.5 30% 40%, 1)". Points without a
 * position are spread evenly between their neighbours, as CSS does.
 */
final class LinearEasing
{
    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?';

    /** @return list<array{0: float, 1: float}>|null [time 0–1, value] in time order; null when it isn't a linear() */
    public static function parse(string $css): ?array
    {
        if (preg_match('/^\s*linear\(\s*(.*?)\s*\)\s*$/is', $css, $m) !== 1 || trim($m[1]) === '') {
            return null;
        }
        $stops = [];
        foreach (explode(',', $m[1]) as $part) {
            $words = preg_split('/\s+/', trim($part)) ?: [];
            if ($words === [] || count($words) > 3 || preg_match('/^' . self::NUMBER . '$/i', $words[0]) !== 1) {
                return null;
            }
            $positions = [];
            foreach (array_slice($words, 1) as $w) {
                if (preg_match('/^(' . self::NUMBER . ')%$/i', $w, $pm) !== 1) {
                    return null;
                }
                $positions[] = (float) $pm[1] / 100;
            }
            if ($positions === []) {
                $stops[] = [null, (float) $words[0]];
            }
            foreach ($positions as $p) {
                $stops[] = [$p, (float) $words[0]];
            }
        }
        if (count($stops) < 2) {
            return null;
        }
        // CSS: the first defaults to 0, the last to 1, a position never goes back, and runs of
        // missing positions are spread evenly.
        $n = count($stops);
        $stops[0][0] ??= 0.0;
        $stops[$n - 1][0] ??= 1.0;
        $max = 0.0;
        foreach ($stops as $i => $s) {
            if ($s[0] !== null) {
                $stops[$i][0] = $max = max($max, $s[0]);
            }
        }
        for ($i = 1; $i < $n - 1; $i++) {
            if ($stops[$i][0] !== null) {
                continue;
            }
            $j = $i;
            while ($stops[$j][0] === null) {
                $j++;
            }
            $from = (float) $stops[$i - 1][0];
            $to = (float) $stops[$j][0];
            for ($k = $i; $k < $j; $k++) {
                $stops[$k][0] = $from + ($to - $from) * ($k - $i + 1) / ($j - $i + 1);
            }
        }

        return array_map(fn ($s) => [(float) $s[0], $s[1]], $stops);
    }

    /** @param list<array{0: float, 1: float}> $points */
    public static function valueAt(array $points, float $x): float
    {
        $first = $points[0];
        if ($x <= $first[0]) {
            return $first[1];
        }
        for ($i = 1, $n = count($points); $i < $n; $i++) {
            [$x1, $y1] = $points[$i];
            [$x0, $y0] = $points[$i - 1];
            if ($x <= $x1) {
                return $x1 == $x0 ? $y1 : $y0 + ($y1 - $y0) * ($x - $x0) / ($x1 - $x0);
            }
        }

        return $points[count($points) - 1][1];
    }
}
