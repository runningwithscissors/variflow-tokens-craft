<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Validate;

enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';

    public function rank(): int
    {
        return $this === self::Error ? 0 : 1;
    }
}
