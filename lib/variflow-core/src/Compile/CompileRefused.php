<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Validate\ValidationReport;

/** compile() validates first and refuses a token set with errors. */
final class CompileRefused extends \RuntimeException
{
    public function __construct(public readonly ValidationReport $report)
    {
        parent::__construct(sprintf('The token set has %d error(s); nothing was compiled.', count($report->errors())));
    }
}
