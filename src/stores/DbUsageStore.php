<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Craft\usage\Owners;
use BisonDigital\Variflow\Platform\Usage\Location;
use BisonDigital\Variflow\Platform\Usage\UsageStore;
use Craft;
use craft\db\Query;

/**
 * {{%variflow_usage}}: one row per stored token reference, as EE's variflow_usage.
 *
 * It takes any platform Location. A native (`entries`) location's one path segment is the field
 * layout element UID (layoutElementUid); any other source's is its item ID (itemId). The
 * top-level owner of a nested entry (ownerId) isn't part of a Location, so it's looked up here.
 */
final class DbUsageStore implements UsageStore
{
    public const TABLE = '{{%variflow_usage}}';

    public function __construct(private readonly Owners $owners)
    {
    }

    public function replace(Location $key, ?string $reference, \DateTimeImmutable $now): void
    {
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        try {
            $kept = [null, null];
            if (! $key->isNative() && $reference !== null) {
                $row = (new Query())->select(['description', 'editUrl'])->from(self::TABLE)->where($this->keyCondition($key))->one();
                $kept = [$row['description'] ?? null, $row['editUrl'] ?? null];
            }
            $db->createCommand()->delete(self::TABLE, $this->keyCondition($key))->execute();
            if ($reference !== null) {
                $db->createCommand()->insert(self::TABLE, $this->row([$key, $reference, $kept[0], $kept[1]], $now), false)->execute();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /** An element's rows, and (when it's an owner) its nested entries' rows: ownerId is the top-level owner. */
    public function deleteEntries(array $entryIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $entryIds)));
        if ($ids !== []) {
            Craft::$app->getDb()->createCommand()->delete(self::TABLE, ['or', ['entryId' => $ids], ['ownerId' => $ids]])->execute();
        }
    }

    public function replaceSite(int $siteId, array $rows, \DateTimeImmutable $now): void
    {
        $this->replaceWhere(['siteId' => $siteId], $rows, $now, 'Rebuilding the usage index failed; the previous index is unchanged.');
    }

    public function replaceEntrySource(int $siteId, int $entryId, string $source, array $rows, \DateTimeImmutable $now): void
    {
        $this->replaceWhere(['siteId' => $siteId, 'entryId' => $entryId, 'source' => $source], $rows, $now);
    }

    public function replaceItems(int $siteId, string $source, array $itemIds, array $rows, \DateTimeImmutable $now): void
    {
        if ($itemIds === []) {
            return;
        }
        $this->replaceWhere(['siteId' => $siteId, 'entryId' => 0, 'source' => $source, 'itemId' => array_values(array_unique($itemIds))], $rows, $now);
    }

    public function deleteItem(string $source, string $itemId): int
    {
        return Craft::$app->getDb()->createCommand()->delete(self::TABLE, ['source' => $source, 'itemId' => $itemId])->execute();
    }

    /**
     * @param array<string, mixed>                                           $where
     * @param list<array{0: Location, 1: string, 2?: ?string, 3?: ?string}> $rows
     */
    private function replaceWhere(array $where, array $rows, \DateTimeImmutable $now, ?string $failure = null): void
    {
        $db = Craft::$app->getDb();
        $this->owners->prime(array_values(array_unique(array_filter(array_map(fn (array $r) => $r[0]->isNative() ? $r[0]->entryId : 0, $rows)))));
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->delete(self::TABLE, $where)->execute();
            foreach (array_chunk($rows, 500) as $chunk) {
                $values = array_map(fn (array $r) => $this->row($r, $now), $chunk);
                $db->createCommand()->batchInsert(self::TABLE, array_keys($values[0]), array_map('array_values', $values), false)->execute();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            if ($failure !== null) {
                throw new \RuntimeException($failure, 0, $e);
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> the columns that identify one location */
    private function keyCondition(Location $key): array
    {
        $native = $key->isNative();

        return [
            'siteId' => $key->siteId,
            'source' => $key->source,
            'entryId' => $key->entryId,
            'fieldId' => $key->fieldId,
            'layoutElementUid' => $native ? ($key->path[0] ?? null) : null,
            'itemId' => $native ? null : ($key->path[0] ?? null),
        ];
    }

    /**
     * @param array{0: Location, 1: string, 2?: ?string, 3?: ?string} $r key, reference, description, edit URL
     * @return array<string, mixed>
     */
    private function row(array $r, \DateTimeImmutable $now): array
    {
        [$key, $reference] = $r;
        $text = fn (?string $v) => $v === null || trim($v) === '' ? null : mb_substr(trim($v), 0, 255);
        $owner = $key->isNative() && $key->entryId > 0 ? $this->owners->root($key->entryId) : null;

        return $this->keyCondition($key) + [
            'ownerId' => $owner,
            'reference' => $reference,
            'description' => $text($r[2] ?? null),
            'editUrl' => $text($r[3] ?? null),
            'dateUpdated' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }
}
