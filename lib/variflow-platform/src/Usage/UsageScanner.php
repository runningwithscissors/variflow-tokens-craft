<?php

namespace BisonDigital\Variflow\Platform\Usage;

use BisonDigital\Variflow\Platform\Support\Clock;

/** Rebuilds a site's usage index from the field data itself. */
final class UsageScanner
{
    /** @var array<string, int> rows per content source in the last rebuild */
    private array $perSource = [];

    public function __construct(
        private readonly FieldDataSource $source,
        private readonly UsageStore $store,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param callable(string): bool|null $resolves whether a reference resolves in the live build
     * @return array{rows: int, perField: array<int, int>, references: array<string, int>, unresolved: array<string, int>}
     */
    public function rebuild(int $siteId, bool $dryRun = false, ?callable $resolves = null): array
    {
        $rows = [];
        $perField = [];
        $references = [];
        $this->perSource = [];
        foreach ($this->source->cells($siteId) as $cell) {
            [$key, $value] = $cell;
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            // Other add-ons' sources carry the CP's description and edit URL with each cell.
            $rows[] = isset($cell[2]) ? [$key, $value, $cell[2], $cell[3] ?? null] : [$key, $value];
            $perField[$key->fieldId] = ($perField[$key->fieldId] ?? 0) + 1;
            $this->perSource[$key->source] = ($this->perSource[$key->source] ?? 0) + 1;
            $references[$value] = ($references[$value] ?? 0) + 1;
        }
        ksort($perField);
        ksort($references, SORT_STRING);

        if (! $dryRun) {
            $this->store->replaceSite($siteId, $rows, $this->clock->now());
        }

        $unresolved = $resolves === null ? [] : array_filter($references, fn ($count, $ref) => ! $resolves((string) $ref), ARRAY_FILTER_USE_BOTH);

        return ['rows' => count($rows), 'perField' => $perField, 'references' => $references, 'unresolved' => $unresolved];
    }

    /** @return array<string, int> rows per content source (EE: "channel", "bloqs", …) in the last rebuild */
    public function perSource(): array
    {
        return $this->perSource;
    }
}
