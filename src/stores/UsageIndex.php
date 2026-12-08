<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Core\Usage\UsageProvider;
use BisonDigital\Variflow\Platform\Sources\SourceRegistry;
use craft\db\Query;
use craft\db\Table;

/**
 * The core's UsageProvider over {{%variflow_usage}} for one site: what the build guard checks a
 * token file against. Rows for content that's gone are pruned first, as in EE.
 */
final class UsageIndex implements UsageProvider
{
    /** @var array<string, int>|null */
    private ?array $counts = null;

    public function __construct(private readonly int $siteId, private readonly ?SourceRegistry $sources = null)
    {
    }

    public function directCounts(): array
    {
        if ($this->counts === null) {
            try {
                $this->sources?->prune();
            } catch (\Throwable) {
            }
            $rows = (new Query())
                ->select(['reference', 'uses' => 'COUNT(*)'])
                ->from(DbUsageStore::TABLE)
                ->where(['siteId' => $this->siteId])
                ->groupBy(['reference'])
                ->all();
            $this->counts = [];
            foreach ($rows as $row) {
                $this->counts[(string) $row['reference']] = (int) $row['uses'];
            }
        }

        return $this->counts;
    }

    public function usagesOf(string $reference, int $limit = 50): array
    {
        $rows = (new Query())
            ->select(['u.entryId', 'u.ownerId', 'es.title', 'u.fieldId', 'u.layoutElementUid', 'u.source', 'u.itemId', 'u.description', 'u.dateUpdated'])
            ->from(['u' => DbUsageStore::TABLE])
            ->leftJoin(['es' => Table::ELEMENTS_SITES], '[[es.elementId]] = [[u.entryId]] AND [[es.siteId]] = [[u.siteId]]')
            ->where(['u.siteId' => $this->siteId, 'u.reference' => $reference])
            ->orderBy(['u.dateUpdated' => SORT_DESC, 'u.id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map(fn (array $r) => [
            'entryId' => (int) $r['entryId'],
            'ownerId' => $r['ownerId'] === null ? null : (int) $r['ownerId'],
            'title' => $r['title'] ?? $r['description'],
            'fieldId' => (int) $r['fieldId'],
            'layoutElementUid' => $r['layoutElementUid'],
            'source' => $r['source'],
            'itemId' => $r['itemId'],
            'updatedAt' => $r['dateUpdated'],
        ], $rows);
    }
}
