<?php

namespace BisonDigital\Variflow\Platform\Convert;

/** The site's fields and Grid columns, as conversion targets. */
interface FieldCatalog
{
    /**
     * Fields and Grid columns of a convertible type (ConvertTarget::TYPES), with how many entries
     * hold a value in them.
     *
     * @return list<array{target: ConvertTarget, entries: int}>
     */
    public function convertible(int $siteId): array;

    /** A field ("hero_bg") or Grid column ("cards:swatch") by its key, whatever its type now. */
    public function find(int $siteId, string $key): ?ConvertTarget;

    /** The same, by IDs (a recorded conversion's target). */
    public function byIds(int $siteId, int $fieldId, ?int $gridColId): ?ConvertTarget;

    /** Why this field can't be converted (its type, or how it stores values), or null when it can. */
    public function refusal(ConvertTarget $target): ?string;

    /** What to say when there's no field by that key (it names the CMS's way of naming fields). */
    public function notFound(string $key): string;
}
