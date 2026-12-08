<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Resolve;

use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Value;

/**
 * The outcome of resolving a reference. Never thrown: a failed resolution is flagged
 * unresolved with a reason.
 */
final class ResolvedValue
{
    public const MISSING = 'missing';
    public const CYCLE = 'cycle';
    public const INVALID_VALUE = 'invalid_value';
    public const UNKNOWN_SCHEME = 'unknown_scheme';
    public const UNSUPPORTED_TYPE = 'unsupported_type';
    public const TYPE_MISSING = 'type_missing';
    public const UNSUPPORTED_SPACE = 'color_space_unsupported';

    /**
     * @param list<string>                $chain     names visited in order, starting with the requested one
     * @param array<string, ResolvedValue> $overrides for a scheme reference: each overridden token's value
     * @param string|null                 $missing   for MISSING / CYCLE: the name that failed
     */
    public function __construct(
        public readonly string $reference,
        public readonly bool $resolved,
        public readonly ?Value $value = null,
        public readonly ?TokenType $type = null,
        public readonly array $chain = [],
        public readonly ?string $reason = null,
        public readonly ?string $scheme = null,
        public readonly array $overrides = [],
        public readonly ?string $missing = null,
    ) {
    }

    /** @param list<string> $chain */
    public static function fail(string $reference, string $reason, array $chain, ?string $scheme, ?string $missing = null, ?TokenType $type = null): self
    {
        return new self($reference, false, null, $type, $chain, $reason, $scheme, [], $missing);
    }

    public function toArray(): array
    {
        return [
            'reference' => $this->reference,
            'resolved' => $this->resolved,
            'type' => $this->type?->value,
            'value' => $this->value?->toArray(),
            'chain' => $this->chain,
            'reason' => $this->reason,
            'scheme' => $this->scheme,
            'overrides' => array_map(fn (self $r) => $r->toArray(), $this->overrides),
        ];
    }
}
