<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Craft\sources\EntriesSource;
use BisonDigital\Variflow\Platform\Convert\Conversion;
use BisonDigital\Variflow\Platform\Convert\ConversionCell;
use BisonDigital\Variflow\Platform\Convert\ConversionStore;
use BisonDigital\Variflow\Platform\Usage\Location;
use Craft;
use craft\db\Query;

/** {{%variflow_conversions}} and {{%variflow_conversion_cells}}: EE's DbConversionStore in Craft. */
final class DbConversionStore implements ConversionStore
{
    private const TABLE = '{{%variflow_conversions}}';
    private const CELLS = '{{%variflow_conversion_cells}}';

    public function insert(Conversion $conversion, array $cells): int
    {
        $db = Craft::$app->getDb();
        $db->createCommand()->insert(self::TABLE, $this->row($conversion), false)->execute();
        $id = (int) $db->getLastInsertID();
        foreach (array_chunk($cells, 500) as $chunk) {
            $db->createCommand()->batchInsert(self::CELLS, ['conversionId', 'entryId', 'fieldId', 'layoutElementUid', 'oldValue', 'newValue', 'done'], array_map(fn (ConversionCell $c) => [
                $id, $c->key->entryId, $c->key->fieldId, $c->key->path[0] ?? null, $c->old, $c->new, $c->done,
            ], $chunk), false)->execute();
        }

        return $id;
    }

    public function save(Conversion $conversion): void
    {
        Craft::$app->getDb()->createCommand()->update(self::TABLE, $this->row($conversion), ['id' => (int) $conversion->id], [], false)->execute();
    }

    public function find(int $id): ?Conversion
    {
        $row = (new Query())->from(self::TABLE)->where(['id' => $id])->one();

        return $row ? $this->conversion($row) : null;
    }

    public function recent(int $siteId, int $limit = 50): array
    {
        return array_map(fn ($r) => $this->conversion($r), (new Query())->from(self::TABLE)->where(['siteId' => $siteId])->orderBy(['id' => SORT_DESC])->limit($limit)->all());
    }

    public function latestFor(int $fieldId, ?int $gridColId): ?Conversion
    {
        $row = (new Query())->from(self::TABLE)->where(['fieldId' => $fieldId])->andWhere(['not', ['status' => Conversion::UNDONE]])->orderBy(['id' => SORT_DESC])->one();

        return $row ? $this->conversion($row) : null;
    }

    public function cells(int $conversionId, int $state, int $entries): array
    {
        $siteId = (int) (new Query())->select(['siteId'])->from(self::TABLE)->where(['id' => $conversionId])->scalar();
        $ids = (new Query())->select(['entryId'])->distinct()->from(self::CELLS)->where(['conversionId' => $conversionId, 'done' => $state])->orderBy(['entryId' => SORT_ASC]);
        if ($entries < PHP_INT_MAX) {
            $ids->limit($entries);
        }
        $ids = array_map('intval', $ids->column());
        if ($ids === []) {
            return [];
        }
        $rows = (new Query())->from(self::CELLS)->where(['conversionId' => $conversionId, 'done' => $state, 'entryId' => $ids])->orderBy(['entryId' => SORT_ASC, 'id' => SORT_ASC])->all();

        return array_map(fn ($r) => new ConversionCell(
            (int) $r['id'],
            new Location(EntriesSource::NAME, $siteId, (int) $r['entryId'], (int) $r['fieldId'], [(string) $r['layoutElementUid']], true),
            $r['oldValue'],
            $r['newValue'],
            (int) $r['done'],
        ), $rows);
    }

    public function mark(array $states): void
    {
        $by = [];
        foreach ($states as $cellId => $state) {
            $by[$state][] = (int) $cellId;
        }
        foreach ($by as $state => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                Craft::$app->getDb()->createCommand()->update(self::CELLS, ['done' => $state], ['id' => $chunk], [], false)->execute();
            }
        }
    }

    public function entryIds(int $conversionId, array $states): array
    {
        return array_map('intval', (new Query())->select(['entryId'])->distinct()->from(self::CELLS)->where(['conversionId' => $conversionId, 'done' => $states])->orderBy(['entryId' => SORT_ASC])->column());
    }

    public function tally(int $conversionId): array
    {
        $out = [];
        foreach ((new Query())->select(['done', 'n' => 'COUNT(*)'])->from(self::CELLS)->where(['conversionId' => $conversionId])->groupBy(['done'])->all() as $r) {
            $out[(int) $r['done']] = (int) $r['n'];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function row(Conversion $c): array
    {
        $utc = new \DateTimeZone('UTC');
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = fn (?\DateTimeImmutable $d) => $d?->setTimezone($utc)->format('Y-m-d H:i:s');

        return [
            'siteId' => $c->siteId,
            'fieldId' => $c->fieldId,
            'target' => mb_substr($c->target, 0, 191),
            'targetLabel' => mb_substr($c->targetLabel, 0, 255),
            'fromType' => $c->fromType,
            'fromSettings' => $json($c->fromSettings),
            'toSettings' => $json($c->toSettings),
            'mapping' => $json((object) $c->mapping),
            'valueHash' => $c->valueHash,
            'status' => $c->status,
            'counts' => $json((object) $c->counts),
            'userId' => $c->memberId,
            'note' => $c->note === null ? null : mb_substr($c->note, 0, 4000),
            'dateCreated' => $at($c->createdAt),
            'dateUpdated' => $at($c->updatedAt),
            'dateFinished' => $at($c->finishedAt),
            'dateUndone' => $at($c->undoneAt),
        ];
    }

    /** @param array<string, mixed> $r */
    private function conversion(array $r): Conversion
    {
        $utc = new \DateTimeZone('UTC');
        $at = fn ($v) => $v === null || $v === '' ? null : new \DateTimeImmutable((string) $v, $utc);
        $arr = fn ($v) => is_array($d = json_decode((string) $v, true)) ? $d : [];

        return new Conversion(
            (int) $r['id'],
            (int) $r['siteId'],
            (int) $r['fieldId'],
            null,
            (string) $r['target'],
            (string) $r['targetLabel'],
            (string) $r['fromType'],
            $arr($r['fromSettings']),
            $arr($r['toSettings']),
            $arr($r['mapping']),
            (string) $r['valueHash'],
            (string) $r['status'],
            $arr($r['counts']),
            (int) $r['userId'],
            $at($r['dateCreated']),
            $at($r['dateUpdated']) ?? $at($r['dateCreated']),
            $at($r['dateFinished']),
            $at($r['dateUndone']),
            $r['note'] === null ? null : (string) $r['note'],
        );
    }
}
