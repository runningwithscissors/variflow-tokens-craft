<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

/** One shadow. Each field holds a concrete value or an Alias. */
final class ShadowLayer
{
    public function __construct(
        public readonly Value $color,
        public readonly Value $offsetX,
        public readonly Value $offsetY,
        public readonly Value $blur,
        public readonly Value $spread,
        public readonly bool $inset = false,
    ) {
    }

    /** @return array<string, Value> */
    public function fields(): array
    {
        return [
            'color' => $this->color,
            'offsetX' => $this->offsetX,
            'offsetY' => $this->offsetY,
            'blur' => $this->blur,
            'spread' => $this->spread,
        ];
    }

    /** @param callable(Value): Value $fn */
    public function map(callable $fn): self
    {
        return new self($fn($this->color), $fn($this->offsetX), $fn($this->offsetY), $fn($this->blur), $fn($this->spread), $this->inset);
    }

    public function toArray(): array
    {
        $out = array_map(fn (Value $v) => $v->toArray(), $this->fields());
        $out['inset'] = $this->inset;

        return $out;
    }
}
