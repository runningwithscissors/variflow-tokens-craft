<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Exception;

/**
 * Thrown by facade methods that a later phase will implement.
 */
final class NotImplemented extends \LogicException
{
    public static function method(string $method, string $phase): self
    {
        return new self(sprintf('Variflow::%s() is not implemented yet (%s).', $method, $phase));
    }
}
