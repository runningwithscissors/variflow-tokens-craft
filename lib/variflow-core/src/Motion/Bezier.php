<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

/**
 * Cubic Bézier easing maths (1.4.0): the CSS keywords, y for a given x, and the nearest fit to a
 * linear() easing, which has no Bézier equivalent.
 */
final class Bezier
{
    /** CSS's named easings as Bézier points. */
    public const KEYWORDS = [
        'linear' => [0.0, 0.0, 1.0, 1.0],
        'ease' => [0.25, 0.1, 0.25, 1.0],
        'ease-in' => [0.42, 0.0, 1.0, 1.0],
        'ease-out' => [0.0, 0.0, 0.58, 1.0],
        'ease-in-out' => [0.42, 0.0, 0.58, 1.0],
    ];

    /** The curve's progress at time $x (0–1). x1 and x2 must be within 0–1. */
    public static function y(float $x1, float $y1, float $x2, float $y2, float $x): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x >= 1) {
            return 1.0;
        }
        // x(t) is monotonic when x1, x2 are in 0–1: bisect for t.
        $lo = 0.0;
        $hi = 1.0;
        $t = $x;
        for ($i = 0; $i < 30; $i++) {
            $t = ($lo + $hi) / 2;
            $bx = self::cubic($x1, $x2, $t);
            if (abs($bx - $x) < 1e-7) {
                break;
            }
            if ($bx < $x) {
                $lo = $t;
            } else {
                $hi = $t;
            }
        }

        return self::cubic($y1, $y2, $t);
    }

    private static function cubic(float $p1, float $p2, float $t): float
    {
        $u = 1 - $t;

        return 3 * $u * $u * $t * $p1 + 3 * $u * $t * $t * $p2 + $t * $t * $t;
    }

    /**
     * The Bézier closest (least squares at 41 points) to an easing given as points, rounded to 3
     * decimals. Pattern search from the CSS keywords and an overshoot curve; deterministic.
     *
     * @param list<array{0: float, 1: float}> $points [time 0–1, value], in time order
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public static function fit(array $points): array
    {
        $xs = [];
        $ys = [];
        for ($i = 0; $i <= 40; $i++) {
            $xs[] = $i / 40;
            $ys[] = LinearEasing::valueAt($points, $i / 40);
        }
        // The curve drawn at 121 steps of t, read off at each x: fast enough to search with.
        $error = function (array $p) use ($xs, $ys): float {
            $bx = [];
            $by = [];
            for ($i = 0; $i <= 120; $i++) {
                $t = $i / 120;
                $bx[] = self::cubic($p[0], $p[2], $t);
                $by[] = self::cubic($p[1], $p[3], $t);
            }
            $sum = 0.0;
            $j = 0;
            foreach ($xs as $i => $x) {
                while ($j < 119 && $bx[$j + 1] < $x) {
                    $j++;
                }
                $span = $bx[$j + 1] - $bx[$j];
                $y = $span > 0 ? $by[$j] + ($by[$j + 1] - $by[$j]) * max(0.0, min(1.0, ($x - $bx[$j]) / $span)) : $by[$j];
                $d = $y - $ys[$i];
                $sum += $d * $d;
            }

            return $sum;
        };

        $starts = [...array_values(self::KEYWORDS), [0.3, 1.4, 0.6, 1.0], [0.2, 0.0, 0.0, 1.0]];
        $best = null;
        $bestError = INF;
        foreach ($starts as $start) {
            $p = $start;
            $e = $error($p);
            for ($step = 0.1; $step >= 0.001; $step /= 2) {
                $moved = true;
                while ($moved) {
                    $moved = false;
                    for ($axis = 0; $axis < 4; $axis++) {
                        foreach ([$step, -$step] as $delta) {
                            $q = $p;
                            $q[$axis] += $delta;
                            if ($axis % 2 === 0) {
                                $q[$axis] = max(0.0, min(1.0, $q[$axis]));
                            } else {
                                $q[$axis] = max(-2.0, min(3.0, $q[$axis]));
                            }
                            $qe = $error($q);
                            if ($qe < $e - 1e-12) {
                                $p = $q;
                                $e = $qe;
                                $moved = true;
                            }
                        }
                    }
                }
            }
            if ($e < $bestError - 1e-12) {
                $best = $p;
                $bestError = $e;
            }
        }

        // sprintf, not round(): the same answer on every PHP version (8.4 changed round()).
        return array_map(fn ($v) => (float) sprintf('%.3F', $v) + 0.0, $best ?? self::KEYWORDS['linear']);
    }
}
