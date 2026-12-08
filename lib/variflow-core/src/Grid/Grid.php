<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Grid;

use BisonDigital\Variflow\Core\Model\Naming;

/**
 * A token file's grid (1.3.0), read and checked by GridReader: the column count, gutter,
 * containers, breakpoints, the narrowest span and the layout presets.
 *
 * Gutter and containers are var()s at run time (schemes may change them). Columns, minSpan and
 * the breakpoints are fixed at build time: container and media queries can't read custom
 * properties, so the layout stylesheet writes the breakpoints' literal values.
 */
final class Grid
{
    public const COLUMNS = 'grid.columns';
    public const GUTTER = 'grid.gutter';
    public const MIN_SPAN = 'grid.minSpan';
    /** Container name => token. `full` needs no token. */
    public const CONTAINERS = ['default' => 'grid.container.default', 'wide' => 'grid.container.wide'];
    public const BREAKPOINT_GROUP = 'breakpoint';
    public const REQUIRED_BREAKPOINTS = ['sm', 'md', 'lg'];
    /** Where tablet spans start. */
    public const TABLET_FROM = 'sm';
    public const DEFAULT_STACK_BELOW = 'md';

    /**
     * @param array<string, string> $containers  name => value, as :root has it ("1200px")
     * @param array<string, string> $breakpoints name => literal value, narrowest first ("768px")
     * @param list<Preset>          $presets
     * @param bool                  $presetsDefault true when the file has none and these are the defaults
     */
    public function __construct(
        public readonly int $columns,
        public readonly int $minSpan,
        public readonly string $gutter,
        public readonly array $containers,
        public readonly array $breakpoints,
        public readonly array $presets,
        public readonly bool $presetsDefault,
    ) {
    }

    public function preset(string $name): ?Preset
    {
        foreach ($this->presets as $preset) {
            if ($preset->name === $name) {
                return $preset;
            }
        }

        return null;
    }

    /** The most items any preset lays out. */
    public function maxItems(): int
    {
        return max(1, ...array_map(fn (Preset $p) => count($p->spans), $this->presets));
    }

    /**
     * What the manifest, the CP and the Integration API read. Every length carries its token,
     * its CSS variable and its value.
     *
     * @return array<string, mixed>
     */
    public function toArray(string $prefix): array
    {
        $entry = fn (string $token, string $value) => ['token' => $token, 'cssName' => Naming::cssName($token, $prefix), 'value' => $value];
        $containers = [];
        foreach ($this->containers as $name => $value) {
            $containers[$name] = $entry(self::CONTAINERS[$name], $value);
        }
        $breakpoints = [];
        foreach ($this->breakpoints as $name => $value) {
            $breakpoints[$name] = $entry(self::BREAKPOINT_GROUP . '.' . $name, $value);
        }

        return [
            'columns' => $this->columns,
            'minSpan' => $this->minSpan,
            'gutter' => $entry(self::GUTTER, $this->gutter),
            'containers' => $containers === [] ? new \stdClass() : $containers,
            'breakpoints' => $breakpoints,
            'presetsDefault' => $this->presetsDefault,
            'presets' => array_map(fn (Preset $p) => $p->toArray(), $this->presets),
        ];
    }
}
