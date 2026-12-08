<?php

namespace BisonDigital\Variflow\Platform\Usage;

use BisonDigital\Variflow\Platform\Integration\CellKey;

/**
 * Where one stored token reference lives, in terms every CMS can use. The usage index, the build
 * guard, rewrites, remaps and Undo pass these around. Each CMS's stores map them to and from their
 * own rows (EE: UsageKey and the variflow_usage columns).
 *
 * - `source`: the content source that holds it. One source is the CMS's own field storage, the
 *   **native** source (EE: "channel"). Other sources are Bloqs, other add-ons, and so on.
 * - `siteId`, `entryId`, `fieldId`: the site, the entry (or element) that holds it (0 for content
 *   outside entries), and the top-level field (0 if none).
 * - `path`: where inside that field. Each segment means something only to the source.
 *   - **Native:** the CMS's sub-locations, outermost first. EE uses three: Grid row, Grid column
 *     and Fluid field data, each '' when not inside one.
 *   - **Other sources:** exactly one segment, the source's opaque item ID.
 *
 * As a public CellKey, a native location's item ID is its path joined with ':' (so a native path
 * needs at least one segment, and segments can't contain ':'). Any other source's item ID is its
 * single segment, unchanged.
 */
class Location
{
    public const SEPARATOR = ':';

    /** @param list<string> $path */
    public function __construct(
        public readonly string $source,
        public readonly int $siteId,
        public readonly int $entryId,
        public readonly int $fieldId,
        public readonly array $path,
        public readonly bool $native,
    ) {
    }

    /** A CellKey's location. $native: whether its source is this CMS's own field storage. */
    public static function of(CellKey $cell, bool $native): self
    {
        return new self($cell->source, $cell->siteId, $cell->entryId, $cell->fieldId, $native ? explode(self::SEPARATOR, $cell->itemId) : [$cell->itemId], $native);
    }

    /** In the field itself. */
    public const PLACE_FIELD = 'field';
    /** In a Grid row (EE). */
    public const PLACE_GRID = 'grid';
    /** Inside a Fluid field (EE), Grid rows there included. */
    public const PLACE_FLUID = 'fluid';

    /**
     * Where in its field it is, for counts like the conversion review's: one of the PLACE_
     * constants. A plain location is always in the field itself; a CMS with nested containers
     * says otherwise in its subclass (EE: UsageKey).
     */
    public function place(): string
    {
        return self::PLACE_FIELD;
    }

    /** Whether it's in the CMS's own field storage (EE: channel fields, Grid and Fluid). */
    public function isNative(): bool
    {
        return $this->native;
    }

    /** The item ID a CellKey carries for this location. */
    public function itemId(): string
    {
        return $this->native ? implode(self::SEPARATOR, $this->path) : (string) ($this->path[0] ?? '');
    }

    /** The same location as the public CellKey content sources use. */
    public function cell(): CellKey
    {
        return new CellKey($this->source, $this->siteId, $this->entryId, $this->itemId(), $this->fieldId);
    }
}
