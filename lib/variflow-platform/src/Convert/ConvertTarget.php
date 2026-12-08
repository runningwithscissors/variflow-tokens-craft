<?php

namespace BisonDigital\Variflow\Platform\Convert;

/**
 * The field a conversion works on, as the conversion logic sees it: its site, ID, current type
 * and settings, and (EE) the Grid column inside it. Each CMS extends it with where the values are
 * stored and how templates name it (EE's ConvertTarget: native fields and Grid columns; Craft's: a
 * field, wherever its layouts place it).
 */
abstract class ConvertTarget
{
    /** @param array<string, mixed> $settings the field's current settings, as the CMS stores them */
    public function __construct(
        public readonly int $siteId,
        public readonly int $fieldId,
        public readonly string $type,
        public readonly array $settings,
        public readonly ?int $gridColId = null,
    ) {
    }

    public function isGrid(): bool
    {
        return $this->gridColId !== null;
    }

    /** What the CLI takes and the CP posts: "hero_bg" (EE: "cards:swatch" for a Grid column). */
    abstract public function key(): string;

    abstract public function label(): string;

    abstract public function typeLabel(): string;

    /** The template code that keeps working after the conversion (EE {hero_bg}, Craft {{ entry.heroBg }}). */
    abstract public function tag(): string;

    /** The same, for the literal value (EE {hero_bg:value}, Craft {{ entry.heroBg.value }}). */
    abstract public function valueTag(): string;
}
