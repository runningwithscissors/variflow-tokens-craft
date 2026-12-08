<?php

namespace BisonDigital\Variflow\Craft\usage;

use BisonDigital\Variflow\Craft\stores\DbUsageStore;
use BisonDigital\Variflow\Platform\Cp\UsageQuery;
use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Entry;

/**
 * Where a token is used, for the CP's token detail (the platform's UsageQuery). Rows are named the
 * way editors find content: a Matrix block's value shows under the entry that holds it, as EE
 * shows a Grid cell under its entry:
 *
 *   title "Home", field "Page blocks", location "› Inverse block › Surface", url → Home's edit page
 *
 * "group" is the outer entry's section (EE: the channel).
 */
final class CraftUsageQuery implements UsageQuery
{
    public function rows(int $siteId, array $references): array
    {
        $references = array_values(array_unique(array_filter($references, fn ($r) => $r !== '')));
        if ($references === []) {
            return [];
        }
        $rows = (new Query())
            ->select(['reference', 'entryId', 'ownerId', 'fieldId', 'layoutElementUid', 'source', 'itemId', 'description', 'editUrl', 'dateUpdated'])
            ->from(DbUsageStore::TABLE)
            ->where(['siteId' => $siteId, 'reference' => $references])
            ->orderBy(['dateUpdated' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $elements = $this->elements(array_merge(array_column($rows, 'entryId'), array_filter(array_column($rows, 'ownerId'))), $siteId);
        $fields = Craft::$app->getFields();
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['entryId'];
            $ownerId = $r['ownerId'] === null ? null : (int) $r['ownerId'];
            $field = $fields->getFieldById((int) $r['fieldId']);
            $fieldName = $field === null ? sprintf('Field #%d', $r['fieldId']) : (string) $field->name;
            $element = $elements[$id] ?? null;

            if ($r['source'] !== 'entries' || $id === 0) {
                // Another plugin's content: its stored description and edit URL.
                $out[] = $this->row($r, 0, (string) ($r['description'] ?: $r['source'] . ' #' . $r['itemId']), 0, '', (int) $r['fieldId'], $fieldName, '', null, $r['editUrl'] ?: null);
                continue;
            }

            if ($ownerId === null) {
                $out[] = $this->row($r, $id, $this->title($element, $id), ...$this->section($element), ...[(int) $r['fieldId'], $fieldName, '', $element, $element?->getCpEditUrl()]);
                continue;
            }

            // A nested (Matrix) entry: the outer entry, the Matrix field it sits in, and the path.
            $owner = $elements[$ownerId] ?? null;
            [$topFieldId, $path] = $this->path($id, $ownerId, $siteId);
            $topField = $topFieldId === null ? null : $fields->getFieldById($topFieldId);
            $location = '› ' . implode(' › ', array_merge($path, [$fieldName]));
            $out[] = $this->row($r, $ownerId, $this->title($owner, $ownerId), ...$this->section($owner), ...[$topFieldId ?? (int) $r['fieldId'], $topField === null ? $fieldName : (string) $topField->name, $location, $element ?? $owner, $owner?->getCpEditUrl()]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function row(array $r, int $entryId, string $title, int $groupId, string $group, int $fieldId, string $field, string $location, ?ElementInterface $edited, ?string $url): array
    {
        $date = $edited?->dateUpdated ?? (is_string($r['dateUpdated'] ?? null) ? new \DateTimeImmutable($r['dateUpdated'], new \DateTimeZone('UTC')) : null);

        return [
            'reference' => (string) $r['reference'],
            'entryId' => $entryId,
            'title' => $title,
            'groupId' => $groupId,
            'group' => $group,
            'fieldId' => $fieldId,
            'field' => $field,
            'location' => $location,
            'editedAt' => $date?->getTimestamp(),
            'author' => null,
            'source' => (string) $r['source'],
            'itemId' => $r['itemId'],
            'draft' => false,
            'url' => $url,
        ];
    }

    /** @param list<int|string> $ids @return array<int, ElementInterface> */
    private function elements(array $ids, int $siteId): array
    {
        $out = [];
        $service = Craft::$app->getElements();
        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            if ($id > 0 && ($element = $service->getElementById($id, null, $siteId)) !== null) {
                $out[$id] = $element;
            }
        }

        return $out;
    }

    private function title(?ElementInterface $element, int $id): string
    {
        $title = $element === null ? '' : trim((string) ($element->title ?? ''));

        return $title !== '' ? $title : sprintf('Element #%d', $id);
    }

    /** @return array{0: int, 1: string} the entry's section, or nothing for other elements */
    private function section(?ElementInterface $element): array
    {
        if ($element instanceof Entry && ($section = $element->getSection()) !== null) {
            return [(int) $section->id, (string) $section->name];
        }

        return [0, $element === null ? '' : $element::displayName()];
    }

    /**
     * The top-level Matrix field and the block titles from the owner down to the nested entry.
     *
     * @return array{0: ?int, 1: list<string>}
     */
    private function path(int $id, int $ownerId, int $siteId): array
    {
        $titles = [];
        $fieldId = null;
        for ($at = $id, $depth = 0; $at !== $ownerId && $depth < 32; $depth++) {
            $row = (new Query())->select(['e.primaryOwnerId', 'e.fieldId', 'es.title'])
                ->from(['e' => '{{%entries}}'])
                ->leftJoin(['es' => '{{%elements_sites}}'], '[[es.elementId]] = [[e.id]] AND [[es.siteId]] = :site', [':site' => $siteId])
                ->where(['e.id' => $at])->one();
            if ($row === null || $row['primaryOwnerId'] === null) {
                break;
            }
            array_unshift($titles, trim((string) $row['title']) !== '' ? (string) $row['title'] : sprintf('Block #%d', $at));
            $fieldId = $row['fieldId'] === null ? null : (int) $row['fieldId'];
            $at = (int) $row['primaryOwnerId'];
        }

        return [$fieldId, $titles];
    }
}
