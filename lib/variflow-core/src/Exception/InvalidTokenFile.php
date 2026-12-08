<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Exception;

use BisonDigital\Variflow\Core\Validate\ValidationReport;

/**
 * A token file that can't be loaded at all: invalid JSON, or a root that isn't an object.
 * Anything less severe is reported as an issue on the loaded TokenSet instead.
 */
final class InvalidTokenFile extends \RuntimeException
{
    public function __construct(public readonly ValidationReport $report)
    {
        $first = $report->errors()[0] ?? null;
        parent::__construct($first?->message ?? 'Invalid token file.');
    }
}
