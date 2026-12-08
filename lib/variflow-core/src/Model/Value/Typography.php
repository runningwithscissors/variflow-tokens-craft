<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

use BisonDigital\Variflow\Core\Model\TokenType;

final class Typography implements Value
{
    /** Sub-field => the type it holds. */
    public const FIELDS = [
        'fontFamily' => TokenType::FontFamily,
        'fontSize' => TokenType::Dimension,
        'fontWeight' => TokenType::FontWeight,
        'letterSpacing' => TokenType::Dimension,
        'lineHeight' => TokenType::Number,
    ];

    public const REQUIRED = ['fontFamily', 'fontSize'];

    /** @param array<string, Value> $fields sub-field => value or Alias */
    public function __construct(public readonly array $fields)
    {
    }

    public function field(string $name): ?Value
    {
        return $this->fields[$name] ?? null;
    }

    public function references(): array
    {
        $refs = [];
        foreach ($this->fields as $field) {
            array_push($refs, ...$field->references());
        }

        return array_values(array_unique($refs));
    }

    public function map(callable $fn): Value
    {
        return new self(array_map($fn, $this->fields));
    }

    public function toArray(): array
    {
        return array_map(fn (Value $v) => $v->toArray(), $this->fields);
    }
}
