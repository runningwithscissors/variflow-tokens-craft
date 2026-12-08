<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class Duration implements Value
{
    use Leaf;

    public const UNITS = ['ms', 's'];

    public function __construct(
        public readonly float $value,
        public readonly string $unit,
    ) {
    }

    public function toArray(): array
    {
        return ['value' => $this->value, 'unit' => $this->unit];
    }
}
