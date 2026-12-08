<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

final class Shadow implements Value
{
    /** @param list<ShadowLayer> $layers */
    public function __construct(public readonly array $layers)
    {
    }

    public function references(): array
    {
        $refs = [];
        foreach ($this->layers as $layer) {
            foreach ($layer->fields() as $field) {
                array_push($refs, ...$field->references());
            }
        }

        return array_values(array_unique($refs));
    }

    public function map(callable $fn): Value
    {
        return new self(array_map(fn (ShadowLayer $l) => $l->map($fn), $this->layers));
    }

    public function toArray(): array
    {
        return array_map(fn (ShadowLayer $l) => $l->toArray(), $this->layers);
    }
}
