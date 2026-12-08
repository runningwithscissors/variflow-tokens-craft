<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Platform\Changes\RewriteItem;
use BisonDigital\Variflow\Platform\Changes\RewriteStore;
use Craft;
use craft\db\Query;

/** {{%variflow_rewrites}}: the same columns as EE's variflow_rewrites, in Craft's style. */
final class DbRewriteStore implements RewriteStore
{
    public const TABLE = '{{%variflow_rewrites}}';

    public function insert(RewriteItem $item): int
    {
        $db = Craft::$app->getDb();
        $db->createCommand()->insert(self::TABLE, $this->row($item), false)->execute();

        return (int) $db->getLastInsertID();
    }

    public function save(RewriteItem $item): void
    {
        Craft::$app->getDb()->createCommand()->update(self::TABLE, $this->row($item), ['id' => (int) $item->id], [], false)->execute();
    }

    public function find(int $id): ?RewriteItem
    {
        $row = (new Query())->from(self::TABLE)->where(['id' => $id])->one();

        return $row === null || $row === false ? null : $this->item($row);
    }

    public function open(int $siteId): array
    {
        $rows = (new Query())->from(self::TABLE)->where(['siteId' => $siteId, 'status' => [RewriteItem::PENDING, RewriteItem::QUEUED]])->orderBy(['id' => SORT_ASC])->all();

        return array_map(fn ($r) => $this->item($r), $rows);
    }

    public function recent(int $siteId, int $limit = 50): array
    {
        $rows = (new Query())->from(self::TABLE)->where(['siteId' => $siteId])->orderBy(['id' => SORT_DESC])->limit($limit)->all();

        return array_map(fn ($r) => $this->item($r), $rows);
    }

    /** @return array<string, mixed> */
    private function row(RewriteItem $i): array
    {
        $utc = new \DateTimeZone('UTC');

        return [
            'siteId' => $i->siteId,
            'kind' => $i->kind,
            'fromRef' => $i->fromRef,
            'toRef' => $i->toRef,
            'status' => $i->status,
            'rewriteData' => $i->rewriteData,
            'patchJson' => $i->patchJson,
            'requestedBy' => $i->requestedBy,
            'entriesAffected' => $i->entriesAffected,
            'referencesAffected' => $i->referencesAffected,
            'note' => $i->note === null ? null : mb_substr($i->note, 0, 4000),
            'dateCreated' => $i->createdAt->setTimezone($utc)->format('Y-m-d H:i:s'),
            'runAt' => $i->runAt?->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /** @param array<string, mixed> $r */
    private function item(array $r): RewriteItem
    {
        $utc = new \DateTimeZone('UTC');

        return new RewriteItem(
            (int) $r['id'],
            (int) $r['siteId'],
            (string) $r['kind'],
            (string) $r['fromRef'],
            (string) $r['toRef'],
            (string) $r['status'],
            (bool) $r['rewriteData'],
            $r['patchJson'] ?? null,
            (int) $r['requestedBy'],
            (int) $r['entriesAffected'],
            (int) $r['referencesAffected'],
            $r['note'] ?? null,
            new \DateTimeImmutable((string) $r['dateCreated'], $utc),
            $r['runAt'] === null ? null : new \DateTimeImmutable((string) $r['runAt'], $utc),
        );
    }
}
