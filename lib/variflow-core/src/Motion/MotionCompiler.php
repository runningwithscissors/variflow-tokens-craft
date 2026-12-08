<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Version;

/**
 * The opt-in motion stylesheet (1.5.0): entrances, stagger and interactions from three
 * attributes, built from the file's own motion tokens.
 *
 *   <section data-vf-enter="rise">…</section>
 *   <ul data-vf-stagger> <li data-vf-enter="fade">…</li> … </ul>
 *   <a class="card" data-vf-interact="lift">…</a>
 *
 * **Nothing stays hidden without the script** (MotionScript). It adds `vf-motion` to <html>, and
 * under that class an entrance that hasn't been revealed (`vf-in`) is in its start state. Before
 * it runs, entrances are held in their start state too (`@media (scripting: enabled)`, and only
 * until MotionScript::FAILSAFE, when a keyframe shows them), so the first screen can play on load
 * without first flashing its end state. No JS, a failed load: the page shows (at once, or after
 * the failsafe), and so does a printout. Where the script puts `vf-still` (the Builder's canvas)
 * nothing is held.
 *
 * Each entrance sets helper properties (`--vf-motion--duration`, `--…--translate`…) on its own
 * element, and two shared rules read them: the start state, and the transition to the resting
 * state (the element's own styles). The end state is the resting state, so screenshots, editors
 * and tests need no special case. Staggered children get `--vf-i` (0…7) from the script; their
 * delay is the preset's plus `--vf-i` times the stagger token.
 *
 * Interactions are transitions to a hover / keyboard-focus (`:hover`, `:focus-visible`) or press
 * (`:active`) state. They use the individual `translate` and `scale` properties, so a site's own
 * `transform` is left alone.
 *
 * Reduced motion (`prefers-reduced-motion: reduce`), by mode:
 * - soften: entrances become opacity-only fades of at most 150ms, with no stagger or delay;
 *   interactions keep colour and shadow changes and drop movement and scale. A file with
 *   reduced-motion values (a Figma "Reduced" mode) gets those instead, in the token stylesheet.
 * - off: no start state, no transitions, no movement: everything is instant.
 * - none: no reduced-motion rules; the site's CSS decides.
 *
 * Every rule is in the variflow.motion cascade layer, so a site's own CSS wins without fighting
 * specificity.
 */
final class MotionCompiler
{
    public const LAYER = 'variflow.motion';
    public const ENTER_ATTRIBUTE = 'data-vf-enter';
    public const STAGGER_ATTRIBUTE = 'data-vf-stagger';
    public const INTERACT_ATTRIBUTE = 'data-vf-interact';
    /** On <html>, set by the script: entrances may be hidden. */
    public const ACTIVE_CLASS = 'vf-motion';
    /** On <html>, set by the script where nothing should move (the Builder's canvas): everything shows. */
    public const STILL_CLASS = 'vf-still';
    /** On an entrance once it's revealed (or was in view on load). */
    public const IN_CLASS = 'vf-in';
    /** A staggered child's position in its batch, 0 to STAGGER_CAP − 1, set by the script. */
    public const INDEX_PROPERTY = '--vf-i';

    private const REDUCE = '(prefers-reduced-motion: reduce)';
    private const NO_PREFERENCE = '(prefers-reduced-motion: no-preference)';
    private const SCRIPTING = '(scripting: enabled)';
    private const HOVER = ':is(:hover, :focus-visible)';
    private const PRESS = ':active';

    private string $prefix = 'vf';

