<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Model\Value\CubicBezier;
use BisonDigital\Variflow\Core\Model\Value\Dimension;
use BisonDigital\Variflow\Core\Model\Value\Duration;
use BisonDigital\Variflow\Core\Model\Value\FontFamily;
use BisonDigital\Variflow\Core\Model\Value\FontWeight;
use BisonDigital\Variflow\Core\Model\Value\NumberValue;
use BisonDigital\Variflow\Core\Model\Value\Raw;
use BisonDigital\Variflow\Core\Model\Value\Shadow;
use BisonDigital\Variflow\Core\Model\Value\ShadowLayer;
use BisonDigital\Variflow\Core\Model\Value\Spring;
use BisonDigital\Variflow\Core\Model\Value\Transition;
use BisonDigital\Variflow\Core\Model\Value\Typography;
use BisonDigital\Variflow\Core\Motion\Bezier;
use BisonDigital\Variflow\Core\Motion\LinearEasing;

/**
 * Turns raw decoded JSON (objects as stdClass) into value objects.
 *
 * Accepts DTCG 2025.10 object forms and common string forms. Hex colours are accepted
 * silently; other string forms are accepted and flagged as legacy.
 */
final class ValueParser
{
    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?';

    /**
     * Parse a value that may be an alias. Used for token values, composite fields and
     * scheme overrides.
     */
    public function parseField(TokenType $type, mixed $raw): ParsedValue
    {
        if (is_string($raw) && ($target = Reference::aliasTarget($raw)) !== null) {
            return ParsedValue::ok(new Alias($target));
        }

        return $this->parse($type, $raw);
    }

    public function parse(TokenType $type, mixed $raw): ParsedValue
    {
        return match ($type) {
            TokenType::Color => $this->color($raw),
            TokenType::Dimension => $this->dimension($raw),
            TokenType::Duration => $this->duration($raw),
            TokenType::FontFamily => $this->fontFamily($raw),
            TokenType::FontWeight => $this->fontWeight($raw),
            TokenType::Number => $this->number($raw),
            TokenType::Shadow => $this->shadow($raw),
            TokenType::Typography => $this->typography($raw),
            TokenType::CubicBezier => $this->cubicBezier($raw),
            TokenType::Transition => $this->transition($raw),
            TokenType::Unknown => ParsedValue::ok(new Raw($raw)),
        };
    }

    // -- colour -----------------------------------------------------------------

    private function color(mixed $raw): ParsedValue
    {
        if (is_string($raw)) {
            return $this->colorString(trim($raw));
        }
        if (! $raw instanceof \stdClass) {
            return ParsedValue::fail('a colour must be a hex string, a colour function or a DTCG colour object');
        }

        $space = $raw->colorSpace ?? null;
        if (! is_string($space) || ! in_array($space, Color::SPACES, true)) {
            return ParsedValue::fail(sprintf('unknown colour space "%s"', is_scalar($space) ? (string) $space : gettype($space)));
        }
        $components = $raw->components ?? null;
        if (! is_array($components) || count($components) !== 3) {
            return ParsedValue::fail('colour components must be a list of 3 numbers');
        }
        foreach ($components as $c) {
            if (! (is_int($c) || is_float($c) || $c === 'none')) {
                return ParsedValue::fail('colour components must be numbers or "none"');
            }
        }
        $alpha = $raw->alpha ?? 1;
        if (! (is_int($alpha) || is_float($alpha)) || $alpha < 0 || $alpha > 1) {
            return ParsedValue::fail('colour alpha must be a number from 0 to 1');
        }
        $hex = $raw->hex ?? null;
        if ($hex !== null && (! is_string($hex) || preg_match('/^#[0-9a-f]{6}$/i', $hex) !== 1)) {
            return ParsedValue::fail('colour hex fallback must be a 6-digit hex string');
        }

        return ParsedValue::ok(new Color(
            $space,
            array_map(fn ($c) => $c === 'none' ? 'none' : (float) $c, $components),
            (float) $alpha,
            $hex === null ? null : strtolower($hex),
        ));
    }

