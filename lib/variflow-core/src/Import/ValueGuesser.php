<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Dimension;
use BisonDigital\Variflow\Core\Motion\Bezier;
use BisonDigital\Variflow\Core\Motion\LinearEasing;
use BisonDigital\Variflow\Core\Parser\ValueParser;

/**
 * Guesses a token type from a literal CSS value and writes it in DTCG object form.
 */
final class ValueGuesser
{
    private const NUMBER = '-?(?:\d+\.?\d*|\.\d+)';
    private const DIMENSION_HINTS = ['space', 'spacing', 'size', 'radius', 'width', 'height', 'gap', 'gutter', 'padding', 'margin', 'inset', 'offset'];

    public function __construct(private readonly ValueParser $parser = new ValueParser())
    {
    }

    /**
     * A guess may also carry (1.4.0):
     * - variflow: $extensions.variflow entries the token needs (an imported linear() easing);
     * - split: a transition shorthand that names a property or lists several transitions, as the
     *   first one's duration and easing guesses, which the importer makes separate tokens of.
     *
     * @return array{type: TokenType, value: mixed, confidence: string, variflow?: array<string, mixed>, split?: array<string, array<string, mixed>>}|array{reason: string}
     */
    public function guess(string $name, string $raw): array
    {
        $v = trim($raw);
        $lower = strtolower($v);
        $hints = explode('-', strtolower(ltrim($name, '-')));

        $color = $this->color($v);
        if ($color !== null) {
            return ['type' => TokenType::Color, 'value' => $color['value'], 'confidence' => $color['confidence']];
        }
        if (preg_match('/^(hwb|lab|lch|oklab|color|color-mix|light-dark)\(/i', $v) === 1) {
            return ['reason' => 'this colour format isn\'t imported'];
        }

        // Motion (1.4.0): easings and transition shorthands.
        if (preg_match('/^steps\(|^step-(start|end)$/i', $v) === 1) {
            return ['reason' => 'steps() easings aren\'t imported'];
        }
        $easing = $this->easing($v);
        if ($easing !== null) {
            return ['type' => TokenType::CubicBezier] + $easing;
        }
        $transition = $this->transition($v);
        if ($transition !== null) {
            return $transition;
        }

        if (preg_match('/^(' . self::NUMBER . ')(ms|s)$/i', $v, $m) === 1) {
            return ['type' => TokenType::Duration, 'value' => ['value' => $this->num($m[1]), 'unit' => strtolower($m[2])], 'confidence' => 'high'];
        }
        if (preg_match('/^(' . self::NUMBER . ')([a-z%]+)$/i', $v, $m) === 1) {
            $unit = strtolower($m[2]);
            if (in_array($unit, Dimension::STANDARD_UNITS, true) || in_array($unit, Dimension::OTHER_UNITS, true)) {
                return ['type' => TokenType::Dimension, 'value' => ['value' => $this->num($m[1]), 'unit' => $unit], 'confidence' => in_array($unit, Dimension::STANDARD_UNITS, true) ? 'high' : 'medium'];
            }

            return ['reason' => sprintf('"%s" isn\'t a CSS length unit', $unit)];
        }

        if (in_array('weight', $hints, true)) {
            if (preg_match('/^\d+$/', $v) === 1 && (int) $v >= 1 && (int) $v <= 1000) {
                return ['type' => TokenType::FontWeight, 'value' => (int) $v, 'confidence' => 'medium'];
            }
            if (isset(\BisonDigital\Variflow\Core\Model\Value\FontWeight::KEYWORDS[$lower])) {
                return ['type' => TokenType::FontWeight, 'value' => $lower, 'confidence' => 'medium'];
            }
        }

        if (preg_match('/^' . self::NUMBER . '$/', $v) === 1) {
            if ((float) $v === 0.0 && array_intersect($hints, self::DIMENSION_HINTS) !== []) {
                return ['type' => TokenType::Dimension, 'value' => ['value' => 0, 'unit' => 'px'], 'confidence' => 'medium'];
            }
            if ((float) $v === 0.0) {
                return ['type' => TokenType::Number, 'value' => 0, 'confidence' => 'low'];
            }

            return ['type' => TokenType::Number, 'value' => $this->num($v), 'confidence' => 'medium'];
        }

        $shadow = $this->shadow($v);
        if ($shadow !== null) {
            return ['type' => TokenType::Shadow, 'value' => $shadow, 'confidence' => 'medium'];
        }

        $families = $this->fontFamily($v, $hints);
        if ($families !== null) {
            return ['type' => TokenType::FontFamily, 'value' => $families, 'confidence' => 'medium'];
        }

        return ['reason' => 'the type couldn\'t be worked out'];
    }

