<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

final class Scheme
{
    /**
     * @param array<string, SchemeOverride> $overrides token name => override
     * @param array<string, AssetOverride>  $assets    asset name => the scheme's file for it (1.4.0)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly ?string $description,
        public readonly array $overrides,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
        public readonly array $assets = [],
    ) {
    }

    public function reference(): Reference
    {
        return Reference::scheme($this->name);
    }

    public function override(string $token): ?SchemeOverride
    {
        return $this->overrides[$token] ?? null;
    }

    public function asset(string $name): ?AssetOverride
    {
        return $this->assets[$name] ?? null;
    }
}
