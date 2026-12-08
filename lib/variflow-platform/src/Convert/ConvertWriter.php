<?php

namespace BisonDigital\Variflow\Platform\Convert;

use BisonDigital\Variflow\Platform\Changes\ContentWriter;
use BisonDigital\Variflow\Platform\Usage\Location;

/** A ContentWriter that can also list every stored value of one field, for conversions. */
interface ConvertWriter extends ContentWriter
{
    /**
     * Every stored value of the target field, including empty ones (null when nothing is stored).
     *
     * @return list<array{0: Location, 1: ?string}>
     */
    public function cells(ConvertTarget $target): array;
}
