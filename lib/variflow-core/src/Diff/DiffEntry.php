<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Diff;

final class DiffEntry
{
    /**
     * @param string               $name    token name (the old name for a rename), scheme name, or variant reference ("button:outline")
     * @param string|null          $to      the new name, for a rename
     * @param array<string, mixed> $details what changed, before/after
     * @param array{directRefs: int|null, dependentTokens: int, totalRefs: int|null}|null $impact usage impact (token entries)
     */
    public function __construct(
        public readonly DiffKind $kind,
        public readonly string $name,
        public readonly ?string $to = null,
        public readonly array $details = [],
        public readonly ?array $impact = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'name' => $this->name,
            'to' => $this->to,
            'details' => $this->details === [] ? new \stdClass() : $this->details,
            'impact' => $this->impact,
        ];
    }
}
