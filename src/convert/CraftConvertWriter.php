<?php

namespace BisonDigital\Variflow\Craft\convert;

use BisonDigital\Variflow\Craft\changes\EntriesContentWriter;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Convert\ConvertTarget;
use BisonDigital\Variflow\Platform\Convert\ConvertWriter;
use BisonDigital\Variflow\Platform\Usage\Location;

/**
 * The content writer conversions use: C4a's element-API writer, plus every stored value of one
 * field (whatever its type) read from elements_sites.content by its layout element UIDs.
 */
final class CraftConvertWriter implements ConvertWriter
{
    private EntriesContentWriter $writer;

    public function __construct()
    {
        $this->writer = new EntriesContentWriter(Plugin::getInstance()->usage->entries());
    }

    public function cells(ConvertTarget $target): array
    {
        $uids = $target instanceof CraftFieldTarget ? $target->uids : [];
        $sources = Plugin::getInstance()->usage->sources();
        $out = [];
        foreach (Plugin::getInstance()->usage->entries()->readFields($target->siteId, array_fill_keys($uids, $target->fieldId)) as $cell) {
            $out[] = [$sources->locate($cell->key), $cell->value === '' ? null : $cell->value];
        }

        return $out;
    }

    public function find(int $siteId, string $reference): array
    {
        return $this->writer->find($siteId, $reference);
    }

    public function replace(Location $key, string $from, ?string $to): bool
    {
        return $this->writer->replace($key, $from, $to);
    }

    public function transaction(callable $fn): void
    {
        $this->writer->transaction($fn);
    }

    public function versioned(int $entryId): bool
    {
        return $this->writer->versioned($entryId);
    }

    public function saveRevision(int $entryId): void
    {
        $this->writer->saveRevision($entryId);
    }

    public function versionedEntries(array $entryIds): array
    {
        return $this->writer->versionedEntries($entryIds);
    }

    public function unversionedChannels(array $entryIds): array
    {
        return $this->writer->unversionedChannels($entryIds);
    }

    public function clearCaches(): void
    {
        $this->writer->clearCaches();
    }
}
