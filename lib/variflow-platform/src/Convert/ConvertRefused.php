<?php

namespace BisonDigital\Variflow\Platform\Convert;

/** A conversion (or its undo) that can't go ahead, with a message for the person who asked. */
final class ConvertRefused extends \RuntimeException
{
    public const NOT_CONVERTIBLE = 'not_convertible';
    public const STALE = 'stale';
    public const MEDIUM = 'medium';
    public const UNLICENSED = 'unlicensed';
    public const INVALID = 'invalid';
    public const BUSY = 'busy';
    public const OTHER = 'other';

    public function __construct(string $message, public readonly string $reason = self::OTHER)
    {
        parent::__construct($message);
    }
}
