<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/** A renamed token: references to $from keep working as aliases of $to. */
final class Rename
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }
}
