<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Value\Spring;
use BisonDigital\Variflow\Core\Motion\Bezier;
use BisonDigital\Variflow\Core\Motion\SpringSampler;

/**
 * Figma's motion variables (1.4.0), as a Figma export writes them, become Variflow tokens:
 *
 * - **Timing** → duration. DTCG `duration` tokens pass through; a number marked as a Figma
 *   timing (com.figma.type, or TokensBrücke's figmaType, "TIMING") is seconds, as Figma stores
 *   it, and becomes milliseconds.
 * - **Easing, Bézier** → cubicBezier. DTCG `cubicBezier` tokens pass through; Figma's preset
 *   names ("ease-out", EASE_OUT…) become their curves.
 * - **Easing, spring** → cubicBezier with $extensions.variflow.spring. Read from Figma's preset
 *   names (Gentle, Quick, Bouncy, Slow), "spring(bounce 0.3, duration 0.5)" strings, the Plugin
 *   API's { type, easingFunctionSpring } object, or a DTCG cubicBezier whose $extensions carry
 *   com.figma.spring. The Bézier fallback is the one the export gave, else the extras file's
 *   (ModeImport, from $fitted), else the nearest fit to the sampled spring.
 * - **Hold** has no curve CSS can draw: it is skipped.
 *
 * Checked against Figma's docs, the Plugin API's Easing type and TokensBrücke's README, not yet
 * against a real Figma Motion export (see docs/motion-m1-report.md).
 *
 * The spring travels in the value, as { "$value": [...], "$extensions": { "variflow": { "spring" } } },
 * so modes that differ only in their spring still become scheme overrides; ModeImport unwraps it
 * into the token's $extensions in the base.
 */
final class FigmaMotion
{
    public const FIGMA_TYPE = 'com.figma.type';
    public const BRUECKE_TYPE = 'figmaType';
    public const FIGMA_SPRING = 'com.figma.spring';

    /**
     * Figma's spring presets as physics springs (mass 1), as Figma's spring editor shows them.
     * Not published in Figma's docs: check against a real export.
     */
    public const SPRING_PRESETS = [
        'gentle' => ['stiffness' => 100, 'damping' => 15, 'mass' => 1],
        'quick' => ['stiffness' => 300, 'damping' => 20, 'mass' => 1],
        'bouncy' => ['stiffness' => 600, 'damping' => 15, 'mass' => 1],
        'slow' => ['stiffness' => 80, 'damping' => 20, 'mass' => 1],
    ];

    /** Figma's Bézier presets: CSS's, plus the "back" curves (easings.net's values). */
    public const BEZIER_PRESETS = Bezier::KEYWORDS + [
        'ease-in-back' => [0.36, 0.0, 0.66, -0.56],
        'ease-out-back' => [0.34, 1.56, 0.64, 1.0],
        'ease-in-out-back' => [0.68, -0.6, 0.32, 1.6],
    ];

    /** Time-based springs without a duration (Figma's "spring(bounce 0.35)") get this one. */
    public const DEFAULT_SPRING_MS = 500;

    /** @var list<array{code: string, message: string, token: ?string}> */
    public array $warnings = [];
    /** @var array<string, string> token => why it was skipped */
    public array $skipped = [];
    /** @var array<string, array<string, true>> mode => the springs whose curve is the nearest fit: the export gave none */
    public array $fitted = [];

