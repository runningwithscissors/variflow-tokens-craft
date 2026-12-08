<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Grid;

use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Version;

/**
 * The opt-in layout stylesheet (1.3.0): renders any preset, its reflow and the containers from
 * three attributes, with no framework and no utility classes.
 *
 *   <div data-vf-container="default|wide|full">
 *     <div data-vf-layout="8/4" data-vf-order="reverse"> <div>…</div> <div>…</div> </div>
 *   </div>
 *
 * Each layout is a CSS grid on --vf-grid-columns and --vf-grid-gutter, and a size container.
 * Its items reflow with container queries on the layout's own width, so a layout nested in a
 * narrow slot stacks as it would on a narrow screen. Items stack (full width) by default and take
 * their tablet spans from `sm` and their spans from `stackBelow`, so a browser without container
 * queries gets the stacked layout. Breakpoints are literal values from the build, since queries
 * can't read custom properties. `data-vf-order="reverse"` reverses the items while they're
 * stacked (last first). Every rule is in the variflow.layout cascade layer, so a site's own CSS
 * wins without fighting specificity.
 *
 * Custom spans (Variflow Builder's column dividers): `data-vf-layout="custom"` with each item's
 * span, in whole grid columns, in its `--vf-span` custom property (`style="--vf-span: 7"`). They
 * stack below `md` (the presets' default) and take their spans from there: one rule.
 */
final class LayoutCompiler
{
    public const LAYER = 'variflow.layout';
    public const LAYOUT_ATTRIBUTE = 'data-vf-layout';
    public const CONTAINER_ATTRIBUTE = 'data-vf-container';
    public const ORDER_ATTRIBUTE = 'data-vf-order';
    /** The layout name for custom spans, read from each item's --vf-span. */
    public const CUSTOM = 'custom';
    public const SPAN_PROPERTY = '--vf-span';

    public function compile(Grid $grid, string $prefix = 'vf', bool $minify = false): string
    {
        $var = fn (string $token) => 'var(' . Naming::cssName($token, $prefix) . ')';
        $layout = '[' . self::LAYOUT_ATTRIBUTE . ']';

        // Containers and the grid itself.
        $base = [
            [['[' . self::CONTAINER_ATTRIBUTE . ']'], ['box-sizing' => 'border-box', 'margin-inline' => 'auto', 'padding-inline' => $var(Grid::GUTTER), 'width' => '100%']],
        ];
        foreach (array_keys($grid->containers) as $name) {
            $base[] = [[self::attr(self::CONTAINER_ATTRIBUTE, $name)], ['max-width' => $var(Grid::CONTAINERS[$name])]];
        }
        $base[] = [[self::attr(self::CONTAINER_ATTRIBUTE, 'full')], ['max-width' => 'none', 'padding-inline' => '0']];
        $base[] = [[$layout], [
            'box-sizing' => 'border-box',
            'container-type' => 'inline-size',
            'display' => 'grid',
            'gap' => $var(Grid::GUTTER),
            'grid-template-columns' => 'repeat(' . $var(Grid::COLUMNS) . ', minmax(0, 1fr))',
        ]];
        $base[] = [[$layout . ' > *'], ['grid-column' => '1 / -1', 'min-width' => '0']];

        // Reverse order while stacked: the last item first. Reset where each preset stops stacking.
        $max = $grid->maxItems();
        if ($max > 1) {
            for ($k = 1; $k <= $max; $k++) {
                $base[] = [['[' . self::ORDER_ATTRIBUTE . '="reverse"] > :nth-last-child(' . $k . ')'], ['order' => (string) ($k - $max - 1)]];
            }
        }

        // Per breakpoint, narrowest first: tablet spans from sm, spans from stackBelow.
        $at = array_fill_keys(array_keys($grid->breakpoints), []);
        foreach ($grid->presets as $preset) {
            $unstack = $preset->tablet !== null ? Grid::TABLET_FROM : $preset->stackBelow;
            if ($preset->tablet !== null) {
                $at[Grid::TABLET_FROM][] = ['spans', $preset, $preset->tablet];
            }
            $at[$preset->stackBelow][] = ['spans', $preset, $preset->spans];
            if ($max > 1 && count($preset->spans) > 1) {
                $at[$unstack][] = ['reset', $preset, null];
            }
        }

        // Custom spans, from where presets stop stacking by default.
        if (isset($at[Grid::DEFAULT_STACK_BELOW])) {
            $at[Grid::DEFAULT_STACK_BELOW][] = ['custom', null, null];
            if ($max > 1) {
                $at[Grid::DEFAULT_STACK_BELOW][] = ['reset', new Preset(self::CUSTOM, '', [$grid->columns], Grid::DEFAULT_STACK_BELOW, null, $grid->columns), null];
            }
        }

        $blocks = [];
        foreach ($at as $breakpoint => $items) {
            $rules = [];
            $resets = [];
            foreach ($items as [$kind, $preset, $spans]) {
                if ($kind === 'reset') {
                    $resets[] = self::attr(self::LAYOUT_ATTRIBUTE, $preset->name) . '[' . self::ORDER_ATTRIBUTE . '="reverse"] > *';
                    continue;
                }
                if ($kind === 'custom') {
                    $rules[] = [[self::attr(self::LAYOUT_ATTRIBUTE, self::CUSTOM) . ' > *'], ['grid-column' => 'span var(' . self::SPAN_PROPERTY . ', ' . $grid->columns . ')']];
                    continue;
                }
                array_push($rules, ...$this->spanRules($preset->name, $spans, $grid->columns));
            }
            if ($resets !== []) {
                $rules[] = [$resets, ['order' => '0']];
            }
            if ($rules !== []) {
                $blocks[] = ['(min-width: ' . $grid->breakpoints[$breakpoint] . ')', $rules];
            }
        }

        return $minify ? $this->renderMinified($base, $blocks) : $this->render($base, $blocks);
    }

