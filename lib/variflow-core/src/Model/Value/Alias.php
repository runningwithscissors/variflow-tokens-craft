<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/** "{color.action.primary}". The target name isn't validated: a bad name just won't resolve. */
final class Alias implements Value
{
    public function __construct(public readonly string $target)
    {
    }

    public function references(): array
    {
        return [$this->target];
    }

    public function map(callable $fn): Value
    {
        return $this;
    }

    public function toArray(): string
    {
        return '{' . $this->target . '}';
    }
}
