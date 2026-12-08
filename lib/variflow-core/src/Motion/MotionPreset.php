<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

/**
 * One validated motion preset (1.5.0): an entrance (fade, move and scale, combined) or an
 * interaction (hover and press states that move, scale, or swap a shadow or colour). Timings are
 * token names, never literals; `springToken` is the spring the easing resolves to, whose settle
 * time ("<easing>-duration") the preset runs over instead of its own duration.
 */
final class MotionPreset
{
    public const ENTRANCE = 'entrance';
    public const INTERACTION = 'interaction';
    /** Where a move starts, as [x, y] signs: "below" starts lower and rises into place. */
    public const FROM = ['below' => [0, 1], 'above' => [0, -1], 'start' => [-1, 0], 'end' => [1, 0]];
    public const STATES = ['hover', 'press'];
    /** What an interaction state may change, and the CSS property each sets. */
    public const STATE_PROPERTIES = ['move' => 'translate', 'scale' => 'scale', 'shadow' => 'box-shadow', 'background' => 'background-color', 'color' => 'color'];

    /**
     * @param array<string, array{move: ?array{x: ?array{token: string, negate: bool}, y: ?array{token: string, negate: bool}}, scale: ?float, shadow: ?string, background: ?string, color: ?string}> $states
     *        interaction states, by name (hover, press)
     * @param array<string, mixed> $preview resolved values at the root, for pickers and the CP
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly string $label,
        public readonly ?string $description,
        public readonly string $duration,
        public readonly string $easing,
        public readonly ?string $delay,
        public readonly ?string $springToken,
        public readonly bool $fade = false,
        public readonly ?string $moveFrom = null,
        public readonly ?string $moveDistance = null,
        public readonly ?float $scale = null,
        public readonly array $states = [],
        public readonly array $preview = [],
    ) {
    }

    public function isEntrance(): bool
    {
        return $this->kind === self::ENTRANCE;
    }

    /** The attribute that applies it: data-vf-enter or data-vf-interact. */
    public function attribute(): string
    {
        return $this->isEntrance() ? MotionCompiler::ENTER_ATTRIBUTE : MotionCompiler::INTERACT_ATTRIBUTE;
    }

    /** Whether it moves or scales: what reduced motion takes away. */
    public function moves(): bool
    {
        if ($this->isEntrance()) {
            return $this->moveFrom !== null || $this->scale !== null;
        }
        foreach ($this->states as $state) {
            if ($state['move'] !== null || $state['scale'] !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> the manifest's entry */
    public function toArray(): array
    {
        $out = [
            'name' => $this->name,
            'kind' => $this->kind,
            'ref' => \BisonDigital\Variflow\Core\Model\Reference::MOTION_PREFIX . $this->name,
            'attribute' => $this->attribute(),
            'label' => $this->label,
            'description' => $this->description,
            'duration' => $this->duration,
            'easing' => $this->easing,
            'delay' => $this->delay,
            'spring' => $this->springToken,
        ];
        if ($this->isEntrance()) {
            $out += [
                'fade' => $this->fade,
                'move' => $this->moveFrom === null ? null : ['from' => $this->moveFrom, 'distance' => $this->moveDistance],
                'scale' => $this->scale,
            ];
        } else {
            $states = [];
            foreach ($this->states as $name => $state) {
                $states[$name] = array_filter($state, fn ($v) => $v !== null);
            }
            $out['states'] = $states === [] ? new \stdClass() : $states;
        }
        $out['preview'] = $this->preview;

        return $out;
    }
}
