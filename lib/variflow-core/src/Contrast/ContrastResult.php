<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Contrast;

use BisonDigital\Variflow\Core\Model\ContrastPair;

/** One declared pair checked in one scheme (and, for component tokens, one variant combination). */
final class ContrastResult
{
    public const PASS = 'pass';
    public const FAIL = 'fail';
    public const UNSUPPORTED = 'unsupported';
    public const UNRESOLVED = 'unresolved';

    public function __construct(
        public readonly ContrastPair $pair,
        public readonly ?string $scheme,
        public readonly string $status,
        public readonly ?float $ratio = null,
        public readonly bool $assumedBackdrop = false,
        public readonly ?string $variant = null,
    ) {
    }

    public function required(): float
    {
        return ContrastChecker::required($this->pair->rule);
    }

    public function passes(): bool
    {
        return $this->status === self::PASS;
    }

    public function toArray(): array
    {
        $out = [
            'fg' => $this->pair->fg,
            'bg' => $this->pair->bg,
            'rule' => $this->pair->rule,
            'scheme' => $this->scheme,
        ];
        // Only pairs a variant changes say which combination they are (1.3.0).
        if ($this->variant !== null) {
            $out['variant'] = $this->variant;
        }

        return $out + [
            'ratio' => $this->ratio,
            'pass' => $this->status === self::PASS ? true : ($this->status === self::FAIL ? false : null),
        ];
    }
}
