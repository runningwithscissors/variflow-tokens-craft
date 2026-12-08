<?php

namespace BisonDigital\Variflow\Platform\Cp;

/**
 * Where a reference is stored, with the names the CP shows (entry, group, field, location).
 * "group" is how the CMS groups entries: EE's channel, Craft's section.
 */
interface UsageQuery
{
    /**
     * One row per usage-index row, newest edit first.
     *
     * "field" is the top-level field the editor sees (EE: a Grid or Fluid field for nested values);
     * "location" is the path inside it ("› Row 2 › Heading colour"), or "".
     * "url" (optional) is where the CP links the row (Craft: the outer entry for a Matrix block).
     *
     * "reference" is the stored string: an old name when the content predates a rename.
     * "source" is where it's stored (EE: "channel", "bloqs"; Craft: "entries"); "draft" is true
     * for a draft (EE: a Bloqs draft block).
     *
     * @param list<string> $references the token's name plus any old names that rename to it
     * @return list<array{reference: string, entryId: int, title: string, groupId: int, group: string, fieldId: int, field: string, location: string, editedAt: ?int, author: ?string, source: string, draft: bool}>
     */
    public function rows(int $siteId, array $references): array;
}
