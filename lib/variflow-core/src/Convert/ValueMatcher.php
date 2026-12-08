<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Convert;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Import\NamedColors;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Parser\ValueParser;

/**
 * Matches the distinct values a field holds against the tokens (or schemes) it will allow, for
 * field conversion. Pure: the add-on hands it the stored values and the field's choices.
 *
 * Bands:
 *   Exact        the token's name or reference, its label, its value as text, or a colour within
 *                ΔE 0.5, or a dimension of the same size
 *   High         a colour within ΔE 2
 *   Medium       a colour within ΔE 5 (shown with "check")
 *   Low          anything further, or a value that matches no choice by name
 *   No value     empty
 *   Unparseable  a reference to something that isn't an allowed token (var(--brand)), or a value
 *                that isn't a colour or size when the field only allows colours and sizes
 *
 * ΔE is the OKLab distance × 100 (ColorMath::deltaEOk). Ties go to the alphabetically first ref.
 */
final class ValueMatcher
{
    public const EXACT_MAX = 0.5;
    public const HIGH_MAX = 2.0;
    public const MEDIUM_MAX = 5.0;

    /** Root font size for rem → px. */
    private const REM = 16.0;

    private readonly ValueParser $parser;

    public function __construct(?ValueParser $parser = null)
    {
        $this->parser = $parser ?? new ValueParser();
    }

    /**
     * @param list<string>               $values  distinct stored values (trimmed here)
     * @param list<array<string, mixed>> $choices each: ref, label, type (a token type, or "scheme"), value (string|null)
     * @param string                     $mode    "token" or "scheme"
     * @param string                     $prefix  the CSS variable prefix, for var(--prefix-…)
     * @return list<ValueMatch> one per value, in the same order
     */
    public function match(array $values, array $choices, string $mode = 'token', string $prefix = 'vf'): array
    {
        $choices = $this->prepare($choices, $mode, $prefix);

        return array_map(fn ($v) => $this->one(trim((string) $v), $choices), array_values($values));
    }

    /**
     * Choices sorted by ref, with their colour or size read once.
     *
     * @param list<array<string, mixed>> $choices
     * @return list<array<string, mixed>>
     */
    private function prepare(array $choices, string $mode, string $prefix): array
    {
        $out = [];
        foreach ($choices as $c) {
            $ref = (string) ($c['ref'] ?? '');
            if ($ref === '') {
                continue;
            }
            $type = $mode === 'scheme' ? 'scheme' : (string) ($c['type'] ?? '');
            $value = is_string($c['value'] ?? null) ? trim($c['value']) : null;
            $names = [strtolower($ref)];
            if ($mode === 'scheme' && str_starts_with($ref, 'scheme:')) {
                $names[] = strtolower(substr($ref, 7));
            }
            $css = null;
            if ($mode !== 'scheme') {
                try {
                    $css = Naming::cssName($ref, $prefix);
                } catch (\InvalidArgumentException) {
                    $css = null;
                }
            }
            $out[] = [
                'ref' => $ref,
                'names' => $names,
                'label' => strtolower(trim((string) ($c['label'] ?? ''))),
                'type' => $type,
                'value' => $value,
                'css' => $css,
                'color' => $type === 'color' && $value !== null ? $this->color($value) : null,
                'px' => $type === 'dimension' && $value !== null ? $this->px($value) : null,
            ];
        }
        usort($out, fn ($a, $b) => strcmp($a['ref'], $b['ref']));

        return $out;
    }

    /** @param list<array<string, mixed>> $choices */
    private function one(string $value, array $choices): ValueMatch
    {
        if ($value === '') {
            return new ValueMatch($value, null, ValueMatch::EMPTY);
        }
        $lower = strtolower($value);

        // A reference to an allowed token: its name, {name} or var(--prefix-name).
        foreach ($choices as $c) {
            if ($value === $c['ref']) {
                return new ValueMatch($value, $c['ref'], ValueMatch::EXACT);
            }
        }
        foreach ($choices as $c) {
            if (in_array($lower, $c['names'], true)) {
                return new ValueMatch($value, $c['ref'], ValueMatch::EXACT, null, null, ValueMatch::NOTE_CASE);
            }
        }
        if (preg_match('/^\{\s*([^{}]+?)\s*\}$/', $value, $m) === 1) {
            foreach ($choices as $c) {
                if (in_array(strtolower($m[1]), $c['names'], true)) {
                    return new ValueMatch($value, $c['ref'], ValueMatch::EXACT, null, null, ValueMatch::NOTE_REFERENCE);
                }
            }

            return new ValueMatch($value, null, ValueMatch::UNPARSEABLE);
        }
        if (preg_match('/^var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,.*)?\)$/s', $value, $m) === 1) {
            foreach ($choices as $c) {
                if ($c['css'] !== null && strtolower($m[1]) === $c['css']) {
                    return new ValueMatch($value, $c['ref'], ValueMatch::EXACT, null, null, ValueMatch::NOTE_REFERENCE);
                }
            }

            return new ValueMatch($value, null, ValueMatch::UNPARSEABLE);
        }

        // The label, or the value as text ("Dark", "700", "16px").
        foreach ($choices as $c) {
            if ($c['label'] !== '' && $lower === $c['label']) {
                return new ValueMatch($value, $c['ref'], ValueMatch::EXACT);
            }
        }
        foreach ($choices as $c) {
            if ($c['value'] !== null && $lower === strtolower($c['value'])) {
                return new ValueMatch($value, $c['ref'], ValueMatch::EXACT, null, null, $value === $c['value'] ? null : ValueMatch::NOTE_CASE);
            }
        }

        $color = $this->color($value);
        if ($color !== null) {
            return $this->nearestColor($value, $color, $choices);
        }
        $px = $this->px($value);
        if ($px !== null) {
            return $this->nearestSize($value, $px, $choices);
        }

        // Plain text that names nothing. In a field of only colours and sizes it can't be read at all.
        foreach ($choices as $c) {
            if (! in_array($c['type'], ['color', 'dimension'], true)) {
                return new ValueMatch($value, null, ValueMatch::LOW);
            }
        }

        return new ValueMatch($value, null, $choices === [] ? ValueMatch::LOW : ValueMatch::UNPARSEABLE);
    }

