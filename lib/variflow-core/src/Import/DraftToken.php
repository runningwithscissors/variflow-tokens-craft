<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

/** One imported custom property that became a draft token. */
final class DraftToken
{
    /**
     * @param list<string> $references original names this token's value refers to
     * @param array<string, mixed> $variflow $extensions.variflow entries the value needs (1.4.0: an imported linear())
     */
    public function __construct(
        public readonly string $originalName,
        public readonly string $rawValue,
        public readonly string $suggestedName,
        public readonly string $type,
        public readonly string $tier,
        public readonly mixed $value,
        public readonly array $references,
        public readonly string $confidence,
        public readonly array $variflow = [],
    ) {
    }

    public function toArray(): array
    {
        return [
            'originalName' => $this->originalName,
            'rawValue' => $this->rawValue,
            'suggestedName' => $this->suggestedName,
            'type' => $this->type,
            'tier' => $this->tier,
            'references' => $this->references,
            'confidence' => $this->confidence,
        ] + ($this->variflow === [] ? [] : ['variflow' => $this->variflow]);
    }
}
