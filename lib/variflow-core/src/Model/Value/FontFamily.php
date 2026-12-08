<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class FontFamily implements Value
{
    use Leaf;

    /** @param list<string> $families */
    public function __construct(public readonly array $families)
    {
    }

    public function toArray(): array
    {
        return $this->families;
    }
}
