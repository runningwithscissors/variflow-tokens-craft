<?php

namespace BisonDigital\Variflow\Platform\Changes;

/** A rename, deprecation or remap that can't be recorded; the message says why. */
final class ChangeRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $existingId = null)
    {
        parent::__construct($message);
    }
}