    public function compile(Motion $motion, string $prefix = 'vf', bool $minify = false): string
    {
        $this->prefix = $prefix;
        $mode = $motion->reducedMotion;
        // Soften computes its rules only when the file has no reduced-motion values of its own.
        $computed = $mode === Motion::SOFTEN && $motion->reduced === [];
        $guardMovement = $mode === Motion::OFF || $computed;
        $guardAll = $mode === Motion::OFF;

        $rules = [];
        $guarded = [];
        $movement = [];
        $reduce = [];

        $rules[] = [':root', [$this->helper('stagger') => $motion->stagger === null ? Motion::DEFAULT_STAGGER : $this->var($motion->stagger)]];

        // Entrances: each sets its helpers; two shared rules read them.
        if ($motion->entrances !== []) {
            foreach ($motion->entrances as $preset) {
                $rules[] = [self::attr(self::ENTER_ATTRIBUTE, $preset->name), [
                    $this->helper('duration') => $this->duration($preset),
                    $this->helper('easing') => $this->var($preset->easing),
                    $this->helper('delay') => $preset->delay === null ? '0ms' : $this->var($preset->delay),
                    $this->helper('opacity') => $preset->fade ? '0' : '1',
                    $this->helper('translate') => $preset->moveFrom === null ? 'none' : $this->translate(MotionPreset::FROM[$preset->moveFrom], $this->var((string) $preset->moveDistance)),
                    $this->helper('scale') => $preset->scale === null ? 'none' : ValueSerializer::number($preset->scale),
                ]];
            }
            $known = ':is(' . implode(', ', array_map(fn (MotionPreset $p) => self::attr(self::ENTER_ATTRIBUTE, $p->name), $motion->entrances)) . ')';
            $start = '.' . self::ACTIVE_CLASS . ' ' . $known . ':not(.' . self::IN_CLASS . ')';
            // Before the script runs (it puts vf-motion or vf-still on <html>): the start state, so
            // the first screen doesn't show its end state and then hide to play. Only where
            // scripting is on, and only until the failsafe, after which it shows anyway.
            $pre = 'html:not(.' . self::ACTIVE_CLASS . ', .' . self::STILL_CLASS . ') ' . $known . ':not(.' . self::IN_CLASS . ')';
            $failsafe = $this->prefix . '-motion-failsafe';
            $hold = [[$pre, [
                'opacity' => 'var(' . $this->helper('opacity') . ')',
                'translate' => 'var(' . $this->helper('translate') . ')',
                'scale' => 'var(' . $this->helper('scale') . ')',
                'animation' => $failsafe . ' 1ms ' . MotionScript::FAILSAFE . ' forwards',
            ]]];
            $keyframes = [['to', ['opacity' => '1', 'translate' => 'none', 'scale' => 'none']]];
            $in = '.' . self::ACTIVE_CLASS . ' ' . $known . '.' . self::IN_CLASS;
            $entrance = [
                [$start, ['opacity' => 'var(' . $this->helper('opacity') . ')', 'translate' => 'var(' . $this->helper('translate') . ')', 'scale' => 'var(' . $this->helper('scale') . ')']],
                [$in, [
                    'transition-property' => 'opacity, translate, scale',
                    'transition-duration' => 'var(' . $this->helper('duration') . ')',
                    'transition-timing-function' => 'var(' . $this->helper('easing') . ')',
                    'transition-delay' => 'calc(var(' . $this->helper('delay') . ') + var(' . self::INDEX_PROPERTY . ', 0) * var(' . $this->helper('stagger') . '))',
                ]],
            ];
            if ($guardAll) {
                $guarded = [...$guarded, ...$entrance];
            } else {
                $rules = [...$rules, ...$entrance];
            }
            if ($computed) {
                $reduce[] = [$start, ['opacity' => '0', 'translate' => 'none', 'scale' => 'none']];
                $reduce[] = [$pre, ['translate' => 'none', 'scale' => 'none']];
                $reduce[] = [$in, [
                    'transition-property' => 'opacity',
                    'transition-duration' => 'min(var(' . $this->helper('duration') . '), ' . Motion::SOFTEN_MAX . ')',
                    'transition-delay' => '0ms',
                ]];
            }
            $print = [[$start . ', ' . $pre, ['opacity' => '1', 'translate' => 'none', 'scale' => 'none', 'animation' => 'none']]];
        }

        // Interactions: a transition, then each state's movement and its colour and shadow.
        foreach ($motion->interactions as $preset) {
            $selector = self::attr(self::INTERACT_ATTRIBUTE, $preset->name);
            $properties = [];
            foreach ($preset->states as $state) {
                foreach (MotionPreset::STATE_PROPERTIES as $key => $property) {
                    if ($state[$key] !== null && ! in_array($property, $properties, true)) {
                        $properties[] = $property;
                    }
                }
            }
            $order = array_values(MotionPreset::STATE_PROPERTIES);
            usort($properties, fn ($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));
            $transition = [$selector, [
                'transition-property' => implode(', ', $properties),
                'transition-duration' => $this->duration($preset),
                'transition-timing-function' => $this->var($preset->easing),
            ]];
            if ($guardAll) {
                $guarded[] = $transition;
            } else {
                $rules[] = $transition;
            }
            foreach ($preset->states as $stateName => $state) {
                $at = $selector . ($stateName === 'press' ? self::PRESS : self::HOVER);
                $moves = [];
                if ($state['move'] !== null) {
                    $moves['translate'] = $this->axis($state['move']['x']) . ' ' . $this->axis($state['move']['y']);
                }
                if ($state['scale'] !== null) {
                    $moves['scale'] = ValueSerializer::number($state['scale']);
                }
                $paints = [];
                foreach (['shadow' => 'box-shadow', 'background' => 'background-color', 'color' => 'color'] as $key => $property) {
                    if ($state[$key] !== null) {
                        $paints[$property] = $this->var($state[$key]);
                    }
                }
                if ($paints !== []) {
                    $rules[] = [$at, $paints];
                }
                if ($moves !== []) {
                    if ($guardMovement) {
                        $movement[] = [$at, $moves];
                    } else {
                        $rules[] = [$at, $moves];
                    }
                }
            }
        }

        $blocks = [['', $rules]];
        if (isset($hold, $keyframes, $failsafe)) {
            $blocks[] = ['@media ' . self::SCRIPTING . ($guardAll ? ' and ' . self::NO_PREFERENCE : ''), $hold];
            $blocks[] = ['@keyframes ' . $failsafe, $keyframes];
        }
        $noPreference = [...$guarded, ...$movement];
        if ($noPreference !== []) {
            $blocks[] = ['@media ' . self::NO_PREFERENCE, $noPreference];
        }
        if ($reduce !== []) {
            $blocks[] = ['@media ' . self::REDUCE, $reduce];
        }
        if (isset($print)) {
            $blocks[] = ['@media print', $print];
        }

        return $minify ? $this->minified($blocks) : $this->pretty($blocks, $mode);
    }

