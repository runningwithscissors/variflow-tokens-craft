<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

/** Output of TokensStudioNormaliser. */
final class NormalisedFile
{
    /**
     * @param array<string, string>                                                              $pointers token name => pointer in the original file
     * @param list<array{code: string, message: string, params: array<string, mixed>, pointer: string}> $notes    warnings to raise on load
     */
    public function __construct(
        public readonly \stdClass $root,
        public readonly array $pointers,
        public readonly array $notes,
    ) {
    }
}
