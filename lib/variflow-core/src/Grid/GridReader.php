<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Grid;

use BisonDigital\Variflow\Core\Compile\SchemeBlockBuilder;
use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\LayoutPresets;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Token;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\Value\Dimension;
use BisonDigital\Variflow\Core\Model\Value\NumberValue;
use BisonDigital\Variflow\Core\Model\Value\Value;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Validate\Issue;

/**
 * Finds a token file's grid and checks it (1.3.0).
 *
 * The grid is recognised by its paths: `grid.columns` turns it on. Without it nothing here
 * applies, so a file without a grid validates and compiles exactly as before. With it, the grid
 * also needs `grid.gutter` and `breakpoint.sm`, `.md` and `.lg`; until it has them it's a warning
 * (grid_incomplete) and there's no grid, which keeps a 1.2 file that happens to use these names
 * building. Layout presets without a complete grid are an error.
 */
final class GridReader
{
    public const MAX_COLUMNS = 48;
    private const NAME_PATTERN = '#^[A-Za-z0-9][A-Za-z0-9_/-]{0,39}$#';
    private const REM_PX = 16.0;

    private ValueSerializer $serializer;

    public function __construct(private readonly Resolver $resolver = new Resolver())
    {
        $this->serializer = new ValueSerializer();
    }

