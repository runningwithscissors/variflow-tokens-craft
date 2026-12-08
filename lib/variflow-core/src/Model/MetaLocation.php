<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/** Where a root-level setting was written, for error messages. */
final class MetaLocation
{
    public function __construct(
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }
}
