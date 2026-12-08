<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Diff;

/**
 * What changed between two token sets, and what it breaks.
 */
final class Diff
{
    /** @var list<DiffEntry> */
    public readonly array $entries;

    /**
     * @param list<DiffEntry>                                $entries
     * @param list<array{from: string, to: string}>          $probableRenames suggestions only
     * @param list<array{reference: string, count: int}>     $blocking        removed references content still uses
     */
    public function __construct(
        array $entries,
        public readonly array $probableRenames = [],
        public readonly array $blocking = [],
        public readonly bool $usageKnown = false,
    ) {
        usort($entries, fn (DiffEntry $a, DiffEntry $b) => [$a->kind->rank(), $a->name] <=> [$b->kind->rank(), $b->name]);
        $this->entries = $entries;
    }

    /** @return list<DiffEntry> */
    public function ofKind(DiffKind $kind): array
    {
        return array_values(array_filter($this->entries, fn (DiffEntry $e) => $e->kind === $kind));
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    public function hasBlocking(): bool
    {
        return $this->blocking !== [];
    }

    public function toArray(): array
    {
        $summary = [];
        foreach (DiffKind::cases() as $kind) {
            $summary[$kind->value] = count($this->ofKind($kind));
        }
        $summary['blocking'] = count($this->blocking);

        return [
            'summary' => $summary,
            'usageKnown' => $this->usageKnown,
            'entries' => array_map(fn (DiffEntry $e) => $e->toArray(), $this->entries),
            'probableRenames' => $this->probableRenames,
            'blocking' => $this->blocking,
        ];
    }
}