    public function read(TokenSet $set): GridRead
    {
        $presets = $set->presets;
        $columnsToken = $set->get(Grid::COLUMNS);
        if ($columnsToken === null) {
            return new GridRead(null, $presets === null ? [] : [$this->withoutGrid($presets, 'there is no grid.columns token')]);
        }

        $missing = [];
        foreach ([Grid::GUTTER, ...array_map(fn ($b) => Grid::BREAKPOINT_GROUP . '.' . $b, Grid::REQUIRED_BREAKPOINTS)] as $name) {
            if (! $set->has($name)) {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            $issues = [Issue::warning(
                'grid_incomplete',
                sprintf('The grid needs %s as well as grid.columns. Until it has them there are no layout presets or layout stylesheet.', self::andList($missing)),
                ['missing' => $missing],
                Grid::COLUMNS,
                null,
                ...self::at($columnsToken),
            )];
            if ($presets !== null) {
                $issues[] = $this->withoutGrid($presets, 'the grid is incomplete');
            }

            return new GridRead(null, $issues);
        }

        $issues = [];
        $rootScheme = $set->defaultScheme !== null && $set->scheme($set->defaultScheme) !== null ? $set->defaultScheme : null;

        // Columns and the narrowest span: whole numbers.
        $columns = $this->wholeNumber($set, Grid::COLUMNS, 1, self::MAX_COLUMNS, $issues);
        $minSpan = 1;
        if ($set->has(Grid::MIN_SPAN)) {
            $minSpan = $this->wholeNumber($set, Grid::MIN_SPAN, 1, $columns ?? self::MAX_COLUMNS, $issues);
        }

        // Gutter and containers: any dimension; :root's value.
        $gutter = $this->dimension($set, Grid::GUTTER, $rootScheme, false, $issues);
        $containers = [];
        foreach (Grid::CONTAINERS as $container => $token) {
            if ($set->has($token)) {
                $value = $this->dimension($set, $token, $rootScheme, false, $issues);
                if ($value !== null) {
                    $containers[$container] = $this->css($value);
                }
            }
        }

        // Breakpoints: every breakpoint.<name>, px or rem, increasing.
        $breakpoints = [];
        $px = [];
        foreach ($set->tokens as $name => $token) {
            $segments = explode('.', (string) $name);
            if (count($segments) !== 2 || $segments[0] !== Grid::BREAKPOINT_GROUP) {
                continue;
            }
            $value = $this->dimension($set, (string) $name, null, true, $issues);
            if ($value !== null) {
                $breakpoints[$segments[1]] = $this->css($value);
                $px[$segments[1]] = $value->unit === 'rem' ? $value->value * self::REM_PX : $value->value;
            }
        }
        $issues = [...$issues, ...$this->orderIssues($set, $px)];
        asort($px);
        $sorted = [];
        foreach (array_keys($px) as $name) {
            $sorted[(string) $name] = $breakpoints[$name];
        }
        $breakpoints = $sorted;

        // Schemes may change the gutter and containers, never the build-time numbers.
        $issues = [...$issues, ...$this->fixedIssues($set)];

        if ($columns === null || $minSpan === null || $gutter === null || self::hasErrors($issues)) {
            return new GridRead(null, $issues);
        }

        $default = $presets === null || $presets->isEmpty();
        if ($default) {
            $list = DefaultPresets::for($columns, $minSpan);
        } else {
            [$list, $presetIssues] = $this->presets($presets, $columns, $minSpan, $px);
            $issues = [...$issues, ...$presetIssues];
            if (self::hasErrors($presetIssues)) {
                return new GridRead(null, $issues);
            }
        }

        return new GridRead(new Grid($columns, $minSpan, $this->css($gutter), $containers, $breakpoints, $list, $default), $issues);
    }

    // -- tokens ----------------------------------------------------------------------------------

    /** @param list<Issue> $issues */
    private function wholeNumber(TokenSet $set, string $name, int $min, int $max, array &$issues): ?int
    {
        $value = $this->resolved($set, $name, null);
        if ($value === false) {
            return null;
        }
        $n = $value instanceof NumberValue ? $value->value : null;
        if ($n === null || (float) $n !== floor((float) $n) || $n < $min || $n > $max) {
            $issues[] = $this->tokenIssue($set, $name, sprintf('%s must be a whole number from %d to %d%s.', $name, $min, $max, $n === null ? ' (a number token)' : sprintf('; it is %s', ValueSerializer::number($n))), ['min' => $min, 'max' => $max]);

            return null;
        }

        return (int) $n;
    }

    /** @param list<Issue> $issues */
    private function dimension(TokenSet $set, string $name, ?string $scheme, bool $pxOrRem, array &$issues): ?Dimension
    {
        $value = $this->resolved($set, $name, $scheme);
        if ($value === false) {
            return null;
        }
        if (! $value instanceof Dimension || ($pxOrRem && ! in_array($value->unit, ['px', 'rem'], true))) {
            $issues[] = $this->tokenIssue($set, $name, sprintf('%s must be a dimension%s.', $name, $pxOrRem ? ' in px or rem' : ''), ['expected' => 'dimension']);

            return null;
        }

        return $value;
    }

    /** The resolved value; false when it doesn't resolve (that's reported on the token already). */
    private function resolved(TokenSet $set, string $name, ?string $scheme): Value|false|null
    {
        $resolved = $this->resolver->resolve($set, Reference::token($name), $scheme);

        return $resolved->resolved ? $resolved->value : false;
    }

    /**
     * sm < md < lg, and no two breakpoints the same width.
     *
     * @param array<string, float> $px
     * @return list<Issue>
     */
    private function orderIssues(TokenSet $set, array $px): array
    {
        $issues = [];
        $previous = null;
        foreach (Grid::REQUIRED_BREAKPOINTS as $name) {
            if (! isset($px[$name])) {
                $previous = null;
                continue;
            }
            if ($previous !== null && $px[$name] <= $px[$previous]) {
                $issues[] = $this->tokenIssue($set, Grid::BREAKPOINT_GROUP . '.' . $name, sprintf('breakpoint.%s must be wider than breakpoint.%s.', $name, $previous), ['after' => $previous]);
            }
            $previous = $name;
        }
        $seen = [];
        foreach ($px as $name => $width) {
            $key = (string) $width;
            if (isset($seen[$key]) && $issues === []) {
                $issues[] = $this->tokenIssue($set, Grid::BREAKPOINT_GROUP . '.' . $name, sprintf('breakpoint.%s is the same width as breakpoint.%s.', $name, $seen[$key]), ['same' => $seen[$key]]);
            }
            $seen[$key] = $name;
        }

        return $issues;
    }

    /** @return list<Issue> grid.columns, grid.minSpan and breakpoints that vary by scheme */
    private function fixedIssues(TokenSet $set): array
    {
        $varying = array_flip(SchemeBlockBuilder::varyingSet($set));
        $issues = [];
        foreach (array_keys($set->tokens) as $name) {
            $name = (string) $name;
            $fixed = $name === Grid::COLUMNS || $name === Grid::MIN_SPAN || (str_starts_with($name, Grid::BREAKPOINT_GROUP . '.') && substr_count($name, '.') === 1);
            if (! $fixed || ! isset($varying[$name])) {
                continue;
            }
            $why = 'it\'s fixed when the site builds (container and media queries can\'t read CSS variables). Schemes may change grid.gutter and the containers';
            $direct = null;
            foreach ($set->schemes as $scheme) {
                if (($override = $scheme->override($name)) !== null) {
                    $direct = [$scheme, $override];
                    break;
                }
            }
            if ($direct !== null) {
                [$scheme, $override] = $direct;
                $issues[] = Issue::error('grid_scheme_override', sprintf('Scheme "%s" overrides %s, but %s.', $scheme->name, $name, $why), ['token' => $name], $name, $scheme->name, $override->origin, $override->pointer, $override->line);
            } else {
                $issues[] = $this->tokenIssue($set, $name, sprintf('%s changes with the scheme through the token it refers to, but %s.', $name, $why), [], 'grid_scheme_override');
            }
        }

        return $issues;
    }

    // -- presets ---------------------------------------------------------------------------------

    /**
     * @param array<string, float> $breakpoints name => px
     * @return array{0: list<Preset>, 1: list<Issue>}
     */
    private function presets(LayoutPresets $presets, int $columns, int $minSpan, array $breakpoints): array
    {
        $issues = [];
        $error = function (string $code, string $message, string $pointer, array $params = []) use (&$issues, $presets): void {
            $issues[] = Issue::error($code, $message, $params, null, null, $presets->origin, $pointer, $presets->lineOf($pointer));
        };

        if (! is_array($presets->raw) || ! array_is_list($presets->raw)) {
            $error('preset_invalid', 'presets must be a list of presets: { "name": "8/4", "label": "8 / 4", "spans": [8, 4] }.', $presets->pointer);

            return [[], $issues];
        }

        $out = [];
        $names = [];
        foreach ($presets->raw as $i => $raw) {
            $at = $presets->pointer . '/' . $i;
            $n = $i + 1;
            if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                $error('preset_invalid', sprintf('Preset %d must be an object with a name, a label and spans.', $n), $at);
                continue;
            }
            $name = $raw['name'] ?? null;
            if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                $error('preset_invalid', sprintf('Preset %d needs a "name" of letters, digits, "-", "_" and "/", such as "8/4" or "3-across".', $n), $at . (array_key_exists('name', $raw) ? '/name' : ''));
                continue;
            }
            $label = $raw['label'] ?? $name;
            if (! is_string($label) || trim($label) === '') {
                $error('preset_invalid', sprintf('Preset "%s" has a "label" that isn\'t text.', $name), $at . '/label', ['preset' => $name]);
                continue;
            }
            if (isset($names[$name])) {
                $error('preset_name_duplicate', sprintf('Two presets are named "%s" (presets %d and %d). Names must be unique.', $name, $names[$name], $n), $at . '/name', ['preset' => $name]);
                continue;
            }
            $names[$name] = $n;

            $before = count($issues);
            $spans = self::spanList($raw['spans'] ?? null);
            if ($spans === null) {
                $error('preset_invalid', sprintf('Preset "%s" needs "spans": a list of whole numbers of columns, such as [8, 4].', $name), $at . (array_key_exists('spans', $raw) ? '/spans' : ''), ['preset' => $name]);
                continue;
            }
            if (array_sum($spans) !== $columns) {
                $error('preset_spans_sum', sprintf('Preset "%s" spans add up to %d; they must add up to grid.columns (%d).', $name, array_sum($spans), $columns), $at . '/spans', ['preset' => $name, 'sum' => array_sum($spans), 'columns' => $columns]);
            }
            $narrow = array_values(array_filter($spans, fn ($s) => $s < $minSpan));
            if ($narrow !== []) {
                $error('preset_span_narrow', sprintf('Preset "%s" has a span of %d, narrower than grid.minSpan (%d).', $name, min($narrow), $minSpan), $at . '/spans', ['preset' => $name, 'span' => min($narrow), 'minSpan' => $minSpan]);
            }

            $stackBelow = $raw['stackBelow'] ?? Grid::DEFAULT_STACK_BELOW;
            if (! is_string($stackBelow) || ! isset($breakpoints[$stackBelow])) {
                $known = array_keys($breakpoints);
                $error('preset_breakpoint_unknown', sprintf('Preset "%s" stacks below "%s", which isn\'t a breakpoint. Use %s.', $name, is_scalar($stackBelow) ? (string) $stackBelow : gettype($stackBelow), self::orList($known)), $at . (array_key_exists('stackBelow', $raw) ? '/stackBelow' : ''), ['preset' => $name, 'breakpoints' => $known]);
            }

            $tablet = null;
            if (array_key_exists('tablet', $raw) && $raw['tablet'] !== null) {
                $tablet = self::spanList($raw['tablet']);
                $problem = match (true) {
                    $tablet === null => 'must be a list of whole numbers of columns',
                    count($tablet) !== count($spans) => sprintf('has %d spans for %d items', count($tablet), count($spans)),
                    max($tablet) > $columns => sprintf('has a span wider than grid.columns (%d)', $columns),
                    min($tablet) < $minSpan => sprintf('has a span of %d, narrower than grid.minSpan (%d)', min($tablet), $minSpan),
                    ! self::fillsRows($tablet, $columns) => sprintf('must fill whole rows of %d columns (wrapping is fine: [6, 6, 12])', $columns),
                    default => null,
                };
                if ($problem !== null) {
                    $error('preset_tablet_invalid', sprintf('Preset "%s" tablet %s.', $name, $problem), $at . '/tablet', ['preset' => $name]);
                    $tablet = null;
                } elseif (is_string($stackBelow) && isset($breakpoints[$stackBelow], $breakpoints[Grid::TABLET_FROM]) && $breakpoints[$stackBelow] <= $breakpoints[Grid::TABLET_FROM]) {
                    $issues[] = Issue::warning('preset_tablet_unused', sprintf('Preset "%s" stacks below "%s", so its tablet spans (used from sm until it stops stacking) never apply.', $name, $stackBelow), ['preset' => $name], null, null, $presets->origin, $at . '/tablet', $presets->lineOf($at . '/tablet'));
                    $tablet = null;
                }
            }

            if (self::hasErrors(array_slice($issues, $before))) {
                continue;
            }
            $out[] = new Preset($name, trim($label), $spans, (string) $stackBelow, $tablet, Preset::minSlot($spans, $columns, $minSpan));
        }

