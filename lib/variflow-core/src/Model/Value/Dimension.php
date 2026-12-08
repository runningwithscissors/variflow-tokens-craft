<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class Dimension implements Value
{
    use Leaf;

    public const STANDARD_UNITS = ['px', 'rem'];

    public const OTHER_UNITS = [
        'em', '%', 'vw', 'vh', 'vmin', 'vmax', 'svh', 'lvh', 'dvh', 'svw', 'lvw', 'dvw',
        'ch', 'ex', 'cap', 'ic', 'lh', 'rlh', 'cqw', 'cqh', 'cqi', 'cqb', 'cqmin', 'cqmax',
        'pt', 'pc', 'cm', 'mm', 'in', 'q',
    ];

    public function __construct(
        public readonly float $value,
        public readonly string $unit,
    ) {
    }

    public function isStandardUnit(): bool
    {
        return in_array($this->unit, self::STANDARD_UNITS, true);
    }

    public function toArray(): array
    {
        return ['value' => $this->value, 'unit' => $this->unit];
    }
}
