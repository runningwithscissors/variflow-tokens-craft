<?php

namespace BisonDigital\Variflow\Craft\changes;

use BisonDigital\Variflow\Craft\fields\TokenValue;
use BisonDigital\Variflow\Craft\sources\EntriesSource;
use BisonDigital\Variflow\Platform\Changes\ContentWriter;
use BisonDigital\Variflow\Platform\Usage\Location;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;

/**
 * Renames, swaps and remaps over Craft's own content, through the element API (Jon, C4a): each
 * value is written by loading its element, setting the field and saving it, so search, caches,
 * events and the usage index all follow. No JSON SQL.
 *
 * Revisions are as EE's: a value is saved with `resaving` on (no revision per value), and once a
 * batch commits, saveRevision() saves one revision per entry, of the top-level owner for a
 * Matrix block, where its section keeps revisions. Undo leaves this content to those revisions.
 */
final class EntriesContentWriter implements ContentWriter
{
    public function __construct(private readonly EntriesSource $entries)
    {
    }

    public function find(int $siteId, string $reference): array
    {
        $sources = \BisonDigital\Variflow\Craft\Plugin::getInstance()->usage->sources();
        $out = [];
        foreach ($this->entries->find($siteId, $reference) as $cell) {
            $out[] = $sources->locate($cell->key);
        }

        return $out;
    }

    public function replace(Location $key, string $from, ?string $to): bool
    {
        $element = Craft::$app->getElements()->getElementById($key->entryId, null, $key->siteId);
        $handle = $element === null ? null : $this->handle($element, (string) ($key->path[0] ?? ''));
        if ($element === null || $handle === null) {
            return false;
        }
        $value = $element->getFieldValue($handle);
        $stored = $value instanceof TokenValue ? $value->stored : trim((string) $value);
        if ($stored !== trim($from)) {
            return false;
        }
        $element->setFieldValue($handle, $to ?? '');
        // One revision per entry comes from saveRevision(), after the batch.
        $element->resaving = true;
        if (! Craft::$app->getElements()->saveElement($element, false, false)) {
            throw new \RuntimeException(sprintf('Saving element #%d failed: %s', $key->entryId, implode(' ', $element->getFirstErrors())));
        }

        return true;
    }

    public function transaction(callable $fn): void
    {
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $fn();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    public function versioned(int $entryId): bool
    {
        $owner = $this->owner($entryId);

        return $owner instanceof Entry && $owner->getSection()?->enableVersioning === true;
    }

    public function saveRevision(int $entryId): void
    {
        $owner = $this->owner($entryId);
        if ($owner instanceof Entry && $owner->getSection()?->enableVersioning) {
            // force: values are saved with `resaving` on, which leaves dateUpdated alone, so Craft
            // would otherwise think nothing changed since the last revision.
            Craft::$app->getRevisions()->createRevision($owner, null, 'Variflow Tokens: token references rewritten.', [], true);
        }
    }

    public function versionedEntries(array $entryIds): array
    {
        return array_values(array_filter($entryIds, fn (int $id) => $this->versioned($id)));
    }

    /** Sections without revisions, among these entries' owners: Undo can't put their values back. */
    public function unversionedChannels(array $entryIds): array
    {
        $out = [];
        foreach ($entryIds as $id) {
            $owner = $this->owner((int) $id);
            $section = $owner instanceof Entry ? $owner->getSection() : null;
            if ($section !== null && ! $section->enableVersioning) {
                $out[(int) $section->id] = (string) $section->name;
            }
        }

        return $out;
    }

    /** Saving elements already invalidates Craft's caches for them. */
    public function clearCaches(): void
    {
    }

    /**
     * The field handle at a layout element UID in the element's layout (null when it's gone). Any
     * field type: a conversion writes right after switching the field's type, while this
     * request's layouts may still hold the old field instance; the value check in replace()
     * guards the write.
     */
    private function handle(ElementInterface $element, string $uid): ?string
    {
        foreach ($element->getFieldLayout()?->getCustomFieldElements() ?? [] as $layoutElement) {
            if ($layoutElement instanceof CustomField && $layoutElement->uid === $uid) {
                return $layoutElement->getField()->handle;
            }
        }

        return null;
    }

    /** The entry itself, or its top-level owner for a nested (Matrix) entry. */
    private function owner(int $entryId): ?ElementInterface
    {
        $root = \BisonDigital\Variflow\Craft\Plugin::getInstance()->usage->owners()->root($entryId);

        return Craft::$app->getElements()->getElementById($root ?? $entryId);
    }
}
