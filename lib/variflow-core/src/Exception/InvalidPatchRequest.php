<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Exception;

/** A rename or deprecate request that can't be applied as asked. */
final class InvalidPatchRequest extends \InvalidArgumentException
{
}
