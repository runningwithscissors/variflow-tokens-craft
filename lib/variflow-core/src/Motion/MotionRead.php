<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

use BisonDigital\Variflow\Core\Validate\Issue;

/** What MotionReader found: the presets (null when there are none, or they have errors) and their issues. */
final class MotionRead
{
    /** @param list<Issue> $issues */
    public function __construct(
        public readonly ?Motion $motion,
        public readonly array $issues = [],
    ) {
    }
}
