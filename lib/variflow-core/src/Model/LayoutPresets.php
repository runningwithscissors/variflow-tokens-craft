<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * The layout presets as written in the token file: `$extensions.variflow.presets` on the `grid`
 * group. Kept raw (decoded JSON, objects as arrays) with the line of every part, so the grid
 * checks can report each problem on its own line. Grid\GridReader validates and reads them.
 */
final class LayoutPresets
{
    /**
     * @param mixed              $raw   the decoded value (a list of preset objects when well-formed)
     * @param array<string, int> $lines JSON pointer => line, for the presets and their fields
     */
    public function __construct(
        public readonly mixed $raw,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
        public readonly array $lines = [],
    ) {
    }

    /** True when the file lists no presets at all (an empty list counts as none). */
    public function isEmpty(): bool
    {
        return $this->raw === [];
    }

    /** Line of a pointer under the presets, or of its nearest parent that has one. */
    public function lineOf(string $pointer): ?int
    {
        while (strlen($pointer) >= strlen($this->pointer)) {
            if (isset($this->lines[$pointer])) {
                return $this->lines[$pointer];
            }
            $cut = strrpos($pointer, '/');
            if ($cut === false) {
                break;
            }
            $pointer = substr($pointer, 0, $cut);
        }

        return $this->line;
    }
}
