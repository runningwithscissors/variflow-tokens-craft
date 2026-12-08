<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

use BisonDigital\Variflow\Core\Model\Value\Value;

/** Result of parsing one raw value against a type. */
final class ParsedValue
{
    /**
     * @param list<string> $nonstandardUnits dimension units outside px/rem that were accepted
     * @param ?string      $code             the issue code for a failure, when it isn't value_invalid (1.4.0)
     * @param ?string      $at               where the failure is, relative to the token's pointer (1.4.0)
     * @param list<array{code: string, message: string, at: string}> $warnings non-fatal notes (1.4.0)
     */
    public function __construct(
        public readonly ?Value $value,
        public readonly ?string $error = null,
        public readonly bool $legacy = false,
        public readonly array $nonstandardUnits = [],
        public readonly ?string $code = null,
        public readonly ?string $at = null,
        public readonly array $warnings = [],
    ) {
    }

    public static function ok(Value $value, bool $legacy = false, array $units = [], array $warnings = []): self
    {
        return new self($value, null, $legacy, $units, null, null, $warnings);
    }

    public static function fail(string $error, ?string $code = null, ?string $at = null): self
    {
        return new self(null, $error, false, [], $code, $at);
    }

    public function isValid(): bool
    {
        return $this->error === null;
    }
}
