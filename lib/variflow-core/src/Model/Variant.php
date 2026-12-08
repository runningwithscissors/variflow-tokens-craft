<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * One variant of a component group (1.3.0): a named set of overrides on the group's own tokens,
 * applied where data-vf-variant names it ("button:outline"). Overrides are kept raw and parsed
 * against the target token's type, as a scheme's are.
 */
final class Variant
{
    /**
     * @param array<string, SchemeOverride> $overrides token name => override
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly ?string $description,
        public readonly array $overrides,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }

    public function override(string $token): ?SchemeOverride
    {
        return $this->overrides[$token] ?? null;
    }
}
