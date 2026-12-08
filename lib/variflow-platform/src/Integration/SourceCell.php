<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * One stored value a content source reports: where it is, what it holds, and how the control
 * panel should name it. Public API (1.2.0): immutable, and stable until 2.0.
 *
 * - `value`: exactly what's stored ("color.action.primary", "scheme:dark", a component variant
 *   "button:outline" (1.3.0, API 3), or "" / " " for nothing). Variflow trims it; an empty value
 *   isn't a use of anything.
 * - `description`: how the CP names the location ("Notes › Spring sale", "Hero › Background");
 *   up to 255 characters are kept.
 * - `editUrl`: where an admin edits it, as a CP path the CMS makes a URL of (EE: the CP/URL
 *   service's make()), with an optional query string ("addons/settings/token_notes/edit?id=4").
 *   Not a compiled URL: compiled CP URLs can carry the session, and these are stored. Null
 *   when there's nowhere to link to; for entry content the CP links to the entry anyway.
 */
final class SourceCell
{
    public function __construct(
        public readonly CellKey $key,
        public readonly string $value,
        public readonly string $description = '',
        public readonly ?string $editUrl = null,
    ) {
    }
}