    /**
     * @param array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>> $entries mode => name => entry
     * @return array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>>
     */
    public function convert(array $entries): array
    {
        $this->warnings = [];
        $this->skipped = [];
        $this->fitted = [];
        $defaulted = [];
        foreach ($entries as $mode => $tokens) {
            foreach ($tokens as $name => $entry) {
                $figmaType = $this->figmaType($entry['node']);
                $value = $entry['value'];
                if (is_string($value) && Reference::aliasTarget($value) !== null) {
                    if ($figmaType === 'timing') {
                        $entries[$mode][$name]['type'] = 'duration';
                    } elseif ($figmaType === 'easing') {
                        $entries[$mode][$name]['type'] = 'cubicBezier';
                    }
                    continue;
                }
                if ($figmaType === 'timing' && (is_int($value) || is_float($value))) {
                    $entries[$mode][$name]['type'] = 'duration';
                    $entries[$mode][$name]['value'] = (object) ['value' => self::num($value * 1000), 'unit' => 'ms'];
                    continue;
                }
                $isEasing = $figmaType === 'easing' || $entry['type'] === 'cubicBezier';
                if (! $isEasing) {
                    continue;
                }
                $read = $this->easing($value, $entry['node']);
                if ($read === null) {
                    if ($entry['type'] !== 'cubicBezier') {
                        $this->skipped[$name] ??= sprintf('%s is a Figma easing Variflow can\'t read (%s), so it was skipped.', $name, is_scalar($value) ? json_encode($value) : gettype($value));
                    }
                    continue;
                }
                if ($read === 'hold') {
                    $this->skipped[$name] ??= sprintf('%s is Figma\'s Hold easing, which jumps at the end; CSS easings can\'t draw it, so it was skipped.', $name);
                    continue;
                }
                [$bezier, $spring, $usedDefault] = $read;
                if ($read[3] ?? false) {
                    $this->fitted[$mode][$name] = true;
                }
                if ($usedDefault) {
                    $defaulted[$name] = true;
                }
                $entries[$mode][$name]['type'] = 'cubicBezier';
                $entries[$mode][$name]['value'] = $spring === null
                    ? $bezier
                    : (object) ['$value' => $bezier, '$extensions' => (object) ['variflow' => (object) ['spring' => (object) $spring]]];
            }
        }
        foreach (array_keys($defaulted) as $name) {
            $this->warnings[] = ['code' => 'spring_duration_assumed', 'message' => sprintf('%s is a time-based spring with no duration in the export, so it uses %dms.', $name, self::DEFAULT_SPRING_MS), 'token' => (string) $name];
        }

        return $entries;
    }

    /**
     * @return array{0: list<int|float>, 1: ?array<string, mixed>, 2: bool, 3?: bool}|'hold'|null Bézier, spring, whether a default duration was used, whether the Bézier was fitted
     */
    private function easing(mixed $value, \stdClass $node): array|string|null
    {
        $given = null;
        if (is_array($value) && count($value) === 4) {
            $given = array_map(fn ($n) => is_int($n) || is_float($n) ? $n : null, array_values($value));
            if (in_array(null, $given, true)) {
                return null;
            }
            $spring = $node->{'$extensions'}->{self::FIGMA_SPRING} ?? null;
            if ($spring === null) {
                return [$given, null, false];
            }

            return $this->spring($spring, $given);
        }
        if ($value instanceof \stdClass) {
            if (isset($value->x1, $value->y1, $value->x2, $value->y2)) {
                return [[$value->x1, $value->y1, $value->x2, $value->y2], null, false];
            }
            $type = is_string($value->type ?? null) ? $value->type : null;
            if (isset($value->easingFunctionSpring) && $value->easingFunctionSpring instanceof \stdClass && ($type === null || $type === 'CUSTOM_SPRING')) {
                return $this->spring($value->easingFunctionSpring, null);
            }
            $curve = $value->easingFunctionCubicBezier ?? null;
            if ($curve instanceof \stdClass && isset($curve->x1, $curve->y1, $curve->x2, $curve->y2)) {
                return [[$curve->x1, $curve->y1, $curve->x2, $curve->y2], null, false];
            }
            if ($type !== null) {
                return $this->named($type);
            }
            if (property_exists($value, 'stiffness') || property_exists($value, 'bounce')) {
                return $this->spring($value, null);
            }

            return null;
        }
        if (is_string($value)) {
            $s = trim($value);
            if (preg_match('/^spring\((.*)\)$/i', $s, $m) === 1) {
                $params = [];
                foreach (preg_split('/\s*,\s*/', trim($m[1])) ?: [] as $pair) {
                    if (preg_match('/^([a-z]+)\s*[:=]?\s*(-?\d*\.?\d+)(ms|s)?$/i', trim($pair), $pm) === 1) {
                        $n = (float) $pm[2];
                        $params[strtolower($pm[1])] = strtolower($pm[1]) === 'duration' && strtolower($pm[3] ?? '') === 'ms' ? $n / 1000 : $n;
                    }
                }

                return $params === [] ? null : $this->spring((object) $params, null);
            }

            return $this->named($s);
        }

        return null;
    }

