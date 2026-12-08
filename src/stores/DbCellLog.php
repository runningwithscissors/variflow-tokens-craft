<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Platform\Changes\CellLog;
use BisonDigital\Variflow\Platform\Usage\Location;
use Craft;
use craft\db\Query;

/**
 * {{%variflow_rewrite_cells}}: values a change wrote outside Craft's own content (other plugins'
 * sources), which Craft's revisions don't hold. Undo restores them. Craft's own content is never
 * logged here: its revisions hold it.
 */
final class DbCellLog implements CellLog
{
    public const TABLE = '{{%variflow_rewrite_cells}}';

    public function record(int $rewriteId, Location $key, string $from, string $to): void
    {
        Craft::$app->getDb()->createCommand()->insert(self::TABLE, [
            'rewriteId' => $rewriteId,
            'siteId' => $key->siteId,
            'source' => $key->source,
            'itemId' => $key->itemId(),
            'entryId' => $key->entryId,
            'fieldId' => $key->fieldId,
            'fromRef' => $from,
            'toRef' => $to,
            'dateChanged' => gmdate('Y-m-d H:i:s'),
        ], false)->execute();
    }

    public function open(int $rewriteId): array
    {
        $rows = (new Query())->from(self::TABLE)->where(['rewriteId' => $rewriteId, 'dateUndone' => null])->orderBy(['id' => SORT_ASC])->all();
        $sources = \BisonDigital\Variflow\Craft\Plugin::getInstance()->usage->sources();

        return array_map(fn (array $r) => [
            'cellId' => (int) $r['id'],
            'key' => $sources->locate(new \BisonDigital\Variflow\Platform\Integration\CellKey((string) $r['source'], (int) $r['siteId'], (int) $r['entryId'], (string) $r['itemId'], (int) $r['fieldId'])),
            'from' => (string) $r['fromRef'],
            'to' => (string) $r['toRef'],
        ], $rows);
    }

    public function markUndone(int $cellId): void
    {
        Craft::$app->getDb()->createCommand()->update(self::TABLE, ['dateUndone' => gmdate('Y-m-d H:i:s')], ['id' => $cellId], [], false)->execute();
    }

    public function openCounts(array $rewriteIds): array
    {
        if ($rewriteIds === []) {
            return [];
        }
        $rows = (new Query())->select(['rewriteId', 'n' => 'COUNT(*)'])->from(self::TABLE)->where(['rewriteId' => $rewriteIds, 'dateUndone' => null])->groupBy(['rewriteId'])->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['rewriteId']] = (int) $r['n'];
        }

        return $out;
    }
}
