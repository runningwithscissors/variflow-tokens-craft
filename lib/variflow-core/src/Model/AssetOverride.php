<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/** A scheme's replacement file for one asset (1.4.0). The value is kept as written. */
final class AssetOverride
{
    public function __construct(
        public readonly string $asset,
        public readonly mixed $value,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }
}
