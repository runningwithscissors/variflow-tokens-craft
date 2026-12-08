<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/**
 * An easing curve (DTCG cubicBezier, 1.4.0): [x1, y1, x2, y2], x between 0 and 1.
 *
 * Two Variflow extensions ride on it, and the Bézier stays the fallback other tools read:
 * - $spring ($extensions.variflow.spring): compiles to a sampled linear() easing;
 * - $linear ($extensions.variflow.linear): a linear() easing kept as imported from CSS, which
 *   compiles back unchanged. The Bézier is its nearest fit.
 */
final class CubicBezier implements Value
{
    use Leaf;

    public function __construct(
        public readonly float $x1,
        public readonly float $y1,
        public readonly float $x2,
        public readonly float $y2,
        public readonly ?Spring $spring = null,
        public readonly ?string $linear = null,
    ) {
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} */
    public function points(): array
    {
        return [$this->x1, $this->y1, $this->x2, $this->y2];
    }

    /** Whether CSS gets a linear() easing with this Bézier as the @supports fallback. */
    public function compilesToLinear(): bool
    {
        return $this->spring !== null || $this->linear !== null;
    }

    public function toArray(): array
    {
        if (! $this->compilesToLinear()) {
            return $this->points();
        }

        return array_filter(['bezier' => $this->points(), 'spring' => $this->spring?->toArray(), 'linear' => $this->linear], fn ($v) => $v !== null);
    }
}
