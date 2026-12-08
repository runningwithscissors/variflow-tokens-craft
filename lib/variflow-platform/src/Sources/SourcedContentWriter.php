<?php

namespace BisonDigital\Variflow\Platform\Sources;

use BisonDigital\Variflow\Platform\Changes\ContentWriter;
use BisonDigital\Variflow\Platform\Usage\Location;

/**
 * The ContentWriter rewrites and remaps use: the CMS's own field storage (EE: channel) plus every
 * other source (EE: Bloqs, and sources other add-ons register).
 * find() gathers locations from all of them; replace() hands each key to its own source.
 * Transactions, revisions and caches are the CMS's, so those go to the native writer. (Field
 * conversion is native-only, and in EE uses ChannelContentWriter directly.)
 */
final class SourcedContentWriter implements ContentWriter
{
    public function __construct(
        private readonly ContentWriter $native,
        private readonly SourceRegistry $sources,
    ) {
    }

    public function find(int $siteId, string $reference): array
    {
        $out = $this->native->find($siteId, $reference);
        foreach ($this->sources->others() as $source) {
            foreach ($source->find($siteId, $reference) as $cell) {
                $out[] = $this->sources->locate($cell->key);
            }
        }

        return $out;
    }

    public function replace(Location $key, string $from, ?string $to): bool
    {
        if ($key->isNative()) {
            return $this->native->replace($key, $from, $to);
        }
        $source = $this->sources->get($key->source);

        return $source !== null && $source->replace($key->cell(), $from, $to);
    }

    public function transaction(callable $fn): void
    {
        $this->native->transaction($fn);
    }

    public function versioned(int $entryId): bool
    {
        return $this->native->versioned($entryId);
    }

    public function saveRevision(int $entryId): void
    {
        $this->native->saveRevision($entryId);
    }

    public function versionedEntries(array $entryIds): array
    {
        return $this->native->versionedEntries($entryIds);
    }

    public function unversionedChannels(array $entryIds): array
    {
        return $this->native->unversionedChannels($entryIds);
    }

    public function clearCaches(): void
    {
        $this->native->clearCaches();
    }
}
