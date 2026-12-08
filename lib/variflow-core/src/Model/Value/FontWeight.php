<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class FontWeight implements Value
{
    use Leaf;

    /** DTCG keyword => numeric weight. */
    public const KEYWORDS = [
        'thin' => 100, 'hairline' => 100,
        'extra-light' => 200, 'ultra-light' => 200,
        'light' => 300,
        'normal' => 400, 'regular' => 400, 'book' => 400,
        'medium' => 500,
        'semi-bold' => 600, 'demi-bold' => 600,
        'bold' => 700,
        'extra-bold' => 800, 'ultra-bold' => 800,
        'black' => 900, 'heavy' => 900,
        'extra-black' => 950, 'ultra-black' => 950,
    ];

    public function __construct(
        public readonly int|float $weight,
        public readonly ?string $keyword = null,
    ) {
    }

    public function toArray(): int|float|string
    {
        return $this->keyword ?? $this->weight;
    }
}
