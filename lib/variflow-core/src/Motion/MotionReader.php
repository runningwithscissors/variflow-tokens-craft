<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\MotionPresets;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\CubicBezier;
use BisonDigital\Variflow\Core\Model\Value\Dimension;
use BisonDigital\Variflow\Core\Model\Value\Duration;
use BisonDigital\Variflow\Core\Model\Value\Value;
use BisonDigital\Variflow\Core\Parser\ValueParser;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Validate\Issue;

/**
 * Reads and checks a token file's motion presets (1.5.0), from `$extensions.variflow` on the
 * `motion` group. Without them nothing here applies, so other files validate and compile as
 * before.
 *
 * Errors: a preset that isn't an object with a slug name, a duration and an easing; a name used
 * twice (across entrances and interactions: one attribute value, one preset); a reference that
 * doesn't resolve or names the wrong type; a literal where a token belongs; a bad reducedMotion,
 * stagger or reduced-motion value. Warnings (docs/motion.md §2): an entrance longer than 1s, a
 * move of more than 64px, and a spring easing that settles after 1.5s.
 */
final class MotionReader
{
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/';
    public const LONG_MS = 1000.0;
    public const FAR_PX = 64.0;
    public const SPRING_SLOW_MS = 1500;
    private const REM_PX = 16.0;
    private const ENTRANCE_KEYS = ['name', 'label', 'description', 'fade', 'move', 'scale', 'duration', 'easing', 'delay'];
    private const INTERACTION_KEYS = ['name', 'label', 'description', 'hover', 'press', 'duration', 'easing'];
    private const STATE_KEYS = ['move', 'scale', 'shadow', 'background', 'color'];
    /** Types a reduced-motion value may change: the motion tokens. */
    private const REDUCED_TYPES = [TokenType::Duration, TokenType::CubicBezier, TokenType::Transition, TokenType::Dimension, TokenType::Number];

    private ValueSerializer $serializer;
    private ValueParser $values;

    // Per-read state.
    private TokenSet $set;
    private MotionPresets $presets;
    private ?string $rootScheme = null;
    /** @var list<Issue> */
    private array $issues = [];

    public function __construct(private readonly Resolver $resolver = new Resolver())
    {
        $this->serializer = new ValueSerializer();
        $this->values = new ValueParser();
    }

    public function read(TokenSet $set): MotionRead
    {
        if ($set->motion === null) {
            return new MotionRead(null);
        }
        $this->set = $set;
        $this->presets = $set->motion;
        $this->issues = [];
        $this->rootScheme = $set->defaultScheme !== null && $set->scheme($set->defaultScheme) !== null ? $set->defaultScheme : null;
        $raw = $set->motion->raw;
        $base = $set->motion->pointer;

        $names = [];
        $entrances = [];
        foreach ($this->list($raw, 'entrances') as $i => $item) {
            $preset = $this->entrance($item, $base . '/entrances/' . $i, $i + 1, $names);
            if ($preset !== null) {
                $entrances[] = $preset;
            }
        }
        $interactions = [];
        foreach ($this->list($raw, 'interactions') as $i => $item) {
            $preset = $this->interaction($item, $base . '/interactions/' . $i, $i + 1, $names);
            if ($preset !== null) {
                $interactions[] = $preset;
            }
        }

        $stagger = null;
        $staggerPreview = null;
        if (array_key_exists('stagger', $raw) && $raw['stagger'] !== null) {
            $stagger = $this->tokenRef($raw['stagger'], $base . '/stagger', 'stagger', TokenType::Duration, 'a duration');
            if ($stagger !== null) {
                $staggerPreview = $this->css($this->resolved($stagger));
            }
        }

        $mode = $raw['reducedMotion'] ?? Motion::SOFTEN;
        if (! is_string($mode) || ! in_array($mode, Motion::MODES, true)) {
            $this->error('motion_reduced_invalid', sprintf('reducedMotion must be "soften" (the default: entrances become short fades, nothing moves), "off" (no motion) or "none" (no reduced-motion rules); it is %s.', self::shown($mode)), $base . '/reducedMotion');
            $mode = Motion::SOFTEN;
        }
        $this->reducedIssues($raw);

        if (self::hasErrors($this->issues)) {
            return new MotionRead(null, $this->issues);
        }

        return new MotionRead(new Motion($entrances, $interactions, $stagger, $mode, $set->motion->reduced, $staggerPreview), $this->issues);
    }

