<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Platform\Usage\Location;

/** Finds and rewrites stored references in field data (EE: native fields, Grid and Fluid). */
interface ContentWriter
{
    /**
     * Every location whose stored value is exactly $reference (ignoring surrounding whitespace),
     * read from the field data itself, not the usage index.
     *
     * @return list<Location>
     */
    public function find(int $siteId, string $reference): array;

    /**
     * Write $to where the value at $key is still $from (ignoring surrounding whitespace; an empty
     * $from also matches NULL). False when it no longer is. A null $to stores NULL.
     */
    public function replace(Location $key, string $from, ?string $to): bool;

    /** Run $fn in one database transaction; an exception rolls it back and is rethrown. */
    public function transaction(callable $fn): void;

    /** Whether the CMS keeps revisions for this entry (EE: the entry's versioning setting). */
    public function versioned(int $entryId): bool;

    /** Save a revision of the entry as it is now, the way the CMS does on save. */
    public function saveRevision(int $entryId): void;

    /**
     * Which of these entries the CMS would save a revision for (EE: entry and channel versioning on).
     *
     * @param list<int> $entryIds
     * @return list<int>
     */
    public function versionedEntries(array $entryIds): array;

    /**
     * The entries' containers with versioning off (EE: channels; Craft: sections), so a rewrite
     * can say which changes have no revision to go back to. The name says channels for EE's sake.
     *
     * @param list<int> $entryIds
     * @return array<int, string> container ID => title
     */
    public function unversionedChannels(array $entryIds): array;

    /** Clear the CMS's caches that hold entry data, as an entry save does. */
    public function clearCaches(): void;
}
