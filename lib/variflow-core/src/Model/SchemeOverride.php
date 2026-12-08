<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * One scheme override. The raw value is kept as written; it's parsed against the target
 * token's type when resolved or validated.
 */
final class SchemeOverride
{
    public function __construct(
        public readonly string $token,
        public readonly mixed $raw,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }
}
