<?php

namespace BisonDigital\Variflow\Platform\Convert;

use BisonDigital\Variflow\Platform\Usage\Location;

/**
 * One row of variflow_conversion_cells: a cell the conversion changes, with the value it held.
 * The backup is complete before the first content write.
 */
final class ConversionCell
{
    public const PENDING = 0;
    /** The conversion wrote $new. */
    public const WRITTEN = 1;
    /** An editor changed the cell after the review; left alone. */
    public const SKIPPED = 2;
    /** Undo put $old back. */
    public const RESTORED = 3;
    /** Undo left it alone: an editor changed it after the conversion. */
    public const KEPT = 4;

    public function __construct(
        public readonly ?int $id,
        public readonly Location $key,
        public readonly ?string $old,
        public readonly ?string $new,
        public readonly int $done = self::PENDING,
    ) {
    }

    /** The old value as the conversion compared it: trimmed, NULL as empty. */
    public function oldTrimmed(): string
    {
        return trim((string) $this->old);
    }
}