    /**
     * grid-column spans for a preset's items. The pattern repeats, so a 4-across layout with
     * eight items makes two rows. Every selector has the same specificity, so wider breakpoints
     * win by order.
     *
     * @param list<int> $spans
     * @return list<array{0: list<string>, 1: array<string, string>}>
     */
    private function spanRules(string $name, array $spans, int $columns): array
    {
        $n = count($spans);
        $layout = self::attr(self::LAYOUT_ATTRIBUTE, $name);
        if (count(array_unique($spans)) === 1) {
            return $spans[0] === $columns && $n === 1 ? [] : [[[$layout . ' > :nth-child(n)'], ['grid-column' => 'span ' . $spans[0]]]];
        }
        $bySpan = [];
        foreach ($spans as $i => $span) {
            $bySpan[$span][] = $layout . ' > :nth-child(' . $n . 'n+' . ($i + 1) . ')';
        }
        $rules = [];
        foreach ($bySpan as $span => $selectors) {
            $rules[] = [$selectors, ['grid-column' => 'span ' . $span]];
        }

        return $rules;
    }

    private static function attr(string $attribute, string $value): string
    {
        return '[' . $attribute . '="' . $value . '"]';
    }

    // -- rendering -------------------------------------------------------------------------------

    /**
     * @param list<array{0: list<string>, 1: array<string, string>}> $base
     * @param list<array{0: string, 1: list<array{0: list<string>, 1: array<string, string>}>}> $blocks
     */
    private function render(array $base, array $blocks): string
    {
        $out = '/* Variflow Tokens · layout · core ' . Version::VERSION . " */\n";
        $out .= "/* Breakpoints are this build's literal values: container queries can't read custom properties. */\n";
        $out .= "\n@layer " . self::LAYER . " {\n";
        $out .= implode("\n", array_map(fn ($r) => $this->rule($r[0], $r[1], '  '), $base));
        foreach ($blocks as [$query, $rules]) {
            $out .= "\n  @container " . $query . " {\n";
            $out .= implode("\n", array_map(fn ($r) => $this->rule($r[0], $r[1], '    '), $rules));
            $out .= "  }\n";
        }

        return $out . "}\n";
    }

    /** @param list<string> $selectors @param array<string, string> $declarations */
    private function rule(array $selectors, array $declarations, string $indent): string
    {
        $out = $indent . implode(",\n" . $indent, $selectors) . " {\n";
        foreach ($declarations as $property => $value) {
            $out .= $indent . '  ' . $property . ': ' . $value . ";\n";
        }

        return $out . $indent . "}\n";
    }

    /**
     * @param list<array{0: list<string>, 1: array<string, string>}> $base
     * @param list<array{0: string, 1: list<array{0: list<string>, 1: array<string, string>}>}> $blocks
     */
    private function renderMinified(array $base, array $blocks): string
    {
        $rule = fn (array $r) => implode(',', $r[0]) . '{' . implode(';', array_map(fn ($p, $v) => $p . ':' . $v, array_keys($r[1]), $r[1])) . '}';
        $out = '@layer ' . self::LAYER . '{' . implode('', array_map($rule, $base));
        foreach ($blocks as [$query, $rules]) {
            $out .= '@container ' . $query . '{' . implode('', array_map($rule, $rules)) . '}';
        }

        return $out . "}\n";
    }
}