    private function colorString(string $s): ParsedValue
    {
        if (preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $s, $m) === 1) {
            return ParsedValue::ok($this->fromHex(strtolower($m[1])));
        }

        if (preg_match('/^(rgba?|hsla?|oklch)\((.*)\)$/i', $s, $m) === 1) {
            $fn = strtolower($m[1]);
            $args = $this->functionArgs($m[2]);
            if ($args === null) {
                return ParsedValue::fail(sprintf('can\'t read %s() arguments', $fn));
            }
            [$parts, $alpha] = $args;
            if (count($parts) !== 3 || $alpha === false) {
                return ParsedValue::fail(sprintf('%s() needs three components and an optional alpha', $fn));
            }

            $components = match ($fn) {
                'rgb', 'rgba' => array_map(fn ($p) => $this->channel($p, 255), $parts),
                'hsl', 'hsla' => [$this->hue($parts[0]), $this->percentOrNumber($parts[1], 100), $this->percentOrNumber($parts[2], 100)],
                // CSS: oklch lightness 100% = 1, chroma 100% = 0.4
                'oklch' => [$this->percentOrNumber($parts[0], 1), $this->percentOrNumber($parts[1], 0.4), $this->hue($parts[2])],
            };
            if (in_array(null, $components, true)) {
                return ParsedValue::fail(sprintf('%s() has a component that isn\'t a number', $fn));
            }

            $space = match ($fn) {
                'rgb', 'rgba' => 'srgb',
                'hsl', 'hsla' => 'hsl',
                'oklch' => 'oklch',
            };

            return ParsedValue::ok(new Color($space, $components, $alpha ?? 1.0), legacy: true);
        }