    /** @return array{0: list<int|float>, 1: ?array<string, mixed>, 2: bool, 3?: bool}|'hold'|null */
    private function named(string $name): array|string|null
    {
        $key = strtolower(str_replace(['_', ' '], '-', trim($name)));
        $key = (string) preg_replace('/-and-/', '-', $key);
        if ($key === 'hold') {
            return 'hold';
        }
        if (isset(self::BEZIER_PRESETS[$key])) {
            return [array_map([self::class, 'num'], self::BEZIER_PRESETS[$key]), null, false];
        }
        if (isset(self::SPRING_PRESETS[$key])) {
            return $this->spring((object) self::SPRING_PRESETS[$key], null);
        }

        return null;
    }

    /**
     * A spring in Figma's terms: duration (seconds) and bounce, or stiffness, damping and mass.
     *
     * @param list<int|float>|null $bezier the export's own fallback curve, if it gave one
     * @return array{0: list<int|float>, 1: array<string, mixed>, 2: bool, 3: bool}|null
     */
    private function spring(mixed $raw, ?array $bezier): ?array
    {
        if (! $raw instanceof \stdClass) {
            return null;
        }
        $n = fn (string $k) => is_int($raw->$k ?? null) || is_float($raw->$k ?? null) ? $raw->$k : null;
        $defaulted = false;
        if ($n('stiffness') !== null) {
            $spring = ['stiffness' => self::num($n('stiffness')), 'damping' => self::num($n('damping') ?? 10), 'mass' => self::num($n('mass') ?? 1)];
            $model = Spring::physics((float) $spring['stiffness'], (float) $spring['damping'], (float) $spring['mass']);
            if ($spring['stiffness'] <= 0 || $spring['damping'] < 0 || $spring['mass'] <= 0) {
                return null;
            }
        } else {
            $seconds = $n('duration');
            if ($seconds === null) {
                $seconds = self::DEFAULT_SPRING_MS / 1000;
                $defaulted = true;
            }
            $bounce = max(-1, min(1, $n('bounce') ?? 0));
            $ms = self::num(round($seconds * 1000, 3));
            $spring = ['duration' => (object) ['value' => $ms, 'unit' => 'ms'], 'bounce' => self::num($bounce)];
            $model = Spring::timeBased(new \BisonDigital\Variflow\Core\Model\Value\Duration((float) $ms, 'ms'), (float) $bounce);
        }
        $fitted = $bezier === null;
        $bezier ??= Bezier::fit(SpringSampler::points($model));

        return [array_map([self::class, 'num'], $bezier), $spring, $defaulted, $fitted];
    }

    private function figmaType(\stdClass $node): ?string
    {
        $ext = $node->{'$extensions'} ?? null;
        if (! $ext instanceof \stdClass) {
            return null;
        }
        foreach ([self::FIGMA_TYPE, self::BRUECKE_TYPE] as $key) {
            if (is_string($ext->$key ?? null)) {
                return strtolower($ext->$key);
            }
        }

        return null;
    }

    public static function num(int|float $n): int|float
    {
        $f = round((float) $n, 6);

        return floor($f) === $f && abs($f) < 1e9 ? (int) $f : $f;
    }
}
