<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Grid;

/**
 * One validated layout preset: "8/4" is two items spanning 8 and 4 columns.
 *
 * Below the `sm` breakpoint the items stack. With `tablet` spans they use those from `sm` until
 * `stackBelow`, wrapping into rows; from `stackBelow` up they use `spans`. Without, they stack
 * until `stackBelow`. `minSlot` is the fit width: the narrowest slot, in columns of the page grid,
 * this preset fits in when nested, so no item gets narrower than grid.minSpan.
 */
final class Preset
{
    /**
     * @param list<int>      $spans
     * @param list<int>|null $tablet
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly array $spans,
        public readonly string $stackBelow,
        public readonly ?array $tablet,
        public readonly int $minSlot,
    ) {
    }

    /** The narrowest slot (in page columns) where every item still gets at least $minSpan columns. */
    public static function minSlot(array $spans, int $columns, int $minSpan): int
    {
        return (int) min($columns, (int) ceil($minSpan * $columns / max(1, min($spans))));
    }

    /** @return array{name: string, label: string, spans: list<int>, stackBelow: string, tablet: list<int>|null, minSlot: int} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'spans' => $this->spans,
            'stackBelow' => $this->stackBelow,
            'tablet' => $this->tablet,
            'minSlot' => $this->minSlot,
        ];
    }
}
