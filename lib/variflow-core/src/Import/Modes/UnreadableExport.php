<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

/** Files that can't be read as a design-token export: bad JSON, nothing to import, a broken reference. */
final class UnreadableExport extends \RuntimeException
{
}
