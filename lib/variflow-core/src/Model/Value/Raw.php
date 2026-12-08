<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/** A value kept as written: unsupported types, invalid values, untyped literals. */
final class Raw implements Value
{
    use Leaf;

    public function __construct(public readonly mixed $data)
    {
    }

    public function toArray(): mixed
    {
        return $this->data;
    }
}