        return ParsedValue::fail(sprintf('"%s" is not a colour', $s));
    }

    private function fromHex(string $hex): Color
    {
        if (strlen($hex) <= 4) {
            $hex = implode('', array_map(fn ($c) => $c . $c, str_split($hex)));
        }
        $rgb = array_map(fn ($pair) => hexdec($pair) / 255, str_split(substr($hex, 0, 6), 2));
        $alpha = strlen($hex) === 8 ? round(hexdec(substr($hex, 6, 2)) / 255, 4) : 1.0;

        return new Color('srgb', array_map(fn ($c) => round((float) $c, 6), $rgb), (float) $alpha, '#' . substr($hex, 0, 6));
    }

    /**
     * Split "r g b / a" or "r, g, b, a". Returns [parts, alpha|null] or null when unreadable;
     * alpha is false when it is present but invalid.
     *
     * @return array{0: list<string>, 1: float|null|false}|null
     */
    private function functionArgs(string $inner): ?array
    {
        $inner = trim($inner);
        $alpha = null;
        if (str_contains($inner, '/')) {
            [$inner, $a] = array_map('trim', explode('/', $inner, 2));
            $alpha = $this->alpha($a);
        }
        $parts = str_contains($inner, ',')
            ? array_map('trim', explode(',', $inner))
            : (preg_split('/\s+/', $inner) ?: []);
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));
        if (count($parts) === 4 && $alpha === null) {
            $alpha = $this->alpha(array_pop($parts));
        }

        return [$parts, $alpha];
    }

    private function alpha(string $a): float|false
    {
        $v = $this->percentOrNumber($a, 1);

        return ($v === null || $v < 0 || $v > 1) ? false : $v;
    }

    private function channel(string $p, int $max): ?float
    {
        $v = $this->percentOrNumber($p, $max);

        return $v === null ? null : round($v / $max, 6);
    }

    /** "50%" → 0.5 × $scale; a bare number is returned as is. */
    private function percentOrNumber(string $p, float $scale): ?float
    {
        if (preg_match('/^(' . self::NUMBER . ')%$/i', $p, $m) === 1) {
            return (float) $m[1] / 100 * $scale;
        }
        if (preg_match('/^' . self::NUMBER . '$/i', $p) === 1) {
            return (float) $p;
        }

        return null;
    }

    private function hue(string $p): ?float
    {
        if (preg_match('/^(' . self::NUMBER . ')(deg)?$/i', $p, $m) === 1) {
            return (float) $m[1];
        }

        return null;
    }

    // -- dimension and duration ----------------------------------------------------

    private function dimension(mixed $raw): ParsedValue
    {
        if ($raw === 0 || $raw === 0.0) {
            return ParsedValue::ok(new Dimension(0, 'px'));
        }
        if (is_string($raw)) {
            $s = trim($raw);
            if ($s === '0') {
                return ParsedValue::ok(new Dimension(0, 'px'), legacy: true);
            }
            if (preg_match('/^(' . self::NUMBER . ')([a-z%]+)$/i', $s, $m) !== 1) {
                return ParsedValue::fail(sprintf('"%s" is not a dimension', $s));
            }

            return $this->dimensionOf((float) $m[1], strtolower($m[2]), legacy: true);
        }
        if ($raw instanceof \stdClass && isset($raw->value, $raw->unit) && (is_int($raw->value) || is_float($raw->value)) && is_string($raw->unit)) {
            return $this->dimensionOf((float) $raw->value, $raw->unit, legacy: false);
        }

        return ParsedValue::fail('a dimension must be {"value": number, "unit": "px"|"rem"}');
    }

    private function dimensionOf(float $value, string $unit, bool $legacy): ParsedValue
    {
        if (in_array($unit, Dimension::STANDARD_UNITS, true)) {
            return ParsedValue::ok(new Dimension($value, $unit), $legacy);
        }
        if (in_array($unit, Dimension::OTHER_UNITS, true)) {
            return ParsedValue::ok(new Dimension($value, $unit), $legacy, [$unit]);
        }

        return ParsedValue::fail(sprintf('"%s" is not a CSS length unit', $unit));
    }

    private function duration(mixed $raw): ParsedValue
    {
        if (is_string($raw)) {
            if (preg_match('/^(' . self::NUMBER . ')(ms|s)$/i', trim($raw), $m) !== 1) {
                return ParsedValue::fail(sprintf('"%s" is not a duration', $raw));
            }

            return ParsedValue::ok(new Duration((float) $m[1], strtolower($m[2])), legacy: true);
        }
        if ($raw instanceof \stdClass && isset($raw->value, $raw->unit) && (is_int($raw->value) || is_float($raw->value)) && in_array($raw->unit, Duration::UNITS, true)) {
            return ParsedValue::ok(new Duration((float) $raw->value, $raw->unit));
        }

        return ParsedValue::fail('a duration must be {"value": number, "unit": "ms"|"s"}');
    }

    // -- fonts and numbers -----------------------------------------------------------

    private function fontFamily(mixed $raw): ParsedValue
    {
        if (is_string($raw) && trim($raw) !== '') {
            return ParsedValue::ok(new FontFamily([trim($raw)]));
        }
        if (is_array($raw) && $raw !== []) {
            foreach ($raw as $f) {
                if (! is_string($f) || trim($f) === '') {
                    return ParsedValue::fail('every font family must be a non-empty string');
                }
            }

            return ParsedValue::ok(new FontFamily(array_map('trim', $raw)));
        }

        return ParsedValue::fail('a font family must be a string or a list of strings');
    }

    private function fontWeight(mixed $raw): ParsedValue
    {
        if ((is_int($raw) || is_float($raw)) && $raw >= 1 && $raw <= 1000) {
            return ParsedValue::ok(new FontWeight($raw));
        }
        if (is_string($raw) && isset(FontWeight::KEYWORDS[$raw])) {
            return ParsedValue::ok(new FontWeight(FontWeight::KEYWORDS[$raw], $raw));
        }

        return ParsedValue::fail('a font weight must be 1–1000 or a DTCG weight keyword');
    }

    private function number(mixed $raw): ParsedValue
    {
        if (is_int($raw) || is_float($raw)) {
            return ParsedValue::ok(new NumberValue($raw));
        }

        return ParsedValue::fail('expected a number');
    }

    // -- composites ------------------------------------------------------------------

    private function shadow(mixed $raw): ParsedValue
    {
        $list = is_array($raw) ? $raw : [$raw];
        if ($list === []) {
            return ParsedValue::fail('a shadow list can\'t be empty');
        }

        $layers = [];
        $legacy = false;
        $units = [];
        foreach ($list as $i => $item) {
            if (! $item instanceof \stdClass) {
                return ParsedValue::fail('a shadow must be an object or a list of objects');
            }
            $fields = [];
            foreach (['color' => TokenType::Color, 'offsetX' => TokenType::Dimension, 'offsetY' => TokenType::Dimension, 'blur' => TokenType::Dimension, 'spread' => TokenType::Dimension] as $key => $type) {
                if (! property_exists($item, $key)) {
                    if ($key === 'spread') {
                        $fields[$key] = new Dimension(0, 'px');
                        continue;
                    }

                    return ParsedValue::fail(sprintf('shadow is missing "%s"', $key));
                }
                $parsed = $this->parseField($type, $item->$key);
                if (! $parsed->isValid()) {
                    return ParsedValue::fail(sprintf('shadow %s: %s', $key, $parsed->error));
                }
                $legacy = $legacy || $parsed->legacy;
                array_push($units, ...$parsed->nonstandardUnits);
                $fields[$key] = $parsed->value;
            }
            $inset = $item->inset ?? false;
            if (! is_bool($inset)) {
                return ParsedValue::fail('shadow inset must be true or false');
            }
            $layers[] = new ShadowLayer($fields['color'], $fields['offsetX'], $fields['offsetY'], $fields['blur'], $fields['spread'], $inset);
        }

        return ParsedValue::ok(new Shadow($layers), $legacy, array_values(array_unique($units)));
    }

    private function typography(mixed $raw): ParsedValue
    {
        if (! $raw instanceof \stdClass) {
            return ParsedValue::fail('typography must be an object');
        }
        foreach (Typography::REQUIRED as $key) {
            if (! property_exists($raw, $key)) {
                return ParsedValue::fail(sprintf('typography is missing "%s"', $key));
            }
        }

        $fields = [];
        $legacy = false;
        $units = [];
        foreach (Typography::FIELDS as $key => $type) {
            if (! property_exists($raw, $key)) {
                continue;
            }
            $parsed = $this->parseField($type, $raw->$key);
            if (! $parsed->isValid()) {
                return ParsedValue::fail(sprintf('typography %s: %s', $key, $parsed->error));
            }
            $legacy = $legacy || $parsed->legacy;
            array_push($units, ...$parsed->nonstandardUnits);
            $fields[$key] = $parsed->value;
        }

        return ParsedValue::ok(new Typography($fields), $legacy, array_values(array_unique($units)));
    }

    // -- motion (1.4.0) ------------------------------------------------------------------------

    public const SPRING_TIME_KEYS = ['duration', 'bounce'];
    public const SPRING_PHYSICS_KEYS = ['stiffness', 'damping', 'mass'];

    /**
     * [x1, y1, x2, y2], x within 0–1 (y may overshoot). Also read:
     * - "cubic-bezier(…)" and the CSS keywords (ease-out…), as legacy strings;
     * - { "$value": [...], "$extensions": { "variflow": { "spring": …, "linear": … } } }, the form a
     *   token's extensions arrive in (DtcgParser wraps them), and how a scheme or variant override
     *   or a transition writes a spring.
     */
    private function cubicBezier(mixed $raw): ParsedValue
    {
        if ($raw instanceof \stdClass && property_exists($raw, '$value')) {
            $inner = $raw->{'$value'};
            if (is_string($inner) && Reference::aliasTarget($inner) !== null) {
                return ParsedValue::fail('a spring or linear() easing needs its own Bézier fallback, not a reference', 'bezier_invalid');
            }
            $base = $this->cubicBezier($inner);
            if (! $base->isValid() || ! $base->value instanceof CubicBezier) {
                return $base;
            }
            $meta = $raw->{'$extensions'}->variflow ?? null;
            if (! $meta instanceof \stdClass) {
                return $base;
            }
            $spring = null;
            $linear = null;
            $warnings = [];
            if (property_exists($meta, 'spring')) {
                $read = $this->spring($meta->spring);
                if ($read instanceof ParsedValue) {
                    return $read;
                }
                [$spring, $warnings] = $read;
            }
            if (property_exists($meta, 'linear')) {
                if ($spring !== null) {
                    return ParsedValue::fail('it has both a spring and a linear() easing; keep one', 'bezier_invalid', '/$extensions/variflow/linear');
                }
                $linear = is_string($meta->linear) ? trim($meta->linear) : null;
                if ($linear === null || LinearEasing::parse($linear) === null || preg_match('/[;{}<>\\\\]/', $linear) === 1) {
                    return ParsedValue::fail('$extensions.variflow.linear must be a CSS linear() easing, e.g. "linear(0, 0.6 40%, 1)"', 'bezier_invalid', '/$extensions/variflow/linear');
                }
            }
            $b = $base->value;

            return ParsedValue::ok(new CubicBezier($b->x1, $b->y1, $b->x2, $b->y2, $spring, $linear), $base->legacy, [], $warnings);
        }

        if (is_string($raw)) {
            $s = strtolower(trim($raw));
            if (isset(Bezier::KEYWORDS[$s])) {
                return ParsedValue::ok(new CubicBezier(...Bezier::KEYWORDS[$s]), legacy: true);
            }
            if (preg_match('/^cubic-bezier\((.*)\)$/', $s, $m) !== 1) {
                return ParsedValue::fail(sprintf('"%s" is not an easing; use [x1, y1, x2, y2]', $raw), 'bezier_invalid');
            }
            $raw = array_map(fn ($p) => is_numeric(trim($p)) ? (float) trim($p) : trim($p), explode(',', $m[1]));
            $legacy = true;
        }
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) !== 4) {
            return ParsedValue::fail('a cubicBezier must be a list of four numbers, [x1, y1, x2, y2]', 'bezier_invalid');
        }
        foreach ($raw as $n) {
            if (! is_int($n) && ! is_float($n)) {
                return ParsedValue::fail('a cubicBezier must be a list of four numbers, [x1, y1, x2, y2]', 'bezier_invalid');
            }
        }
        foreach ([0 => 'x1', 2 => 'x2'] as $i => $label) {
            if ($raw[$i] < 0 || $raw[$i] > 1) {
                return ParsedValue::fail(sprintf('%s is %s, but x values must be between 0 and 1 (y values may go outside it)', $label, self::show($raw[$i])), 'bezier_invalid');
            }
        }

        return ParsedValue::ok(new CubicBezier((float) $raw[0], (float) $raw[1], (float) $raw[2], (float) $raw[3]), $legacy ?? false);
    }

    /**
     * $extensions.variflow.spring: time-based { duration, bounce } or physics { stiffness, damping, mass }.
     *
     * @return ParsedValue|array{0: Spring, 1: list<array{code: string, message: string, at: string}>} a failure, or the spring and warnings
     */
    private function spring(mixed $raw): ParsedValue|array
    {
        $at = '/$extensions/variflow/spring';
        $fail = fn (string $why, string $where = '') => ParsedValue::fail($why, 'spring_invalid', $at . $where);
        if (! $raw instanceof \stdClass) {
            return $fail('the spring must be an object: { "duration", "bounce" } or { "stiffness", "damping", "mass" }');
        }
        $keys = array_map('strval', array_keys(get_object_vars($raw)));
        $time = array_values(array_intersect($keys, self::SPRING_TIME_KEYS));
        $physics = array_values(array_intersect($keys, self::SPRING_PHYSICS_KEYS));
        $warnings = [];
        foreach (array_diff($keys, self::SPRING_TIME_KEYS, self::SPRING_PHYSICS_KEYS) as $key) {
            $warnings[] = ['code' => 'spring_key_unknown', 'message' => sprintf('the spring has "%s", which Variflow doesn\'t use; it is ignored', $key), 'at' => $at . '/' . $key];
        }
        if ($time !== [] && $physics !== []) {
            return $fail(sprintf('it mixes a time-based spring (%s) with a physics one (%s); use one kind', implode(', ', $time), implode(', ', $physics)));
        }
        if ($physics !== []) {
            $number = fn (string $k) => is_int($raw->$k ?? null) || is_float($raw->$k ?? null);
            if (! $number('stiffness') || $raw->stiffness <= 0) {
                return $fail('stiffness must be a number greater than 0', '/stiffness');
            }
            if (! $number('damping') || $raw->damping < 0) {
                return $fail('damping must be a number, 0 or more', '/damping');
            }
            if (property_exists($raw, 'mass') && (! $number('mass') || $raw->mass <= 0)) {
                return $fail(sprintf('mass must be a number greater than 0%s', property_exists($raw, 'mass') && is_scalar($raw->mass) ? sprintf(' (it is %s)', self::show($raw->mass)) : ''), '/mass');
            }

            return [Spring::physics((float) $raw->stiffness, (float) $raw->damping, (float) ($raw->mass ?? 1)), $warnings];
        }
        if ($time === []) {
            return $fail('the spring needs a duration and bounce, or stiffness, damping and mass');
        }
        if (! property_exists($raw, 'duration')) {
            return $fail('a time-based spring needs a duration, e.g. "500ms"');
        }
        $duration = $this->duration($raw->duration);
        if (! $duration->isValid() || ! $duration->value instanceof Duration || $duration->value->value <= 0) {
            return $fail('the spring\'s duration must be a positive duration, e.g. "500ms"', '/duration');
        }
        $bounce = $raw->bounce ?? 0;
        if ((! is_int($bounce) && ! is_float($bounce)) || $bounce < -1 || $bounce > 1) {
            return $fail('bounce must be a number from -1 to 1', '/bounce');
        }

        return [Spring::timeBased($duration->value, (float) $bounce), $warnings];
    }

    /** { duration, delay?, timingFunction }, each a value or a reference. Delay defaults to 0ms. */
    private function transition(mixed $raw): ParsedValue
    {
        if (! $raw instanceof \stdClass) {
            return ParsedValue::fail('a transition must be an object with "duration", "timingFunction" and an optional "delay"', 'transition_invalid');
        }
        $fields = [];
        $legacy = false;
        $warnings = [];
        foreach (Transition::FIELDS as $key => $type) {
            if (! property_exists($raw, $key)) {
                if ($key === 'delay') {
                    $fields[$key] = new Duration(0, 'ms');
                    continue;
                }

                return ParsedValue::fail(sprintf('transition is missing "%s"', $key), 'transition_invalid');
            }
            $parsed = $this->parseField($type, $raw->$key);
            if (! $parsed->isValid()) {
                return ParsedValue::fail(sprintf('transition %s: %s', $key, $parsed->error), 'transition_invalid');
            }
            $legacy = $legacy || $parsed->legacy;
            array_push($warnings, ...$parsed->warnings);
            $fields[$key] = $parsed->value;
        }

        return ParsedValue::ok(new Transition($fields['duration'], $fields['delay'], $fields['timingFunction']), $legacy, [], $warnings);
    }

    private static function show(mixed $n): string
    {
        if (! is_float($n) && ! is_int($n)) {
            return is_scalar($n) ? var_export($n, true) : gettype($n);
        }
        $s = rtrim(rtrim(sprintf('%.6F', $n), '0'), '.');

        return ($s === '' || $s === '-0') ? '0' : $s;
    }
}