    // -- presets ---------------------------------------------------------------------------------

    /**
     * @param array<string, true> $names
     */
    private function entrance(mixed $raw, string $at, int $n, array &$names): ?MotionPreset
    {
        $head = $this->head($raw, $at, $n, 'entrance', $names, self::ENTRANCE_KEYS);
        if ($head === null) {
            return null;
        }
        [$name, $label, $description] = $head;
        $before = count($this->issues);

        $fade = $raw['fade'] ?? false;
        if (! is_bool($fade)) {
            $this->error('motion_preset_invalid', sprintf('Entrance "%s" has "fade" %s; use true or false.', $name, self::shown($fade)), $at . '/fade', ['preset' => $name]);
            $fade = false;
        }
        $from = null;
        $distance = null;
        $px = null;
        if (array_key_exists('move', $raw) && $raw['move'] !== null) {
            $move = $raw['move'];
            if (! is_array($move) || ! isset(MotionPreset::FROM[$move['from'] ?? ''])) {
                $this->error('motion_preset_invalid', sprintf('Entrance "%s" needs "move": { "from": "below", "above", "start" or "end", "distance": "{motion.distance.short}" }.', $name), $at . '/move', ['preset' => $name]);
            } else {
                $from = (string) $move['from'];
                $distance = $this->tokenRef($move['distance'] ?? null, $at . '/move' . (array_key_exists('distance', $move) ? '/distance' : ''), sprintf('Entrance "%s" move distance', $name), TokenType::Dimension, 'a dimension', $name);
                $px = $distance === null ? null : $this->px($distance);
            }
        }
        $scale = null;
        if (array_key_exists('scale', $raw) && $raw['scale'] !== null) {
            $s = is_array($raw['scale']) ? ($raw['scale']['from'] ?? null) : null;
            if (! is_int($s) && ! is_float($s) || $s < 0 || $s > 4) {
                $this->error('motion_preset_invalid', sprintf('Entrance "%s" needs "scale": { "from": 0.96 }, a number from 0 to 4 (1 is its own size).', $name), $at . '/scale', ['preset' => $name]);
            } else {
                $scale = (float) $s;
            }
        }
        if ($fade === false && $from === null && $scale === null && count($this->issues) === $before) {
            $this->error('motion_preset_invalid', sprintf('Entrance "%s" doesn\'t do anything: give it "fade": true, a "move", a "scale", or a combination.', $name), $at, ['preset' => $name]);
        }

        [$duration, $easing, $delay, $spring, $settle] = $this->timing($raw, $at, sprintf('Entrance "%s"', $name), $name, true);
        if (self::hasErrors(array_slice($this->issues, $before)) || $duration === null || $easing === null) {
            return null;
        }

        // Warnings: long, far, slow spring.
        $ms = $settle ?? $this->ms($duration);
        if ($settle !== null && $settle > self::SPRING_SLOW_MS) {
            $this->warning('motion_preset_spring_slow', sprintf('Entrance "%s" uses the spring "%s", which settles in %s. Springs that take longer than 1.5s feel sluggish; make it stiffer or shorter.', $name, $spring, self::seconds($settle)), $at . '/easing', ['preset' => $name, 'ms' => $settle]);
        } elseif ($ms !== null && $ms > self::LONG_MS) {
            $this->warning('motion_entrance_long', sprintf('Entrance "%s" takes %s. Entrances longer than 1s keep people waiting; keep them to 1s or less.', $name, self::seconds($ms)), $at . ($settle !== null ? '/easing' : '/duration'), ['preset' => $name, 'ms' => $ms]);
        }
        if ($px !== null && $px > self::FAR_PX) {
            $this->warning('motion_move_far', sprintf('Entrance "%s" moves %spx. Moves of more than 64px are distracting and can make people feel unwell; keep them short.', $name, ValueSerializer::number($px)), $at . '/move/distance', ['preset' => $name, 'px' => $px]);
        }

        $preview = [
            'duration' => self::msCss($ms),
            'delay' => $delay === null ? '0ms' : $this->css($this->resolved($delay)),
            'easing' => $this->css($this->resolved($easing)),
            'opacity' => $fade ? '0' : null,
            'translate' => $from === null ? null : self::translate(MotionPreset::FROM[$from], (string) $this->css($this->resolved((string) $distance))),
            'scale' => $scale === null ? null : ValueSerializer::number($scale),
        ];

        return new MotionPreset(MotionPreset::ENTRANCE, $name, $label, $description, $duration, $easing, $delay, $spring, $fade, $from, $distance, $scale, [], $preview);
    }