        return [$out, $issues];
    }

    /** @return list<int>|null */
    private static function spanList(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === [] || ! array_is_list($raw)) {
            return null;
        }
        $out = [];
        foreach ($raw as $span) {
            if (! (is_int($span) || (is_float($span) && floor($span) === $span)) || $span < 1) {
                return null;
            }
            $out[] = (int) $span;
        }

        return $out;
    }

    /** @param list<int> $spans */
    private static function fillsRows(array $spans, int $columns): bool
    {
        $row = 0;
        foreach ($spans as $span) {
            $row += $span;
            if ($row > $columns) {
                return false;
            }
            if ($row === $columns) {
                $row = 0;
            }
        }

        return $row === 0;
    }

    // -- helpers ---------------------------------------------------------------------------------

    private function withoutGrid(LayoutPresets $presets, string $why): Issue
    {
        return Issue::error(
            'grid_presets_without_grid',
            sprintf('The token file has layout presets, but %s. Add grid.columns, grid.gutter and breakpoint.sm, .md and .lg.', $why),
            [],
            null,
            null,
            $presets->origin,
            $presets->pointer,
            $presets->line,
        );
    }

    /** @param array<string, mixed> $params */
    private function tokenIssue(TokenSet $set, string $name, string $message, array $params, string $code = 'grid_token_invalid'): Issue
    {
        $token = $set->get($name);

        return Issue::error($code, $message, $params, $name, null, ...($token === null ? [null, '', null] : self::at($token)));
    }

    /** @return array{0: \BisonDigital\Variflow\Core\Model\Origin, 1: string, 2: ?int} */
    private static function at(Token $token): array
    {
        return [$token->origin, $token->pointer, $token->line];
    }

    private function css(Dimension $value): string
    {
        return (string) $this->serializer->serialize($value);
    }

    /** @param list<Issue> $issues */
    private static function hasErrors(array $issues): bool
    {
        foreach ($issues as $issue) {
            if ($issue->isError()) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $items */
    private static function andList(array $items): string
    {
        return count($items) < 2 ? implode('', $items) : implode(', ', array_slice($items, 0, -1)) . ' and ' . end($items);
    }

    /** @param list<string> $items */
    private static function orList(array $items): string
    {
        $quoted = array_map(fn ($i) => '"' . $i . '"', $items);

        return count($quoted) < 2 ? implode('', $quoted) : implode(', ', array_slice($quoted, 0, -1)) . ' or ' . end($quoted);
    }
}
