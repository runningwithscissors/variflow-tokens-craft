<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class Color implements Value
{
    use Leaf;

    public const SPACES = [
        'srgb', 'srgb-linear', 'hsl', 'hwb', 'lab', 'lch', 'oklab', 'oklch',
        'display-p3', 'a98-rgb', 'prophoto-rgb', 'rec2020', 'xyz-d50', 'xyz-d65',
    ];

    /**
     * @param list<float|string> $components numbers, or "none"
     */
    public function __construct(
        public readonly string $colorSpace,
        public readonly array $components,
        public readonly float $alpha = 1.0,
        public readonly ?string $hex = null,
    ) {
    }

    public function toArray(): array
    {
        $out = ['colorSpace' => $this->colorSpace, 'components' => $this->components, 'alpha' => $this->alpha];
        if ($this->hex !== null) {
            $out['hex'] = $this->hex;
        }

        return $out;
    }
}