    /**
     * @param array<string, true> $names
     */
    private function interaction(mixed $raw, string $at, int $n, array &$names): ?MotionPreset
    {
        $head = $this->head($raw, $at, $n, 'interaction', $names, self::INTERACTION_KEYS);
        if ($head === null) {
            return null;
        }
        [$name, $label, $description] = $head;
        $before = count($this->issues);

        $states = [];
        foreach (MotionPreset::STATES as $stateName) {
            if (! array_key_exists($stateName, $raw) || $raw[$stateName] === null) {
                continue;
            }
            $state = $this->state($raw[$stateName], $at . '/' . $stateName, $name, $stateName);
            if ($state !== null) {
                $states[$stateName] = $state;
            }
        }
        if ($states === [] && count($this->issues) === $before) {
            $this->error('motion_preset_invalid', sprintf('Interaction "%s" doesn\'t do anything: give it a "hover" (also used for keyboard focus) or "press" state that moves, scales, or changes the shadow, background or color.', $name), $at, ['preset' => $name]);
        }

        [$duration, $easing, , $spring, $settle] = $this->timing($raw, $at, sprintf('Interaction "%s"', $name), $name, false);
        if (self::hasErrors(array_slice($this->issues, $before)) || $duration === null || $easing === null) {
            return null;
        }
        if ($settle !== null && $settle > self::SPRING_SLOW_MS) {
            $this->warning('motion_preset_spring_slow', sprintf('Interaction "%s" uses the spring "%s", which settles in %s. Springs that take longer than 1.5s feel sluggish; make it stiffer or shorter.', $name, $spring, self::seconds($settle)), $at . '/easing', ['preset' => $name, 'ms' => $settle]);
        }

        $preview = ['duration' => self::msCss($settle ?? $this->ms($duration)), 'delay' => '0ms', 'easing' => $this->css($this->resolved($easing))];
        foreach ($states as $stateName => $state) {
            $out = [];
            if ($state['move'] !== null) {
                $part = function (?array $axis): string {
                    if ($axis === null) {
                        return '0';
                    }
                    $value = (string) $this->css($this->resolved($axis['token']));

                    return $axis['negate'] ? self::negate($value) : $value;
                };
                $out['translate'] = $part($state['move']['x']) . ' ' . $part($state['move']['y']);
                foreach (['x', 'y'] as $axis) {
                    $px = $state['move'][$axis] === null ? null : $this->px($state['move'][$axis]['token']);
                    if ($px !== null && $px > self::FAR_PX) {
                        $this->warning('motion_move_far', sprintf('Interaction "%s" moves %spx on %s. Moves of more than 64px are distracting; keep them short.', $name, ValueSerializer::number($px), $stateName), $at . '/' . $stateName . '/move/' . $axis, ['preset' => $name, 'px' => $px]);
                    }
                }
            }
            if ($state['scale'] !== null) {
                $out['scale'] = ValueSerializer::number($state['scale']);
            }
            foreach (['shadow' => 'box-shadow', 'background' => 'background-color', 'color' => 'color'] as $key => $property) {
                if ($state[$key] !== null) {
                    $out[$property] = $this->css($this->resolved($state[$key]));
                }
            }
            $preview[$stateName] = $out;
        }

        return new MotionPreset(MotionPreset::INTERACTION, $name, $label, $description, $duration, $easing, null, $spring, false, null, null, null, $states, $preview);
    }

