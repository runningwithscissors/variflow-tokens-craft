<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

use BisonDigital\Variflow\Core\Model\TokenType;

/**
 * A DTCG transition (1.4.0): duration, delay and timing function, each a value or an Alias.
 * Compiles to "<duration> <easing> <delay>", with no property: templates write
 * `transition: opacity var(--vf-…)`.
 */
final class Transition implements Value
{
    /** Field => the type it holds. */
    public const FIELDS = [
        'duration' => TokenType::Duration,
        'delay' => TokenType::Duration,
        'timingFunction' => TokenType::CubicBezier,
    ];

    public function __construct(
        public readonly Value $duration,
        public readonly Value $delay,
        public readonly Value $timingFunction,
    ) {
    }

    /** @return array<string, Value> */
    public function fields(): array
    {
        return ['duration' => $this->duration, 'delay' => $this->delay, 'timingFunction' => $this->timingFunction];
    }

    public function references(): array
    {
        $refs = [];
        foreach ($this->fields() as $field) {
            array_push($refs, ...$field->references());
        }

        return array_values(array_unique($refs));
    }

    public function map(callable $fn): Value
    {
        return new self($fn($this->duration), $fn($this->delay), $fn($this->timingFunction));
    }

    public function toArray(): array
    {
        return array_map(fn (Value $v) => $v->toArray(), $this->fields());
    }
}
