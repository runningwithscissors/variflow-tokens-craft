<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/** Shared behaviour for values with no sub-values. */
trait Leaf
{
    public function references(): array
    {
        return [];
    }

    public function map(callable $fn): Value
    {
        return $this;
    }
}
