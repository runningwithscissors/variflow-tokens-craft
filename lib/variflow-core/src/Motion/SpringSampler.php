<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

use BisonDigital\Variflow\Core\Model\Value\Spring;

/**
 * Solves a damped spring from 0 to 1 (starting at rest) and samples it into a CSS linear()
 * easing (1.4.0).
 *
 * **Time-based springs** (duration and bounce, as Figma writes them) become stiffness and damping
 * with mass 1, as motion.dev does for `{ visualDuration, bounce }` (motion-dom,
 * `getSpringOptions()`; the same model as SwiftUI's `Spring(duration:bounce:)`):
 *
 *     ω₀ = 2π / (1.2 · duration)      stiffness = ω₀²
 *     ζ  = 1 − bounce                 damping   = 2 · ζ · ω₀
 *
 * motion.dev clamps ζ to 0.05–1. Figma's bounce also goes below 0 (slower than critically
 * damped); for those, ζ = 1 / (1 + bounce), as SwiftUI does, capped at 20.
 *
 * **Physics springs** keep their stiffness, damping and mass.
 *
 * Either way the curve runs until it settles: within 0.1% of rest, and staying there. That settle
 * time is the duration the linear() easing is meant for (the "-duration" property beside it).
 *
 * **Output:** the fewest points of a 200-step grid over the settle time that keep the linear()
 * within 0.5% of the solved spring (capped at 40, the tolerance relaxing in steps when it would
 * need more), values rounded to 4 decimals. The same spring always gives the same string: the
 * CSS hash depends on it.
 */
final class SpringSampler
{
    public const REST = 0.001;
    public const TOLERANCE = 0.005;
    public const MAX_POINTS = 40;
    public const MAX_SETTLE_MS = 10000;
    public const GRID = 200;

    /** @var array<string, array{settleMs: int, points: list<array{0: float, 1: float}>, linear: string}> */
    private static array $cache = [];

    /** @return array{0: float, 1: float, 2: float} stiffness, damping, mass */
    public static function physics(Spring $spring): array
    {
        if ($spring->isPhysics()) {
            return [(float) $spring->stiffness, (float) $spring->damping, (float) $spring->mass];
        }
        $seconds = max(0.001, (float) $spring->durationMs / 1000);
        $omega = 2 * M_PI / (1.2 * $seconds);
        $bounce = (float) $spring->bounce;
        $zeta = $bounce >= 0 ? max(0.05, min(1.0, 1 - $bounce)) : min(20.0, 1 / max(0.05, 1 + $bounce));

        return [$omega * $omega, 2 * $zeta * $omega, 1.0];
    }

    /** Settle time in whole milliseconds (at most MAX_SETTLE_MS). */
    public static function settleMs(Spring $spring): int
    {
        return self::solve($spring)['settleMs'];
    }

    /** The CSS linear() easing. */
    public static function linear(Spring $spring): string
    {
        return self::solve($spring)['linear'];
    }

    /** @return list<array{0: float, 1: float}> the chosen points: [time 0–1, value] */
    public static function points(Spring $spring): array
    {
        return self::solve($spring)['points'];
    }

    /** Position (0 → 1) at $t seconds of a spring released at 0 with no velocity. */
    public static function position(float $stiffness, float $damping, float $mass, float $t): float
    {
        $omega = sqrt($stiffness / $mass);
        $zeta = $damping / (2 * sqrt($stiffness * $mass));
        if ($zeta < 1) {
            $wd = $omega * sqrt(1 - $zeta * $zeta);
            $e = exp(-$zeta * $omega * $t) * (cos($wd * $t) + ($zeta * $omega / $wd) * sin($wd * $t));
        } elseif ($zeta == 1.0) {
            $e = exp(-$omega * $t) * (1 + $omega * $t);
        } else {
            $root = sqrt($zeta * $zeta - 1);
            $r1 = -$omega * ($zeta - $root);
            $r2 = -$omega * ($zeta + $root);
            $e = ($r2 * exp($r1 * $t) - $r1 * exp($r2 * $t)) / ($r2 - $r1);
        }

        return 1 - $e;
    }

    /** @return array{settleMs: int, points: list<array{0: float, 1: float}>, linear: string} */
    private static function solve(Spring $spring): array
    {
        [$k, $c, $m] = self::physics($spring);
        $key = sprintf('%.10F|%.10F|%.10F', $k, $c, $m);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        // Settle: the last millisecond the spring is 0.1% or more away from rest, plus one.
        $last = 0;
        for ($ms = 0; $ms <= self::MAX_SETTLE_MS; $ms++) {
            if (abs(1 - self::position($k, $c, $m, $ms / 1000)) >= self::REST) {
                $last = $ms;
            }
        }
        $settle = max(10, min(self::MAX_SETTLE_MS, $last + 1));

        $grid = [];
        for ($i = 0; $i <= self::GRID; $i++) {
            $grid[$i] = self::position($k, $c, $m, $settle / 1000 * $i / self::GRID);
        }
        $grid[0] = 0.0;
        $grid[self::GRID] = 1.0;

        $tolerance = self::TOLERANCE;
        do {
            $chosen = self::reduce($grid, $tolerance);
            $tolerance *= 1.25;
        } while (count($chosen) > self::MAX_POINTS);

        $points = [];
        $parts = [];
        $lastIndex = count($chosen) - 1;
        foreach ($chosen as $n => $i) {
            // sprintf, not round(): PHP 8.4 changed round(), and the CSS hash must not depend on
            // the PHP version.
            $value = (float) sprintf('%.4F', $grid[$i]);
            $time = $i / self::GRID;
            $points[] = [$time, $value];
            $v = self::number($value);
            $parts[] = ($n === 0 || $n === $lastIndex) ? $v : $v . ' ' . self::number((float) sprintf('%.2F', $time * 100)) . '%';
        }

        return self::$cache[$key] = ['settleMs' => $settle, 'points' => $points, 'linear' => 'linear(' . implode(', ', $parts) . ')'];
    }

    /**
     * Greedy: from each chosen point, reach as far along the grid as a straight line stays within
     * the tolerance of every sample it passes.
     *
     * @param array<int, float> $grid
     * @return list<int> grid indexes, first and last included
     */
    private static function reduce(array $grid, float $tolerance): array
    {
        $n = count($grid) - 1;
        $chosen = [0];
        $i = 0;
        while ($i < $n) {
            $best = $i + 1;
            for ($j = $i + 2; $j <= $n; $j++) {
                if (! self::fits($grid, $i, $j, $tolerance)) {
                    break;
                }
                $best = $j;
            }
            $chosen[] = $best;
            $i = $best;
        }

        return $chosen;
    }

    /** @param array<int, float> $grid */
    private static function fits(array $grid, int $i, int $j, float $tolerance): bool
    {
        $span = $j - $i;
        for ($k = $i + 1; $k < $j; $k++) {
            $line = $grid[$i] + ($grid[$j] - $grid[$i]) * ($k - $i) / $span;
            if (abs($line - $grid[$k]) > $tolerance) {
                return false;
            }
        }

        return true;
    }

    private static function number(float $n): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $n), '0'), '.');

        return ($s === '-0' || $s === '') ? '0' : $s;
    }
}