    /** @param list<array<string, mixed>> $choices */
    private function nearestColor(string $value, Color $color, array $choices): ValueMatch
    {
        $best = null;
        $bestDistance = INF;
        foreach ($choices as $c) {
            if ($c['color'] === null) {
                continue;
            }
            $d = ColorMath::deltaEOk($color, $c['color']);
            // Strictly less: the alphabetically first ref keeps a tie.
            if ($d !== null && $d < $bestDistance - 1e-9) {
                $best = $c;
                $bestDistance = $d;
            }
        }
        if ($best === null) {
            return new ValueMatch($value, null, ValueMatch::LOW);
        }
        $confidence = match (true) {
            $bestDistance <= self::EXACT_MAX => ValueMatch::EXACT,
            $bestDistance <= self::HIGH_MAX => ValueMatch::HIGH,
            $bestDistance <= self::MEDIUM_MAX => ValueMatch::MEDIUM,
            default => ValueMatch::LOW,
        };
        $note = null;
        if ($confidence === ValueMatch::EXACT && $this->sameColour($color, $best['color'])) {
            $note = ValueMatch::NOTE_SAME_COLOUR;
        }

        return new ValueMatch($value, $best['ref'], $confidence, $bestDistance, 'deltaE', $note);
    }

    /** @param list<array<string, mixed>> $choices */
    private function nearestSize(string $value, float $px, array $choices): ValueMatch
    {
        $best = null;
        $bestDistance = INF;
        foreach ($choices as $c) {
            if ($c['px'] === null) {
                continue;
            }
            $d = abs($px - $c['px']);
            if ($d < $bestDistance - 1e-9) {
                $best = $c;
                $bestDistance = $d;
            }
        }
        if ($best === null) {
            return new ValueMatch($value, null, ValueMatch::LOW);
        }
        if ($bestDistance < 1e-6) {
            return new ValueMatch($value, $best['ref'], ValueMatch::EXACT, 0.0, 'px', ValueMatch::NOTE_SAME_SIZE);
        }

        return new ValueMatch($value, $best['ref'], ValueMatch::LOW, $bestDistance, 'px');
    }

    /** The same 8-bit colour and alpha: rgb(30, 36, 32) and #1E2420. */
    private function sameColour(Color $a, Color $b): bool
    {
        $ra = ColorMath::toSrgba($a);
        $rb = ColorMath::toSrgba($b);
        if ($ra === null || $rb === null) {
            return false;
        }

        return ColorMath::fromSrgba($ra)->hex === ColorMath::fromSrgba($rb)->hex && abs($ra[3] - $rb[3]) < 0.002;
    }

    private function color(string $value): ?Color
    {
        $lower = strtolower(trim($value));
        if (isset(NamedColors::HEX[$lower])) {
            $lower = NamedColors::HEX[$lower];
        }
        if (preg_match('/^#[0-9a-f]+$/', $lower) !== 1 && preg_match('/^(rgba?|hsla?|oklch)\(/', $lower) !== 1) {
            return null;
        }
        $parsed = $this->parser->parse(TokenType::Color, $lower);
        if (! $parsed->isValid() || ! $parsed->value instanceof Color || ! ColorMath::supports($parsed->value)) {
            return null;
        }

        return $parsed->value;
    }

    /** px for "16px", "1rem", "0"; null otherwise. */
    private function px(string $value): ?float
    {
        if (preg_match('/^(-?(?:\d+\.?\d*|\.\d+))(px|rem)?$/i', trim($value), $m) !== 1) {
            return null;
        }
        $n = (float) $m[1];
        $unit = strtolower($m[2] ?? '');
        if ($unit === '' && $n !== 0.0) {
            return null;
        }

        return $unit === 'rem' ? $n * self::REM : $n;
    }
}
