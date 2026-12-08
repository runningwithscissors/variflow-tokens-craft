<?php

namespace BisonDigital\Variflow\Craft\sources;

use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Craft\usage\ContentCells;
use BisonDigital\Variflow\Craft\usage\Owners;
use BisonDigital\Variflow\Platform\Integration\CellKey;
use BisonDigital\Variflow\Platform\Integration\SourceCell;
use BisonDigital\Variflow\Platform\Sources\NativeSource;
use BisonDigital\Variflow\Platform\Usage\Location;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;

/**
 * Craft's own content as a source (`entries`, EE's `channel`): every Variflow field value in
 * `elements_sites.content`, for canonical elements only (no drafts, revisions or deleted
 * elements, and no nested entries a draft or revision owns).
 *
 * A cell's item ID is the field layout element UID, which is the content JSON's key, so a field
 * that appears twice in one layout has two locations. Nested (Matrix) entries are cells of their
 * own entry; DbUsageStore records their top-level owner.
 *
 * Reads plain SQL and decodes the JSON in PHP, so it works the same on MySQL and PostgreSQL.
 */
final class EntriesSource implements NativeSource
{
    public const NAME = 'entries';

    /** @var array<string, int>|null */
    private ?array $fields = null;

    public function __construct(private readonly Owners $owners)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function available(): bool
    {
        return true;
    }

    public function cells(int $siteId): iterable
    {
        yield from $this->read($siteId, null);
    }

    public function cellsFor(int $siteId, int $entryId): iterable
    {
        yield from $this->read($siteId, $entryId);
    }

    public function find(int $siteId, string $reference): iterable
    {
        $reference = trim($reference);
        foreach ($this->read($siteId, null) as $cell) {
            if ($cell->value === $reference) {
                yield $cell;
            }
        }
    }

    /** Rewrites over JSON content come in Phase C4. */
    public function replace(CellKey $key, string $from, ?string $to): bool
    {
        Craft::warning('Variflow: rewriting Craft content comes in a later release (C4).', 'variflow');

        return false;
    }

    public function describe(array $keys): array
    {
        $ids = array_values(array_unique(array_map(fn (Location $k) => $k->entryId, $keys)));
        $titles = $this->titles($ids);
        $out = [];
        foreach ($keys as $key) {
            $title = $titles[$key->entryId] ?? sprintf('Element #%d', $key->entryId);
            $root = $this->owners->root($key->entryId);
            if ($root !== null) {
                $title .= sprintf(' (nested in %s)', $this->titles([$root])[$root] ?? sprintf('element #%d', $root));
            }
            $out[$key->itemId()] = ['location' => $title, 'draft' => false];
        }

        return $out;
    }

    /** Rows for elements that are gone, deleted, drafts or revisions (a hard delete fires no event for nested entries). */
    public function prune(): int
    {
        $canonical = (new Query())->select(['id'])->from(Table::ELEMENTS)->where(['draftId' => null, 'revisionId' => null, 'dateDeleted' => null]);

        return Craft::$app->getDb()->createCommand()->delete('{{%variflow_usage}}', ['and', ['source' => self::NAME], ['>', 'entryId', 0], ['not in', 'entryId', $canonical]])->execute();
    }

    /** Variflow field layout element UID => field ID, across every field layout (Matrix entry types too). */
    public function fields(): array
    {
        if ($this->fields === null) {
            $this->fields = [];
            foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
                foreach ($layout->getCustomFieldElements() as $element) {
                    if ($element instanceof CustomField && $element->uid !== null) {
                        $field = $element->getField();
                        if ($field instanceof TokenField && $field->id !== null) {
                            $this->fields[$element->uid] = (int) $field->id;
                        }
                    }
                }
            }
        }

        return $this->fields;
    }

    public function owners(): Owners
    {
        return $this->owners;
    }

    /** @return \Generator<SourceCell> */
    private function read(int $siteId, ?int $elementId): \Generator
    {
        yield from $this->readFields($siteId, $this->fields(), $elementId);
    }

    /**
     * Every stored value of these fields (layout element UID => field ID) on a site, for
     * canonical elements: Variflow fields here, any field for a conversion (Phase C4b).
     *
     * @param array<string, int> $fields
     * @return \Generator<SourceCell>
     */
    public function readFields(int $siteId, array $fields, ?int $elementId = null): \Generator
    {
        if ($fields === []) {
            return;
        }
        $query = (new Query())
            ->select(['es.elementId', 'es.content'])
            ->from(['es' => Table::ELEMENTS_SITES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['es.siteId' => $siteId, 'e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
            ->andWhere(['not', ['es.content' => null]])
            ->orderBy(['es.elementId' => SORT_ASC]);
        if ($elementId !== null) {
            $query->andWhere(['es.elementId' => $elementId]);
        }
        foreach ($query->batch(500) as $rows) {
            $this->owners->prime(array_map(fn (array $r) => (int) $r['elementId'], $rows));
            foreach ($rows as $row) {
                $id = (int) $row['elementId'];
                if ($this->owners->excluded($id)) {
                    continue;
                }
                foreach (ContentCells::decode($row['content'], $fields) as $cell) {
                    yield new SourceCell(new CellKey(self::NAME, $siteId, $id, $cell['uid'], $cell['fieldId']), $cell['value']);
                }
            }
        }
    }

    /** @param list<int> $ids @return array<int, string> */
    private function titles(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = (new Query())->select(['elementId', 'title'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $ids])->orderBy(['siteId' => SORT_ASC])->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['elementId']] ??= (string) ($r['title'] ?? '');
        }

        return array_filter($out, fn (string $t) => $t !== '');
    }

    /**
     * The Owners lookup over Craft's tables: each element's primary owner (entries, content
     * blocks and addresses can be nested) and whether it's a draft, a revision or deleted.
     *
     * @return \Closure(list<int>): array<int, array{owner: ?int, excluded: bool}>
     */
    public static function ownerLookup(): \Closure
    {
        return static function (array $ids): array {
            $db = Craft::$app->getDb();
            $query = (new Query())->select(['e.id', 'e.draftId', 'e.revisionId', 'e.dateDeleted'])->from(['e' => Table::ELEMENTS])->where(['e.id' => $ids]);
            $owner = [];
            foreach (['en' => Table::ENTRIES, 'cb' => '{{%contentblocks}}', 'ad' => Table::ADDRESSES] as $alias => $table) {
                if ($db->tableExists($table)) {
                    $query->leftJoin([$alias => $table], "[[{$alias}.id]] = [[e.id]]");
                    $owner[] = "[[{$alias}.primaryOwnerId]]";
                }
            }
            $query->addSelect(['owner' => $owner === [] ? 'NULL' : 'COALESCE(' . implode(', ', $owner) . ')']);
            $out = [];
            foreach ($query->all() as $r) {
                $out[(int) $r['id']] = [
                    'owner' => $r['owner'] === null ? null : (int) $r['owner'],
                    'excluded' => $r['draftId'] !== null || $r['revisionId'] !== null || $r['dateDeleted'] !== null,
                ];
            }

            return $out;
        };
    }
}
