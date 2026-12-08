<?php

namespace BisonDigital\Variflow\Platform\Support;

/**
 * Runs a filesystem or network call whose failure the caller already handles, without letting
 * PHP's warning through. `@` isn't enough: EE's CLI error handler prints silenced warnings too.
 */
final class Quiet
{
    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function run(callable $fn): mixed
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }
}
