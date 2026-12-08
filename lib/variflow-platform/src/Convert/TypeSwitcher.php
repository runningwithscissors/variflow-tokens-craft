<?php

namespace BisonDigital\Variflow\Platform\Convert;

/** Changes a field's (or Grid column's) type and settings, and reads its current type. */
interface TypeSwitcher
{
    /** The type it has now, or null when the field or column no longer exists. */
    public function currentType(ConvertTarget $target): ?string;

    /** @param array<string, mixed> $settings exactly what EE should store */
    public function switchTo(ConvertTarget $target, string $type, array $settings): void;
}
