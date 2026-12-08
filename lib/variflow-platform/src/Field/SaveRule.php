<?php

namespace BisonDigital\Variflow\Platform\Field;

/**
 * Whether a posted value may be saved. A new value must be an allowed choice in the live build;
 * an unchanged existing value is always accepted (even if it's now deprecated or missing), so
 * editors can save the rest of the entry.
 */
final class SaveRule
{
    /** @return string|true true, or an editor-facing error */
    public static function check(string $posted, string $previous, FieldSettings $settings, ?ManifestView $manifest): string|bool
    {
        $posted = trim($posted);
        if ($posted === '' || $posted === trim($previous)) {
            return true;
        }
        if ($manifest === null) {
            return 'Tokens aren\'t built yet, so this field can\'t take a new value.';
        }
        if (! ChoiceSet::for($settings, $manifest)->has($posted)) {
            return 'That choice isn\'t available for this field.';
        }

        return true;
    }
}
