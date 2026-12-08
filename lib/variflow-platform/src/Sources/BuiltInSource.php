<?php

namespace BisonDigital\Variflow\Platform\Sources;

use BisonDigital\Variflow\Platform\Integration\ContentSource;
use BisonDigital\Variflow\Platform\Usage\Location;

/**
 * Variflow's own sources (EE: channel storage, Bloqs): the public ContentSource, plus what only
 * Variflow's sources can do because they know its tables. Internal.
 *
 * Sources registered by other add-ons don't implement this: the CP names their locations from
 * the description stored with each usage row, and they tell Variflow about deleted content
 * through Integration::forget().
 */
interface BuiltInSource extends ContentSource
{
    /**
     * How the CP names each location, read live, for keys of this source.
     *
     * @param list<Location> $keys
     * @return array<string, array{location: string, draft: bool}> keyed by item ID
     */
    public function describe(array $keys): array;

    /** Delete this source's usage rows whose location no longer exists. Returns rows removed. */
    public function prune(): int;
}
