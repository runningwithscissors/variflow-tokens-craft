<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Model\Value\Color;

/**
 * Solves for a color-mix() rule that reproduces a colour from its base in every scheme: a target
 * (black, white, transparent, or one colour per scheme), a space and a whole-percent amount.
 *
 * The amount is searched in whole percents (1–99), so the rule is checked after rounding; the fit
 * is the one with the smallest worst ΔE across the schemes (ColorMath::deltaEOk). A fit whose
 * alpha is off by more than ALPHA_TOLERANCE in any scheme doesn't count: ΔE composites over
 * white, which can hide a translucent colour.
 */
final class DeriveFit
{
    /**
     * ΔE (OK, × 100) a rule may be off by in its worst scheme. About the smallest difference anyone
     * notices side by side; 8-bit hex rounding in an export plus rounding the amount to a whole
     * percent add up to about 0.7, so a tighter limit would reject rules that were made consistently.
     */
    public const THRESHOLD = 1.0;
    public const ALPHA_TOLERANCE = 0.02;
    public const TARGETS = ['black', 'white', 'transparent'];
    /** Tried in this order; an equal fit keeps the earlier space. */
    public const SPACES = ['oklab', 'oklch', 'srgb'];

    public static function target(string $keyword): Color
    {
        return match ($keyword) {
            'white' => ColorMath::white(),
            'transparent' => ColorMath::transparent(),
            default => ColorMath::black(),
        };
    }

    /** How far apart two colours are for a fit: ΔE, or INF when their alpha differs. */
    public static function distance(Color $a, Color $b): float
    {
        if (abs($a->alpha - $b->alpha) > self::ALPHA_TOLERANCE) {
            return INF;
        }

        return ColorMath::deltaEOk($a, $b) ?? INF;
    }

    /**
     * The best whole-percent amount and space mixing each base toward its scheme's target.
     *
     * @param array<string, Color> $bases   scheme => base colour
     * @param array<string, Color> $values  scheme => the colour to reproduce
     * @param array<string, Color> $targets scheme => mix target
     * @return array{amount: int, space: string, worst: float}
     */
    public static function fit(array $bases, array $values, array $targets): array
    {
        $best = ['amount' => 0, 'space' => self::SPACES[0], 'worst' => INF];
        foreach (self::SPACES as $space) {
            for ($p = 1; $p <= 99; $p++) {
                $worst = 0.0;
                foreach ($values as $scheme => $value) {
                    $mixed = ColorMath::mix($bases[$scheme], $targets[$scheme], $p / 100, $space);
                    $worst = max($worst, $mixed === null ? INF : self::distance($mixed, $value));
                    if ($worst >= $best['worst']) {
                        break;
                    }
                }
                if ($worst < $best['worst']) {
                    $best = ['amount' => $p, 'space' => $space, 'worst' => $worst];
                }
            }
        }

        return $best;
    }

    /**
     * The best fit toward one keyword (black, white or transparent) in every scheme.
     *
     * @param array<string, Color> $bases
     * @param array<string, Color> $values
     * @return array{amount: int, space: string, worst: float, target: string}
     */
    public static function fixed(array $bases, array $values): array
    {
        $best = ['amount' => 0, 'space' => self::SPACES[0], 'worst' => INF, 'target' => self::TARGETS[0]];
        foreach (self::TARGETS as $keyword) {
            $targets = array_map(fn () => self::target($keyword), $values);
            $fit = self::fit($bases, $values, $targets);
            if ($fit['worst'] < $best['worst']) {
                $best = $fit + ['target' => $keyword];
            }
        }

        return $best;
    }

    /**
     * The best fit when each scheme may mix toward black or white: one amount and space, the
     * target picked per scheme.
     *
     * @param array<string, Color> $bases
     * @param array<string, Color> $values
     * @return array{amount: int, space: string, worst: float, assignment: array<string, string>}
     */
    public static function perScheme(array $bases, array $values): array
    {
        $black = ColorMath::black();
        $white = ColorMath::white();
        $best = ['amount' => 0, 'space' => self::SPACES[0], 'worst' => INF, 'assignment' => []];
        foreach (self::SPACES as $space) {
            for ($p = 1; $p <= 99; $p++) {
                $worst = 0.0;
                $assignment = [];
                foreach ($values as $scheme => $value) {
                    $toBlack = ColorMath::mix($bases[$scheme], $black, $p / 100, $space);
                    $toWhite = ColorMath::mix($bases[$scheme], $white, $p / 100, $space);
                    $dB = $toBlack === null ? INF : self::distance($toBlack, $value);
                    $dW = $toWhite === null ? INF : self::distance($toWhite, $value);
                    $assignment[$scheme] = $dB <= $dW ? 'black' : 'white';
                    $worst = max($worst, min($dB, $dW));
                    if ($worst >= $best['worst']) {
                        break;
                    }
                }
                if ($worst < $best['worst']) {
                    $best = ['amount' => $p, 'space' => $space, 'worst' => $worst, 'assignment' => $assignment];
                }
            }
        }

        return $best;
    }

    /**
     * Each scheme on its own: the best keyword, amount and space. Explains a non-fit whose
     * amounts differ between schemes.
     *
     * @param array<string, Color> $bases
     * @param array<string, Color> $values
     * @return array<string, array{amount: int, space: string, worst: float, target: string}>
     */
    public static function eachScheme(array $bases, array $values): array
    {
        $out = [];
        foreach ($values as $scheme => $value) {
            $out[$scheme] = self::fixed([$scheme => $bases[$scheme]], [$scheme => $value]);
        }

        return $out;
    }
}
