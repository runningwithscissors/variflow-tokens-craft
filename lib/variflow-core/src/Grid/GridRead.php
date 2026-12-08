<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Grid;

use BisonDigital\Variflow\Core\Validate\Issue;

/** What GridReader found: the grid (null when there's none, or it has errors) and its issues. */
final class GridRead
{
    /** @param list<Issue> $issues */
    public function __construct(
        public readonly ?Grid $grid,
        public readonly array $issues = [],
    ) {
    }
}
