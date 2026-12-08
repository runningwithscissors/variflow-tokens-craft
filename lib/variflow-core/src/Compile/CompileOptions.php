<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

final class CompileOptions
{
    /**
     * @param list<string> $maps framework map JSON strings, compiled into the variflow.maps layer
     * @param string|null  $reducedMotion soften, off or none: overrides the token file's reducedMotion (1.5.0); null keeps the file's
     */
    public function __construct(
        public readonly string $prefix = 'vf',
        public readonly bool $minify = false,
        public readonly array $maps = [],
        public readonly bool $contrastStrict = false,
        public readonly ?string $reducedMotion = null,
    ) {
    }
}
