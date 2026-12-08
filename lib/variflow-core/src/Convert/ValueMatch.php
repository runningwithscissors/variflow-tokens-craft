<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Convert;

/**
 * How one distinct stored value matches the field's allowed choices.
 *
 * (Named ValueMatch, not Match: `match` is a reserved word in PHP 8.)
 */
final class ValueMatch
{
    public const EXACT = 'exact';
    public const HIGH = 'high';
    public const MEDIUM = 'medium';
    public const LOW = 'low';
    public const EMPTY = 'empty';
    public const UNPARSEABLE = 'unparseable';

    /** Notes on an Exact match whose text differs from the token's value. */
    public const NOTE_CASE = 'case_differs';
    public const NOTE_SAME_COLOUR = 'same_colour';
    public const NOTE_SAME_SIZE = 'same_size';
    public const NOTE_REFERENCE = 'reference';

    /**
     * @param string      $value      the stored value, trimmed
     * @param string|null $ref        the nearest choice's ref, or null when there is none
     * @param float|null  $distance   ΔE (OKLab × 100) for colours, px for dimensions
     * @param string|null $unit       "deltaE" or "px" when $distance is set
     */
    public function __construct(
        public readonly string $value,
        public readonly ?string $ref,
        public readonly string $confidence,
        public readonly ?float $distance = null,
        public readonly ?string $unit = null,
        public readonly ?string $note = null,
    ) {
    }

    /** Low, No value and Unparseable: never mapped unless a person picks a token. */
    public function isOutlier(): bool
    {
        return in_array($this->confidence, [self::LOW, self::EMPTY, self::UNPARSEABLE], true);
    }

    /** Exact and High map on their own; Medium is pre-filled but flagged "check". */
    public function isConfident(): bool
    {
        return $this->confidence === self::EXACT || $this->confidence === self::HIGH;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'ref' => $this->ref,
            'confidence' => $this->confidence,
            'distance' => $this->distance === null ? null : round($this->distance, 2),
            'unit' => $this->unit,
            'note' => $this->note,
        ];
    }
}