    /** @return array{move: ?array, scale: ?float, shadow: ?string, background: ?string, color: ?string}|null */
    private function state(mixed $raw, string $at, string $name, string $stateName): ?array
    {
        $what = sprintf('Interaction "%s" %s', $name, $stateName);
        if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $this->error('motion_preset_invalid', sprintf('%s must be an object: { "move": { "y": "-{motion.distance.short}" }, "shadow": "{shadow.raised}" }.', $what), $at, ['preset' => $name]);

            return null;
        }
        foreach (array_keys($raw) as $key) {
            if (! in_array($key, self::STATE_KEYS, true)) {
                $this->warning('motion_key_unknown', sprintf('%s has "%s", which isn\'t a motion setting; it is ignored. Use move, scale, shadow, background or color.', $what, $key), $at . '/' . $key, ['preset' => $name]);
            }
        }
        $state = ['move' => null, 'scale' => null, 'shadow' => null, 'background' => null, 'color' => null];
        if (array_key_exists('move', $raw)) {
            $move = $raw['move'];
            if (! is_array($move) || (! isset($move['x']) && ! isset($move['y']))) {
                $this->error('motion_preset_invalid', sprintf('%s needs "move": { "x": …, "y": … } with a dimension token for either, such as "-{motion.distance.short}" (up).', $what), $at . '/move', ['preset' => $name]);
            } else {
                $axes = ['x' => null, 'y' => null];
                foreach (['x', 'y'] as $axis) {
                    if (isset($move[$axis])) {
                        $ref = $this->tokenRef($move[$axis], $at . '/move/' . $axis, $what . ' move ' . $axis, TokenType::Dimension, 'a dimension', $name, true);
                        $axes[$axis] = $ref === null ? null : ['token' => ltrim($ref, '-'), 'negate' => str_starts_with($ref, '-')];
                    }
                }
                $state['move'] = $axes['x'] === null && $axes['y'] === null ? null : $axes;
            }
        }
        if (array_key_exists('scale', $raw)) {
            $s = $raw['scale'];
            if ((! is_int($s) && ! is_float($s)) || $s < 0 || $s > 4) {
                $this->error('motion_preset_invalid', sprintf('%s has "scale" %s; use a number from 0 to 4, such as 1.02.', $what, self::shown($s)), $at . '/scale', ['preset' => $name]);
            } else {
                $state['scale'] = (float) $s;
            }
        }
        foreach (['shadow' => [TokenType::Shadow, 'a shadow'], 'background' => [TokenType::Color, 'a color'], 'color' => [TokenType::Color, 'a color']] as $key => [$type, $label]) {
            if (array_key_exists($key, $raw)) {
                $state[$key] = $this->tokenRef($raw[$key], $at . '/' . $key, $what . ' ' . $key, $type, $label, $name);
            }
        }
        if ($state === ['move' => null, 'scale' => null, 'shadow' => null, 'background' => null, 'color' => null]) {
            return null;
        }

