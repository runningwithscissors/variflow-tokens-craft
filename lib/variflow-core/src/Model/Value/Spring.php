<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/**
 * A spring easing (1.4.0), the Variflow extension on a cubicBezier token
 * ($extensions.variflow.spring). Figma's two kinds:
 *
 * - time-based: a duration (ms) and a bounce from -1 to 1;
 * - physics-based: stiffness (> 0), damping (>= 0) and mass (> 0), with no fixed duration.
 *
 * Motion\SpringSampler turns either into the CSS linear() easing and its settle time.
 */
final class Spring
{
    public const TIME = 'time';
    public const PHYSICS = 'physics';

    private function __construct(
        public readonly string $kind,
        public readonly ?float $durationMs,
        public readonly ?float $bounce,
        public readonly ?float $stiffness,
        public readonly ?float $damping,
        public readonly ?float $mass,
        /** The duration as written ("500ms", {"value": 0.5, "unit": "s"}), for toArray(). */
        public readonly ?Duration $duration = null,
    ) {
    }

    public static function timeBased(Duration $duration, float $bounce): self
    {
        $ms = $duration->unit === 's' ? $duration->value * 1000 : $duration->value;

        return new self(self::TIME, $ms, $bounce, null, null, null, $duration);
    }

    public static function physics(float $stiffness, float $damping, float $mass = 1.0): self
    {
        return new self(self::PHYSICS, null, null, $stiffness, $damping, $mass);
    }

    public function isPhysics(): bool
    {
        return $this->kind === self::PHYSICS;
    }

    /** @return array<string, mixed> the spring as the token file writes it */
    public function toArray(): array
    {
        if ($this->isPhysics()) {
            return ['stiffness' => $this->stiffness, 'damping' => $this->damping, 'mass' => $this->mass];
        }

        return ['duration' => $this->duration?->toArray(), 'bounce' => $this->bounce];
    }
}
