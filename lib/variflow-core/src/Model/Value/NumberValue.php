<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class NumberValue implements Value
{
    use Leaf;

    public function __construct(public readonly int|float $value)
    {
    }

    public function toArray(): int|float
    {
        return $this->value;
    }
}
