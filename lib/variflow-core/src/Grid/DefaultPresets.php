<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Grid;

/**
 * The presets a grid gets when its token file lists none: full, halves, two-thirds and one-third
 * both ways, three across and four across, wherever the column count divides evenly and every
 * span is at least grid.minSpan. With 12 columns: full, 6/6, 8/4, 4/8, 3-across, 4-across.
 * Three and four across wrap two to a row on tablets.
 */
final class DefaultPresets
{
    /** @return list<Preset> */
    public static function for(int $columns, int $minSpan): array
    {
        $c = $columns;
        $half = intdiv($c, 2);
        $third = intdiv($c, 3);
        $quarter = intdiv($c, 4);
        $candidates = [
            ['full', 'Full width', [$c], null],
        ];
        if ($c % 2 === 0) {
            $candidates[] = ["{$half}/{$half}", "{$half} / {$half}", [$half, $half], null];
        }
        if ($c % 3 === 0) {
            $candidates[] = [($c - $third) . "/{$third}", ($c - $third) . " / {$third}", [$c - $third, $third], null];
            $candidates[] = ["{$third}/" . ($c - $third), "{$third} / " . ($c - $third), [$third, $c - $third], null];
            $candidates[] = ['3-across', '3 across', [$third, $third, $third], $c % 2 === 0 ? [$half, $half, $c] : null];
        }
        if ($c % 4 === 0) {
            $candidates[] = ['4-across', '4 across', [$quarter, $quarter, $quarter, $quarter], [$half, $half, $half, $half]];
        }

        $out = [];
        foreach ($candidates as [$name, $label, $spans, $tablet]) {
            if (min($spans) < $minSpan) {
                continue;
            }
            if ($tablet !== null && min($tablet) < $minSpan) {
                $tablet = null;
            }
            $out[] = new Preset($name, $label, $spans, Grid::DEFAULT_STACK_BELOW, $tablet, Preset::minSlot($spans, $columns, $minSpan));
        }

        return $out;
    }
}
