<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\Derive;
use BisonDigital\Variflow\Core\Model\Value\Value;

final class Token
{
    /**
     * @param TokenType|null       $type       declared or inherited type; null for an untyped alias
     *                                          (its type comes from the target) or a missing type
     * @param bool                 $valid      false when the value failed to parse for its type
     * @param array<string, mixed> $extensions $extensions as written (decoded JSON)
     * @param bool                 $hidden     $extensions.variflow.hidden, its own or its group's (1.3.0):
     *                                          kept out of editors' pickers; compiles and resolves as usual
     */
    public function __construct(
        public readonly string $name,
        public readonly ?TokenType $type,
        public readonly Value $value,
        public readonly Tier $tier,
        public readonly string $label,
        public readonly ?string $description,
        public readonly bool|string $deprecated,
        public readonly array $extensions,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
        public readonly bool $valid = true,
        public readonly ?Derive $derive = null,
        public readonly bool $hidden = false,
    ) {
    }

    public function isDerived(): bool
    {
        return $this->derive !== null;
    }

    /** @return list<string> value references plus derive references */
    public function allReferences(): array
    {
        return array_values(array_unique([...$this->value->references(), ...($this->derive?->references() ?? [])]));
    }

    public function reference(): Reference
    {
        return Reference::token($this->name);
    }

    public function isAlias(): bool
    {
        return $this->value instanceof Alias;
    }

    public function isDeprecated(): bool
    {
        return $this->deprecated !== false;
    }

    /** @return list<string> every token name this token's value refers to, nested ones included */
    public function references(): array
    {
        return $this->value->references();
    }
}