    /**
     * Read a value as the type a person picked. Confidence is "manual": someone decided it.
     *
     * @return array{type: TokenType, value: mixed, confidence: string}|array{reason: string}
     */
    public function guessAs(TokenType $type, string $name, string $raw): array
    {
        $v = trim($raw);
        if (str_contains($v, 'var(')) {
            return ['reason' => 'it\'s built from other variables, so it can\'t be read as one value'];
        }
        $guess = $this->guess($name, $v);
        if (! isset($guess['reason']) && ! isset($guess['split']) && $guess['type'] === $type) {
            return ['confidence' => 'manual'] + $guess;
        }
        $ok = fn (mixed $value) => ['type' => $type, 'value' => $value, 'confidence' => 'manual'];
        $no = fn (string $what) => ['reason' => sprintf('"%s" can\'t be read as a %s', $v, $what)];

        switch ($type) {
            case TokenType::Color:
                $c = $this->color($v);

                return $c === null ? $no('colour') : $ok($c['value']);
            case TokenType::Dimension:
                if (preg_match('/^' . self::NUMBER . '$/', $v) === 1 && (float) $v === 0.0) {
                    return $ok(['value' => 0, 'unit' => 'px']);
                }
                if (preg_match('/^(' . self::NUMBER . ')([a-z%]+)$/i', $v, $m) === 1 && (in_array(strtolower($m[2]), Dimension::STANDARD_UNITS, true) || in_array(strtolower($m[2]), Dimension::OTHER_UNITS, true))) {
                    return $ok(['value' => $this->num($m[1]), 'unit' => strtolower($m[2])]);
                }

                return $no('dimension (a number with a CSS length unit)');
            case TokenType::Duration:
                return preg_match('/^(' . self::NUMBER . ')(ms|s)$/i', $v, $m) === 1 ? $ok(['value' => $this->num($m[1]), 'unit' => strtolower($m[2])]) : $no('duration (ms or s)');
            case TokenType::Number:
                return preg_match('/^' . self::NUMBER . '$/', $v) === 1 ? $ok($this->num($v)) : $no('number');
            case TokenType::FontWeight:
                if (preg_match('/^\d+$/', $v) === 1 && (int) $v >= 1 && (int) $v <= 1000) {
                    return $ok((int) $v);
                }

                return isset(\BisonDigital\Variflow\Core\Model\Value\FontWeight::KEYWORDS[strtolower($v)]) ? $ok(strtolower($v)) : $no('font weight (1–1000 or a keyword)');
            case TokenType::FontFamily:
                $families = $this->fontFamily($v, ['font', 'family']);
                if ($families === null && preg_match('/^-?[a-z_][a-z0-9_ -]*$/i', $v) === 1) {
                    $families = [trim($v)];
                }

                return $families === null ? $no('font family') : $ok($families);
            case TokenType::Shadow:
                $shadow = $this->shadow($v);

                return $shadow === null ? $no('shadow') : $ok($shadow);
            case TokenType::CubicBezier:
                $easing = $this->easing($v);

                return $easing === null ? $no('easing (cubic-bezier(), linear() or a keyword such as ease-out)') : ['type' => $type, 'confidence' => 'manual'] + $easing;
            case TokenType::Transition:
                $transition = $this->transition($v, true);

                return $transition === null ? $no('transition (a duration, an easing and a delay)') : ['confidence' => 'manual'] + $transition;
            default:
                return ['reason' => sprintf('a %s token can\'t be imported from one CSS value', $type->value)];
        }
    }

