<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Validate;

final class ValidateOptions
{
    /**
     * @param bool         $contrastStrict text-pair contrast failures become errors (contrast_text_fail)
     * @param list<string> $maps           framework map JSON strings to check for unresolved references
     */
    public function __construct(
        public readonly bool $contrastStrict = false,
        public readonly array $maps = [],
    ) {
    }
}
