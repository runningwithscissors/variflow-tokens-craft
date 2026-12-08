<?php

namespace BisonDigital\Variflow\Platform\Changes;

/** variflow_rewrites. */
interface RewriteStore
{
    /** @return int the new row's ID */
    public function insert(RewriteItem $item): int;

    /** Save every column of an existing row. */
    public function save(RewriteItem $item): void;

    public function find(int $id): ?RewriteItem;

    /** @return list<RewriteItem> pending and queued items, oldest first */
    public function open(int $siteId): array;

    /** @return list<RewriteItem> newest first */
    public function recent(int $siteId, int $limit = 50): array;
}
