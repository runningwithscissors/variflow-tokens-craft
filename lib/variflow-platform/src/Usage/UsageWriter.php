<?php

namespace BisonDigital\Variflow\Platform\Usage;

use BisonDigital\Variflow\Platform\Sources\SourceRegistry;
use BisonDigital\Variflow\Platform\Support\Clock;

/**
 * Keeps the usage index in step with field data. An empty value means no row: the field default
 * isn't a use of a token.
 */
final class UsageWriter
{
    public function __construct(
        private readonly UsageStore $store,
        private readonly Clock $clock,
        private readonly ?SourceRegistry $sources = null,
    ) {
    }

    /** After an entry saves: re-sync its rows for sources other than the native one (EE: Bloqs, other add-ons'). */
    public function entrySaved(int $siteId, int $entryId): void
    {
        if ($this->sources !== null && $entryId > 0) {
            $this->sources->syncEntry($siteId, $entryId, $this->store, $this->clock->now());
        }
    }

    /**
     * Rows another add-on pushed (Integration::recordUsage): for an entry, every row of that
     * entry for the source is replaced; for content outside entries (entry 0), the rows of the
     * item IDs given.
     *
     * @param list<string>                                              $itemIds every item the cells named, empty values included
     * @param list<array{0: Location, 1: string, 2?: string, 3?: ?string}> $rows   the non-empty ones
     */
    public function recordSource(int $siteId, int $entryId, string $source, array $itemIds, array $rows): void
    {
        if ($entryId > 0) {
            $this->store->replaceEntrySource($siteId, $entryId, $source, $rows, $this->clock->now());
        } else {
            $this->store->replaceItems($siteId, $source, $itemIds, $rows, $this->clock->now());
        }
    }

    /** Content outside entries went: drop its rows (Integration::forget). */
    public function forget(string $source, string $itemId): int
    {
        return $this->store->deleteItem($source, $itemId);
    }

    public function record(Location $key, string $stored): void
    {
        $stored = trim($stored);
        $this->store->replace($key, $stored === '' ? null : $stored, $this->clock->now());
    }

    /** @param list<int> $entryIds */
    public function entriesDeleted(array $entryIds): void
    {
        $ids = array_values(array_filter(array_map('intval', $entryIds)));
        if ($ids !== []) {
            $this->store->deleteEntries($ids);
        }
    }
}
