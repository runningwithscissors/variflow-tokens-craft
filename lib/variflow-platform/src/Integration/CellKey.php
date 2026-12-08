<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * Where one stored token reference lives, in a content source's own terms. Public API (1.2.0):
 * immutable, and stable until 2.0.
 *
 * - `source`: your source's name() ("token_notes"); lower case letters, digits and _, up to 32.
 * - `siteId`: the EE site the content belongs to.
 * - `entryId`: the channel entry that holds it, or 0 for content that isn't part of an entry.
 *   Variflow clears an entry's rows (every source's) when the entry is deleted; for other
 *   content, call Integration::forget() when it goes.
 * - `itemId`: an opaque string only your source understands (a row ID, "12:hero.accent", …), up
 *   to 191 characters. Variflow stores it and hands it back to your replace() unchanged. It must
 *   stay the same for the same location across reads.
 * - `fieldId`: the EE field that holds the content, if there is one (0 if not). The control panel
 *   names that field in "Used in" lists.
 */
final class CellKey
{
    public function __construct(
        public readonly string $source,
        public readonly int $siteId,
        public readonly int $entryId,
        public readonly string $itemId,
        public readonly int $fieldId = 0,
    ) {
        if (! self::validName($source)) {
            throw new \InvalidArgumentException(sprintf('"%s" isn\'t a valid source name: use lower case letters, digits and _, starting with a letter, up to 32 characters.', $source));
        }
        if ($itemId === '' || strlen($itemId) > 191) {
            throw new \InvalidArgumentException('A cell\'s item ID must be 1 to 191 characters.');
        }
        if ($siteId < 1 || $entryId < 0 || $fieldId < 0) {
            throw new \InvalidArgumentException('A cell\'s site ID must be positive, and its entry and field IDs 0 or more.');
        }
    }

    /** Whether $name can be a content source's name. */
    public static function validName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) === 1;
    }

    public function equals(self $other): bool
    {
        return $this->source === $other->source && $this->siteId === $other->siteId && $this->entryId === $other->entryId
            && $this->itemId === $other->itemId && $this->fieldId === $other->fieldId;
    }
}
