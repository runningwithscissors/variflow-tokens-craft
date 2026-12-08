<?php

namespace BisonDigital\Variflow\Platform\Convert;

/** variflow_conversions and variflow_conversion_cells. Callers own the transactions. */
interface ConversionStore
{
    /**
     * Record a conversion and the backup of every cell it will change.
     *
     * @param list<ConversionCell> $cells
     */
    public function insert(Conversion $conversion, array $cells): int;

    public function save(Conversion $conversion): void;

    public function find(int $id): ?Conversion;

    /** @return list<Conversion> newest first */
    public function recent(int $siteId, int $limit = 50): array;

    /** The newest conversion of this field or column that isn't undone, if any. */
    public function latestFor(int $fieldId, ?int $gridColId): ?Conversion;

    /**
     * Every cell in one state of the next $entries entries (lowest entry IDs first), so each
     * entry's cells are written, and its revision saved, in one batch.
     *
     * @return list<ConversionCell>
     */
    public function cells(int $conversionId, int $state, int $entries): array;

    /** @param array<int, int> $states cell ID => new state */
    public function mark(array $states): void;

    /**
     * The entries with cells in these states.
     *
     * @param list<int> $states
     * @return list<int>
     */
    public function entryIds(int $conversionId, array $states): array;

    /** @return array<int, int> state => number of cells */
    public function tally(int $conversionId): array;
}
