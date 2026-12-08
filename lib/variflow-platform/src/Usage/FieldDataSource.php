<?php

namespace BisonDigital\Variflow\Platform\Usage;


/** Every stored value of every Variflow field (EE: native, Grid and Fluid), for rebuilding usage. */
interface FieldDataSource
{
    /**
     * Each cell: [key, value], plus the CP's description and edit URL for sources that have them.
     *
     * @return iterable<array{0: Location, 1: string, 2?: string, 3?: ?string}>
     */
    public function cells(int $siteId): iterable;
}