    /**
     * cubic-bezier(), a keyword (its standard Bézier) or linear(): the nearest-fit Bézier, with the
     * original kept in variflow.linear so it compiles back unchanged.
     *
     * @return array{value: list<float|int>, confidence: string, variflow?: array<string, mixed>}|null
     */
    public function easing(string $v): ?array
    {
        $lower = strtolower(trim($v));
        if (isset(Bezier::KEYWORDS[$lower])) {
            return ['value' => array_map(fn ($n) => $this->num((string) $n), Bezier::KEYWORDS[$lower]), 'confidence' => 'medium'];
        }
        if (str_starts_with($lower, 'cubic-bezier(')) {
            $parsed = $this->parser->parse(TokenType::CubicBezier, $lower);

            return $parsed->isValid() ? ['value' => array_map(fn ($n) => $this->num((string) $n), $parsed->value->points()), 'confidence' => 'high'] : null;
        }
        $points = LinearEasing::parse($lower);
        if ($points !== null && preg_match('/[;{}<>\\\\]/', $lower) !== 1) {
            $linear = 'linear(' . implode(', ', array_map('trim', explode(',', substr(trim(preg_replace('/\s+/', ' ', $lower)), 7, -1)))) . ')';

            return ['value' => Bezier::fit($points), 'confidence' => 'medium', 'variflow' => ['linear' => $linear]];
        }

        return null;
    }

    /**
     * A transition shorthand: "200ms ease-out 50ms". One with no property becomes a transition
     * token; one that names a property or lists several gives its first duration and easing as
     * "split" (unless $first, which reads the first transition as a token anyway).
     *
     * @return array<string, mixed>|null
     */
    private function transition(string $v, bool $first = false): ?array
    {
        $items = CssTokenizer::splitTopLevel($v, ',');
        $durations = [];
        $easing = null;
        $property = null;
        foreach ($this->words($items[0] ?? '') as $word) {
            if (preg_match('/^(' . self::NUMBER . ')(ms|s)$/i', $word, $m) === 1) {
                $durations[] = ['value' => $this->num($m[1]), 'unit' => strtolower($m[2])];
            } elseif ($easing === null && ($e = $this->easing($word)) !== null) {
                $easing = $e;
            } elseif ($property === null && preg_match('/^-?[a-z][a-z0-9-]*$/i', $word) === 1 && preg_match('/^(steps\(|step-)/i', $word) !== 1) {
                $property = strtolower($word);
            } else {
                return null;
            }
        }
        if ($durations === [] || count($durations) > 2 || (count($durations) === 1 && $easing === null && $property === null && count($items) === 1)) {
            // A lone duration is a duration token.
            return null;
        }
        $named = $property !== null && $property !== 'all';
        if (($named || count($items) > 1) && ! $first) {
            $split = ['duration' => ['type' => TokenType::Duration, 'value' => $durations[0], 'confidence' => 'medium']];
            if ($easing !== null) {
                $split['easing'] = ['type' => TokenType::CubicBezier] + $easing;
            }

            return ['type' => TokenType::Transition, 'value' => null, 'confidence' => 'medium', 'split' => $split, 'property' => $property, 'count' => count($items)];
        }
        $timing = $easing === null ? array_map(fn ($n) => $this->num((string) $n), Bezier::KEYWORDS['ease']) : $easing['value'];
        if (isset($easing['variflow'])) {
            $timing = ['$value' => $timing, '$extensions' => ['variflow' => $easing['variflow']]];
        }

        return ['type' => TokenType::Transition, 'value' => ['duration' => $durations[0], 'delay' => $durations[1] ?? ['value' => 0, 'unit' => 'ms'], 'timingFunction' => $timing], 'confidence' => 'medium'];
    }

