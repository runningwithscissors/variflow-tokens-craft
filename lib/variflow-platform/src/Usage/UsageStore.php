<?php

namespace BisonDigital\Variflow\Platform\Usage;


/** Writes to the usage index (EE: variflow_usage). */
interface UsageStore
{
    /**
     * Replace the row for one location: delete what's there, insert $reference unless null. A
     * row of another source keeps its description and edit URL.
     */
    public function replace(Location $key, ?string $reference, \DateTimeImmutable $now): void;

    /** @param list<int> $entryIds */
    public function deleteEntries(array $entryIds): void;

    /**
     * Replace every row for a site in one transaction. A row may carry the CP's description and
     * edit URL (other add-ons' sources): [key, reference, description, edit URL].
     *
     * @param list<array{0: Location, 1: string, 2?: string, 3?: ?string}> $rows
     */
    public function replaceSite(int $siteId, array $rows, \DateTimeImmutable $now): void;

    /**
     * Replace one entry's rows for one source (not the native one) in one transaction.
     *
     * @param list<array{0: Location, 1: string, 2?: string, 3?: ?string}> $rows
     */
    public function replaceEntrySource(int $siteId, int $entryId, string $source, array $rows, \DateTimeImmutable $now): void;

    /**
     * Content outside entries (entry 0): replace one source's rows for these item IDs in one
     * transaction.
     *
     * @param list<string> $itemIds
     * @param list<array{0: Location, 1: string, 2?: string, 3?: ?string}> $rows
     */
    public function replaceItems(int $siteId, string $source, array $itemIds, array $rows, \DateTimeImmutable $now): void;

    /** Delete one source's rows for an item, on every site. Returns rows removed. */
    public function deleteItem(string $source, string $itemId): int;
}
