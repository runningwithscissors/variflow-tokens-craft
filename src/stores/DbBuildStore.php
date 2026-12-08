<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Platform\Build\BuildRecord;
use BisonDigital\Variflow\Platform\Build\BuildStore;
use Craft;
use craft\db\Query;

/** {{%variflow_builds}}: the same columns as the EE add-on's variflow_builds. */
final class DbBuildStore implements BuildStore
{
    public const TABLE = '{{%variflow_builds}}';

    public function live(int $siteId): ?BuildRecord
    {
        return $this->one(['siteId' => $siteId, 'status' => BuildRecord::LIVE]);
    }

    public function find(int $buildId): ?BuildRecord
    {
        return $this->one(['id' => $buildId]);
    }

    public function latestFailed(int $siteId): ?BuildRecord
    {
        return $this->one(['siteId' => $siteId, 'status' => BuildRecord::FAILED]);
    }

    public function history(int $siteId, int $limit = 50): array
    {
        $rows = (new Query())->from(self::TABLE)->where(['siteId' => $siteId])->orderBy(['id' => SORT_DESC])->limit($limit)->all();

        return array_map([$this, 'record'], $rows);
    }

    public function recordFailure(BuildRecord $record): int
    {
        $db = Craft::$app->getDb();
        $db->createCommand()->insert(self::TABLE, $this->row($record), false)->execute();

        return (int) $db->getLastInsertID();
    }

    public function publish(BuildRecord $record): int
    {
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->update(self::TABLE, ['status' => BuildRecord::SUPERSEDED], ['siteId' => $record->siteId, 'status' => BuildRecord::LIVE], [], false)->execute();
            $db->createCommand()->insert(self::TABLE, $this->row($record), false)->execute();
            $id = (int) $db->getLastInsertID();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw new \RuntimeException('Publishing the build failed; the previous build is still live.', 0, $e);
        }

        return $id;
    }

    public function makeLive(int $siteId, int $buildId): void
    {
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->update(self::TABLE, ['status' => BuildRecord::SUPERSEDED], ['siteId' => $siteId, 'status' => BuildRecord::LIVE], [], false)->execute();
            $db->createCommand()->update(self::TABLE, ['status' => BuildRecord::LIVE], ['id' => $buildId, 'siteId' => $siteId], [], false)->execute();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw new \RuntimeException('The rollback failed; the live build is unchanged.', 0, $e);
        }
    }

    public function pruneFiles(int $buildId): void
    {
        Craft::$app->getDb()->createCommand()->update(self::TABLE, ['cssFile' => null, 'manifestFile' => null], ['id' => $buildId], [], false)->execute();
    }

    /** @param array<string, mixed> $where */
    private function one(array $where): ?BuildRecord
    {
        $row = (new Query())->from(self::TABLE)->where($where)->orderBy(['id' => SORT_DESC])->limit(1)->one();

        return $row === false || $row === null ? null : $this->record($row);
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): BuildRecord
    {
        return new BuildRecord(
            (int) $row['id'],
            (int) $row['siteId'],
            (string) $row['fileHash'],
            (string) $row['status'],
            $row['cssFile'] === null ? null : (string) $row['cssFile'],
            $row['manifestFile'] === null ? null : (string) $row['manifestFile'],
            $row['reportJson'] === null ? null : (string) $row['reportJson'],
            $row['diffJson'] === null ? null : (string) $row['diffJson'],
            (string) $row['triggeredBy'],
            new \DateTimeImmutable((string) $row['dateCreated'], new \DateTimeZone('UTC')),
        );
    }

    /** @return array<string, mixed> */
    private function row(BuildRecord $r): array
    {
        return [
            'siteId' => $r->siteId,
            'fileHash' => $r->fileHash,
            'status' => $r->status,
            'cssFile' => $r->cssFile,
            'manifestFile' => $r->manifestFile,
            'reportJson' => $r->reportJson,
            'diffJson' => $r->diffJson,
            'triggeredBy' => $r->triggeredBy,
            'dateCreated' => $r->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }
}