    /** The preset's duration: a spring easing's settle time when it has one, else the duration token. */
    private function duration(MotionPreset $preset): string
    {
        $own = $this->var($preset->duration);
        if ($preset->springToken === null) {
            return $own;
        }
        $spring = 'var(' . Naming::cssName($preset->springToken, $this->prefix) . '-duration, ' . $own . ')';

        return $preset->springToken === $preset->easing ? $spring : 'var(' . Naming::cssName($preset->easing, $this->prefix) . '-duration, ' . $spring . ')';
    }

    /** @param array{token: string, negate: bool}|null $axis */
    private function axis(?array $axis): string
    {
        if ($axis === null) {
            return '0';
        }
        $var = $this->var($axis['token']);

        return $axis['negate'] ? 'calc(-1 * ' . $var . ')' : $var;
    }

    /** @param array{0: int, 1: int} $sign */
    private function translate(array $sign, string $distance): string
    {
        $part = fn (int $s) => match ($s) {
            0 => '0',
            1 => $distance,
            default => 'calc(-1 * ' . $distance . ')',
        };

        return $part($sign[0]) . ' ' . $part($sign[1]);
    }

    /** "--vf-motion--duration": the double dash keeps helpers apart from token names. */
    private function helper(string $name): string
    {
        return '--' . $this->prefix . '-motion--' . $name;
    }

    private function var(string $token): string
    {
        return 'var(' . Naming::cssName($token, $this->prefix) . ')';
    }

    private static function attr(string $attribute, string $value): string
    {
        return '[' . $attribute . '="' . $value . '"]';
    }

    /** @param list<array{0: string, 1: list<array{0: string, 1: array<string, string>}>}> $blocks */
    private function pretty(array $blocks, string $mode): string
    {
        $out = '/* Variflow Tokens · motion · core ' . Version::VERSION . ' · reduced motion: ' . $mode . " */\n";
        $out .= '@layer ' . self::LAYER . " {\n";
        $parts = [];
        foreach ($blocks as [$media, $rules]) {
            $indent = $media === '' ? '  ' : '    ';
            $text = implode("\n", array_map(fn ($r) => $this->rule($r[0], $r[1], $indent), $rules));
            $parts[] = $media === '' ? $text : '  ' . $media . " {\n" . $text . "  }\n";
        }

        return $out . implode("\n", $parts) . "}\n";
    }

    /** @param array<string, string> $declarations */
    private function rule(string $selector, array $declarations, string $indent): string
    {
        $out = $indent . $selector . " {\n";
        foreach ($declarations as $property => $value) {
            $out .= $indent . '  ' . $property . ': ' . $value . ";\n";
        }

        return $out . $indent . "}\n";
    }

    /** @param list<array{0: string, 1: list<array{0: string, 1: array<string, string>}>}> $blocks */
    private function minified(array $blocks): string
    {
        $rule = fn (array $r) => str_replace([', ', ': '], [',', ':'], $r[0]) . '{' . implode(';', array_map(fn ($p, $v) => $p . ':' . $v, array_keys($r[1]), $r[1])) . '}';
        $out = '@layer ' . self::LAYER . '{';
        foreach ($blocks as [$media, $rules]) {
            $text = implode('', array_map($rule, $rules));
            $out .= $media === '' ? $text : str_replace(': ', ':', $media) . '{' . $text . '}';
        }

        return $out . "}\n";
    }
}
