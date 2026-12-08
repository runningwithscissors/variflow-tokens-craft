<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * Motion presets as written in the token file (1.5.0): `$extensions.variflow` on the `motion`
 * group holds `entrances`, `interactions`, `stagger`, `reducedMotion` and `reduced` (the
 * reduced-motion values, from a Figma "Reduced" mode). Kept raw (decoded JSON, objects as
 * arrays) with the line of every part, as LayoutPresets is; Motion\MotionReader validates and
 * reads them. `reduced` is kept as overrides, like a scheme's.
 */
final class MotionPresets
{
    public const KEYS = ['entrances', 'interactions', 'stagger', 'reducedMotion', 'reduced'];

    /**
     * @param array<string, mixed>          $raw     the keys above that the file sets, decoded
     * @param array<string, SchemeOverride> $reduced token => its reduced-motion value
     * @param array<string, int>            $lines   JSON pointer => line, for the presets and their fields
     */
    public function __construct(
        public readonly array $raw,
        public readonly array $reduced,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
        public readonly array $lines = [],
    ) {
    }

    /** True when the file lists at least one entrance or interaction. */
    public function hasPresets(): bool
    {
        foreach (['entrances', 'interactions'] as $key) {
            if (is_array($this->raw[$key] ?? null) && $this->raw[$key] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The preset names as written (valid or not), for usage checks: name => "entrance" or
     * "interaction". The first of a duplicate name wins.
     *
     * @return array<string, string>
     */
    public function names(): array
    {
        $out = [];
        foreach (['entrances' => 'entrance', 'interactions' => 'interaction'] as $key => $kind) {
            foreach (is_array($this->raw[$key] ?? null) ? $this->raw[$key] : [] as $preset) {
                if (is_array($preset) && is_string($preset['name'] ?? null)) {
                    $out[$preset['name']] ??= $kind;
                }
            }
        }

        return $out;
    }

    /** Line of a pointer under the motion settings, or of its nearest parent that has one. */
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
