<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/** A token value. Composite values may contain aliases in their fields. */
interface Value
{
    /** @return list<string> token names this value refers to, nested ones included */
    public function references(): array;

    /**
     * Return a copy with every directly held sub-value passed through $fn.
     * Leaf values return themselves.
     *
     * @param callable(Value): Value $fn
     */
    public function map(callable $fn): Value;

    /** Plain data for snapshots and debugging. */
    public function toArray(): mixed;
}