    /** @return array{value: mixed, confidence: string}|null */
    public function color(string $v): ?array
    {
        $lower = strtolower(trim($v));
        if (preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $lower) === 1) {
            return ['value' => $lower, 'confidence' => 'high'];
        }
        if (isset(NamedColors::HEX[$lower])) {
            return ['value' => NamedColors::HEX[$lower], 'confidence' => 'medium'];
        }
        if (preg_match('/^(rgba?|hsla?|oklch)\(/', $lower) === 1) {
            $parsed = $this->parser->parse(TokenType::Color, $v);
            if ($parsed->isValid()) {
                $out = $parsed->value->toArray();
                unset($out['hex']);

                return ['value' => $out, 'confidence' => 'high'];
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>>|array<string, mixed>|null */
    private function shadow(string $v): ?array
    {
        $layers = [];
        foreach (CssTokenizer::splitTopLevel($v, ',') as $layer) {
            $parts = $this->words($layer);
            $inset = false;
            if (($i = array_search('inset', array_map('strtolower', $parts), true)) !== false) {
                $inset = true;
                array_splice($parts, $i, 1);
            }
            $lengths = [];
            $color = null;
            foreach ($parts as $part) {
                if (preg_match('/^(' . self::NUMBER . ')(px|rem|em)?$/i', $part, $m) === 1 && (($m[2] ?? '') !== '' || (float) $m[1] === 0.0)) {
                    $lengths[] = ['value' => $this->num($m[1]), 'unit' => strtolower($m[2] ?? '') ?: 'px'];
                } elseif ($color === null && ($c = $this->color($part)) !== null) {
                    $color = $c['value'];
                } else {
                    return null;
                }
            }
            if ($color === null || count($lengths) < 2 || count($lengths) > 4) {
                return null;
            }
            $zero = ['value' => 0, 'unit' => 'px'];
            $layers[] = ['color' => $color, 'offsetX' => $lengths[0], 'offsetY' => $lengths[1], 'blur' => $lengths[2] ?? $zero, 'spread' => $lengths[3] ?? $zero] + ($inset ? ['inset' => true] : []);
        }

        return match (count($layers)) {
            0 => null,
            1 => $layers[0],
            default => $layers,
        };
    }

    /**
     * @param list<string> $hints
     * @return list<string>|null
     */
    private function fontFamily(string $v, array $hints): ?array
    {
        $names = CssTokenizer::splitTopLevel($v, ',');
        $generic = false;
        $quoted = false;
        $out = [];
        foreach ($names as $name) {
            if (preg_match('/^(["\'])(.*)\1$/s', $name, $m) === 1) {
                $quoted = true;
                $out[] = stripcslashes($m[2]);
            } elseif (preg_match('/^-?[a-z_][a-z0-9_-]*(?:\s+-?[a-z_][a-z0-9_-]*)*$/i', $name) === 1) {
                $generic = $generic || in_array(strtolower($name), ValueSerializer::GENERIC_FAMILIES, true);
                $out[] = $name;
            } else {
                return null;
            }
        }
        $hinted = in_array('font', $hints, true) || in_array('family', $hints, true);

        return ($generic || $quoted || ($hinted && count($out) > 1)) ? $out : null;
    }

    /** @return list<string> whitespace-separated words, keeping functions whole */
    private function words(string $text): array
    {
        $words = [];
        $depth = 0;
        $current = '';
        foreach (str_split(trim($text)) as $c) {
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            }
            if (ctype_space($c) && $depth === 0) {
                if ($current !== '') {
                    $words[] = $current;
                }
                $current = '';
                continue;
            }
            $current .= $c;
        }
        if ($current !== '') {
            $words[] = $current;
        }

        return $words;
    }

    private function num(string $s): int|float
    {
        $f = (float) $s;

        return floor($f) === $f && ! str_contains($s, '.') ? (int) $f : $f;
    }
}