        return $state;
    }

    /**
     * Name, label and description, with the structure and name checks.
     *
     * @param array<string, true> $names
     * @param list<string>        $keys
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    private function head(mixed $raw, string $at, int $n, string $kind, array &$names, array $keys): ?array
    {
        if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $this->error('motion_preset_invalid', sprintf('%s %d must be an object with a name, a duration and an easing.', ucfirst($kind), $n), $at);

            return null;
        }
        $name = $raw['name'] ?? null;
        if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
            $this->error('motion_preset_invalid', sprintf('%s %d needs a "name" of lower-case letters, digits and "-", such as "rise" (it is the attribute value).', ucfirst($kind), $n), $at . (array_key_exists('name', $raw) ? '/name' : ''));

            return null;
        }
        if (isset($names[$name])) {
            $this->error('motion_preset_duplicate', sprintf('Two motion presets are named "%s". Names must be unique across entrances and interactions.', $name), $at . '/name', ['preset' => $name]);

            return null;
        }
        $names[$name] = true;
        $label = $raw['label'] ?? ucfirst(str_replace('-', ' ', $name));
        if (! is_string($label) || trim($label) === '') {
            $this->error('motion_preset_invalid', sprintf('Motion preset "%s" has a "label" that isn\'t text.', $name), $at . '/label', ['preset' => $name]);

            return null;
        }
        $description = $raw['description'] ?? null;
        $description = is_string($description) && trim($description) !== '' ? trim($description) : null;
        foreach (array_keys($raw) as $key) {
            if (! in_array($key, $keys, true)) {
                $this->warning('motion_key_unknown', sprintf('%s "%s" has "%s", which isn\'t a motion setting; it is ignored. Use %s.', ucfirst($kind), $name, $key, implode(', ', $keys)), $at . '/' . $key, ['preset' => $name]);
            }
        }

        return [$name, trim($label), $description];
    }

    /**
     * The duration, easing and delay tokens, the spring the easing resolves to and its settle time.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?int}
     */
    private function timing(array $raw, string $at, string $what, string $name, bool $delay): array
    {
        $duration = $this->tokenRef($raw['duration'] ?? null, $at . (array_key_exists('duration', $raw) ? '/duration' : ''), $what . ' duration', TokenType::Duration, 'a duration', $name);
        $easing = $this->tokenRef($raw['easing'] ?? null, $at . (array_key_exists('easing', $raw) ? '/easing' : ''), $what . ' easing', TokenType::CubicBezier, 'a cubicBezier easing', $name);
        $delayToken = null;
        if ($delay && array_key_exists('delay', $raw) && $raw['delay'] !== null) {
            $delayToken = $this->tokenRef($raw['delay'], $at . '/delay', $what . ' delay', TokenType::Duration, 'a duration', $name);
        }
        [$spring, $settle] = $easing === null ? [null, null] : $this->spring($easing);

        return [$duration, $easing, $delayToken, $spring, $settle];
    }

    /**
     * The spring an easing token is, or refers to (through aliases), and its settle time at the
     * root. A preset naming it runs over that settle time (its "-duration"), or the curve is
     * squeezed. An easing that's a spring only in some scheme names itself: those blocks declare
     * its "-duration".
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function spring(string $easing): array
    {
        $name = (string) $this->set->followRenames($easing);
        $resolved = $this->resolved($name);
        $root = $resolved instanceof CubicBezier && $resolved->spring !== null ? SpringSampler::settleMs($resolved->spring) : null;
        // The token that holds the spring: follow aliases from the named token.
        $owner = $name;
        for ($i = 0; $i < 20; $i++) {
            $value = $this->set->get($owner)?->value;
            if (! $value instanceof Alias) {
                break;
            }
            $owner = (string) $this->set->followRenames($value->target);
        }
        $value = $this->set->get($owner)?->value;
        if ($value instanceof CubicBezier && $value->spring !== null) {
            return [$owner, $root ?? SpringSampler::settleMs($value->spring)];
        }
        foreach ($this->set->schemes as $scheme) {
            $override = $scheme->override($name);
            if ($override === null) {
                continue;
            }
            try {
                $parsed = $this->values->parseField(TokenType::CubicBezier, $override->raw)->value;
            } catch (\Throwable) {
                continue;
            }
            if ($parsed instanceof CubicBezier && $parsed->spring !== null) {
                return [$name, $root];
            }
        }

        return [null, $root];
    }

    /**
     * A token reference, checked: "{motion.duration.quick}" (or "-{…}" where $negatable). Returns
     * the token name ("-" kept in front when negated), or null with an issue.
     */
    private function tokenRef(mixed $raw, string $at, string $what, TokenType $type, string $typeLabel, ?string $preset = null, bool $negatable = false): ?string
    {
        $params = $preset === null ? [] : ['preset' => $preset];
        $negate = false;
        if (is_string($raw) && $negatable && str_starts_with(trim($raw), '-')) {
            $negate = true;
            $raw = substr(trim($raw), 1);
        }
        $target = is_string($raw) ? Reference::aliasTarget($raw) : null;
        if ($target === null) {
            $this->error('motion_preset_invalid', sprintf('%s must be a token reference such as "{%s}"%s; it is %s. Motion uses the file\'s own tokens, never literal values.', $what, self::example($type), $negatable ? ' (or "-{…}" for the other way)' : '', self::shown($raw)), $at, $params);

            return null;
        }
        if (! $this->set->resolvesToToken($target)) {
            $this->error('motion_reference_unresolved', sprintf('%s refers to "{%s}", which doesn\'t exist.', $what, $target), $at, $params + ['target' => $target]);

            return null;
        }
        $actual = $this->resolver->typeOf($this->set, (string) $this->set->followRenames($target));
        if ($actual !== $type) {
            $this->error('motion_reference_type', sprintf('%s refers to "{%s}", which is %s; it must be %s token.', $what, $target, $actual === null ? 'untyped' : 'a ' . $actual->value . ' token', $typeLabel), $at, $params + ['target' => $target, 'expected' => $type->value]);

            return null;
        }

        return ($negate ? '-' : '') . $target;
    }

    private function reducedIssues(array $raw): void
    {
        if (! array_key_exists('reduced', $raw)) {
            return;
        }
        $at = $this->presets->pointer . '/reduced';
        if (! is_array($raw['reduced']) || ($raw['reduced'] !== [] && array_is_list($raw['reduced']))) {
            $this->error('motion_reduced_invalid', 'reduced must be an object of reduced-motion values: { "motion.duration.gentle": "100ms" }.', $at);

            return;
        }
        foreach ($this->presets->reduced as $token => $override) {
            $where = [$override->origin, $override->pointer, $override->line];
            if (! $this->set->has($token)) {
                $this->issues[] = Issue::error('motion_reduced_invalid', sprintf('The reduced-motion values set "%s", which isn\'t a token.', $token), ['token' => $token], $token, null, ...$where);
                continue;
            }
            $type = $this->resolver->typeOf($this->set, $token);
            if ($type === null || ! in_array($type, self::REDUCED_TYPES, true)) {
                $this->issues[] = Issue::error('motion_reduced_invalid', sprintf('The reduced-motion values set "%s", a %s token. Only motion tokens (durations, easings, transitions, distances and numbers) have reduced-motion values.', $token, $type?->value ?? 'untyped'), ['token' => $token], $token, null, ...$where);
                continue;
            }
            $parsed = $this->values->parseField($type, $override->raw);
            if (! $parsed->isValid()) {
                $this->issues[] = Issue::error('motion_reduced_invalid', sprintf('The reduced-motion value of "%s" isn\'t a valid %s: %s.', $token, $type->value, $parsed->error ?? 'it can\'t be read'), ['token' => $token], $token, null, ...$where);
                continue;
            }
            if ($parsed->value instanceof Alias && ! $this->set->resolvesToToken($parsed->value->target)) {
                $this->issues[] = Issue::error('motion_reduced_invalid', sprintf('The reduced-motion value of "%s" refers to "{%s}", which doesn\'t exist.', $token, $parsed->value->target), ['token' => $token], $token, null, ...$where);
            }
        }
    }

    // -- values ------------------------------------------------------------------------------------

    /** @return list<mixed> */
    private function list(array $raw, string $key): array
    {
        if (! array_key_exists($key, $raw) || $raw[$key] === null) {
            return [];
        }
        if (! is_array($raw[$key]) || ($raw[$key] !== [] && ! array_is_list($raw[$key]))) {
            $this->error('motion_preset_invalid', sprintf('%s must be a list of presets: [{ "name": "rise", "fade": true, "duration": "{motion.duration.gentle}", "easing": "{motion.easing.enter}" }].', $key), $this->presets->pointer . '/' . $key);

            return [];
        }

        return $raw[$key];
    }

    private function resolved(string $name): ?Value
    {
        $r = $this->resolver->resolve($this->set, Reference::token((string) $this->set->followRenames($name)), $this->rootScheme);

        return $r->resolved ? $r->value : null;
    }

    private function css(?Value $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $out = $this->serializer->serialize($value);

        return is_string($out) ? $out : null;
    }

    private function ms(string $token): ?float
    {
        $value = $this->resolved($token);

        return $value instanceof Duration ? ($value->unit === 's' ? $value->value * 1000 : $value->value) : null;
    }

    private function px(string $token): ?float
    {
        $value = $this->resolved($token);
        if (! $value instanceof Dimension) {
            return null;
        }

        return match ($value->unit) {
            'px' => $value->value,
            'rem', 'em' => $value->value * self::REM_PX,
            default => null,
        };
    }

    /** @param array{0: int, 1: int} $sign */
    private static function translate(array $sign, string $distance): string
    {
        $part = fn (int $s) => match ($s) {
            0 => '0',
            1 => $distance,
            default => self::negate($distance),
        };

        return $part($sign[0]) . ' ' . $part($sign[1]);
    }

    public static function negate(string $value): string
    {
        return str_starts_with($value, '-') ? substr($value, 1) : (str_starts_with($value, 'var(') || str_starts_with($value, 'calc(') ? 'calc(-1 * ' . $value . ')' : '-' . $value);
    }

    private static function msCss(?float $ms): ?string
    {
        return $ms === null ? null : ValueSerializer::number($ms) . 'ms';
    }

    private static function seconds(float|int $ms): string
    {
        return $ms >= 1000 ? ValueSerializer::number(round($ms / 1000, 2)) . 's' : ValueSerializer::number($ms) . 'ms';
    }

    private static function example(TokenType $type): string
    {
        return match ($type) {
            TokenType::Duration => 'motion.duration.gentle',
            TokenType::CubicBezier => 'motion.easing.enter',
            TokenType::Dimension => 'motion.distance.short',
            TokenType::Shadow => 'shadow.raised',
            default => 'color.surface.raised',
        };
    }

    private static function shown(mixed $value): string
    {
        return match (true) {
            is_string($value) => '"' . $value . '"',
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'missing',
            is_int($value), is_float($value) => ValueSerializer::number($value),
            default => 'a ' . (is_array($value) ? (array_is_list($value) ? 'list' : 'object') : gettype($value)),
        };
    }

    /** @param array<string, mixed> $params */
    private function error(string $code, string $message, string $pointer, array $params = []): void
    {
        $this->issues[] = Issue::error($code, $message, $params, null, null, $this->presets->origin, $pointer, $this->presets->lineOf($pointer));
    }

    /** @param array<string, mixed> $params */
    private function warning(string $code, string $message, string $pointer, array $params = []): void
    {
        $this->issues[] = Issue::warning($code, $message, $params, null, null, $this->presets->origin, $pointer, $this->presets->lineOf($pointer));
    }

    /** @param list<Issue> $issues */
    private static function hasErrors(array $issues): bool
    {
        foreach ($issues as $issue) {
            if ($issue->isError()) {
                return true;
            }
        }

        return false;
    }
}
