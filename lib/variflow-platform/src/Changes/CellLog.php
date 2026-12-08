<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Platform\Usage\Location;

/**
 * The cells a rewrite or remap changed outside the CMS's own storage (EE: Bloqs atoms). Entry
 * revisions don't hold them, so Undo restores them from here.
 */
interface CellLog
{
    public function record(int $rewriteId, Location $key, string $from, string $to): void;

    /**
     * Cells of a rewrite that haven't been undone.
     *
     * @return list<array{cellId: int, key: Location, from: string, to: string}>
     */
    public function open(int $rewriteId): array;

    public function markUndone(int $cellId): void;

    /**
     * How many cells of each rewrite haven't been undone.
     *
     * @param list<int> $rewriteIds
     * @return array<int, int>
     */
    public function openCounts(array $rewriteIds): array;
}
