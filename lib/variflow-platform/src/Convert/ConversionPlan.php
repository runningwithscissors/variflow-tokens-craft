<?php

namespace BisonDigital\Variflow\Platform\Convert;

use BisonDigital\Variflow\Core\Convert\ValueMatch;
use BisonDigital\Variflow\Core\Convert\ValueMatcher;
use BisonDigital\Variflow\Platform\Usage\Location;
use BisonDigital\Variflow\Platform\Field\ChoiceSet;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * The review of one field conversion: every distinct stored value, the token it's nearest to, and
 * what it will become. Built fresh on every round trip from the field's cells, the target settings
 * and the posted decisions (decision 6: nothing about a review is stored).
 *
 * What a value becomes ("map to"):
 *   a choice's ref   store that token or scheme
 *   ""               the field default (stores an empty value)
 *   KEEP_RAW         leave the value as it is (the escape hatch; off unless asked for)
 */
final class ConversionPlan
{
    public const KEEP_RAW = '__raw';

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, array<string, mixed>> choice ref => choice */
    private array $choices = [];

    /**
     * @param list<array{0: Location, 1: ?string}> $cells
     * @param array<string, string>                $decisions row key (md5 of the value) => map to
     * @param bool                                 $acceptMedium a medium match maps without a decision (CLI --accept-medium; the CP pre-fills mediums)
     * @param bool                                 $hatchToggled the escape hatch changed since the posted decisions: an outlier still on
     *                                                           the old default takes the new one
     */
    public function __construct(
        public readonly ConvertTarget $target,
        public readonly FieldSettings $settings,
        private readonly ManifestView $manifest,
        private readonly array $cells,
        array $decisions = [],
        public readonly bool $keepRaw = false,
        public readonly bool $acceptMedium = true,
        bool $hatchToggled = false,
    ) {
        foreach (ChoiceSet::for($settings, $manifest)->choices as $choice) {
            $this->choices[$choice['ref']] = $choice;
        }

        $byValue = [];
        foreach ($cells as [$key, $raw]) {
            $value = trim((string) $raw);
            $byValue[$value]['cells'] = ($byValue[$value]['cells'] ?? 0) + 1;
            $byValue[$value]['entries'][$key->entryId] = true;
        }
        $values = array_map('strval', array_keys($byValue));
        $matches = (new ValueMatcher())->match($values, $this->matcherChoices(), $settings->isScheme() ? 'scheme' : 'token', $manifest->prefix());

        $order = ['exact' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, 'unparseable' => 4, 'empty' => 5];
        foreach ($matches as $i => $match) {
            $value = $values[$i];
            $key = self::rowKey($value);
            $default = $match->isOutlier() ? ($keepRaw ? self::KEEP_RAW : '') : (string) $match->ref;
            $mapTo = $default;
            $error = null;
            $decided = array_key_exists($key, $decisions);
            if ($decided && $hatchToggled && $match->isOutlier() && in_array($decisions[$key], ['', self::KEEP_RAW], true)) {
                $decided = false;
            }
            if ($decided) {
                $posted = trim((string) $decisions[$key]);
                if ($posted === self::KEEP_RAW && ! $keepRaw) {
                    $posted = '';
                }
                if ($posted === '' || $posted === self::KEEP_RAW || isset($this->choices[$posted])) {
                    $mapTo = $posted;
                } else {
                    $error = sprintf('"%s" isn\'t one of this field\'s choices.', $posted);
                }
            }
            $this->rows[] = [
                'key' => $key,
                'value' => $value,
                'cells' => $byValue[$value]['cells'],
                'entries' => count($byValue[$value]['entries']),
                'match' => $match,
                'mapTo' => $mapTo,
                'decided' => $decided,
                'error' => $error,
                'sort' => $order[$match->confidence] ?? 9,
            ];
        }
        // Matched rows by confidence, then most used first; outliers the same way.
        usort($this->rows, fn ($a, $b) => [$a['sort'], -$a['cells'], $a['value']] <=> [$b['sort'], -$b['cells'], $b['value']]);
    }

    /** The key a row's decision is posted under: the value may hold any characters. */
    public static function rowKey(string $value): string
    {
        return md5($value);
    }

    /**
     * What the review was built from: each distinct value (trimmed) and how many cells hold it.
     * Convert refuses when this has changed since the review.
     */
    public function hash(): string
    {
        $counts = [];
        foreach ($this->rows as $row) {
            $counts[$row['value']] = $row['cells'];
        }
        ksort($counts, SORT_STRING);

        return hash('sha256', $this->target->key() . "\n" . json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return list<array<string, mixed>> Exact, High and Medium */
    public function matched(): array
    {
        return array_values(array_filter($this->rows, fn ($r) => ! $r['match']->isOutlier()));
    }

    /** @return list<array<string, mixed>> Low, No value and Unparseable */
    public function outliers(): array
    {
        return array_values(array_filter($this->rows, fn ($r) => $r['match']->isOutlier()));
    }

    /** @return array<string, array<string, mixed>> */
    public function choices(): array
    {
        return $this->choices;
    }

    /** @return array<string, mixed>|null */
    public function choice(?string $ref): ?array
    {
        return $ref === null ? null : ($this->choices[$ref] ?? null);
    }

    /** Rows whose posted decision was refused. */
    public function valid(): bool
    {
        foreach ($this->rows as $row) {
            if ($row['error'] !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Medium rows nobody decided on: the CLI stops on these without --accept-medium.
     *
     * @return list<array<string, mixed>>
     */
    public function undecidedMediums(): array
    {
        if ($this->acceptMedium) {
            return [];
        }

        return array_values(array_filter($this->rows, fn ($r) => $r['match']->confidence === ValueMatch::MEDIUM && ! $r['decided']));
    }

    /** @return array<string, string|null> stored value (trimmed) => new value; null keeps it */
    public function mapping(): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            $out[$row['value']] = $row['mapTo'] === self::KEEP_RAW ? null : $row['mapTo'];
        }

        return $out;
    }

    /**
     * Every cell that changes, with the value it holds now: the backup.
     *
     * @return list<ConversionCell>
     */
    public function writes(): array
    {
        $map = $this->mapping();
        $out = [];
        foreach ($this->cells as [$key, $raw]) {
            $old = trim((string) $raw);
            $new = $map[$old] ?? null;
            if ($new === null || $new === $old) {
                continue;
            }
            $out[] = new ConversionCell(null, $key, $raw, $new);
        }

        return $out;
    }

    /**
     * The numbers the summary strip and the dry run show.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $refs = [];
        $mapped = [];
        $outlierEntries = [];
        $medium = 0;
        $outliers = 0;
        foreach ($this->rows as $row) {
            if ($row['mapTo'] !== '' && $row['mapTo'] !== self::KEEP_RAW) {
                $refs[$row['mapTo']] = true;
            }
            if ($row['match']->confidence === ValueMatch::MEDIUM) {
                $medium++;
            }
            if ($row['match']->isOutlier()) {
                $outliers++;
            }
        }
        $writes = $this->writes();
        $entries = [];
        // Where the cells are, each counted once: inside Fluid (Grid rows there too), Grid rows, or the
        // field itself, as each location's place() says (only EE has Fluid and Grid).
        $native = 0;
        $fluid = 0;
        $grid = 0;
        foreach ($writes as $cell) {
            $entries[$cell->key->entryId] = true;
            match ($cell->key->place()) {
                Location::PLACE_FLUID => $fluid++,
                Location::PLACE_GRID => $grid++,
                default => $native++,
            };
        }
        $map = $this->mapping();
        $outlierValues = [];
        foreach ($this->rows as $row) {
            if ($row['match']->isOutlier()) {
                $outlierValues[$row['value']] = true;
            }
        }
        foreach ($this->cells as [$key, $raw]) {
            $value = trim((string) $raw);
            $to = $map[$value] ?? null;
            if ($to !== null && $to !== '') {
                $mapped[$key->entryId] = true;
            }
            if (isset($outlierValues[$value])) {
                $outlierEntries[$key->entryId] = true;
            }
        }
        $allEntries = [];
        foreach ($this->cells as [$key]) {
            $allEntries[$key->entryId] = true;
        }

        return [
            'values' => count($this->rows),
            'tokens' => count($refs),
            'refs' => array_keys($refs),
            'cells' => count($this->cells),
            'entries' => count($allEntries),
            'entries_mapped' => count($mapped),
            'medium' => $medium,
            'outliers' => $outliers,
            'outlier_entries' => count($outlierEntries),
            'writes' => count($writes),
            'write_entries' => count($entries),
            'write_entry_ids' => array_keys($entries),
            'native_cells' => $native,
            'fluid_cells' => $fluid,
            'grid_cells' => $grid,
        ];
    }

    /** The settings the CMS stores for the converted field. @return array<string, mixed> */
    public function toSettings(): array
    {
        $settings = $this->settings->toArray();
        // As the fieldtype saves it: every scheme ticked means "all".
        $all = array_keys($this->manifest->schemes());
        $chosen = $settings['variflow_allowed_schemes'];
        sort($all);
        sort($chosen);
        if ($chosen === $all) {
            $settings['variflow_allowed_schemes'] = [];
        }
        if ($this->target->isGrid()) {
            $settings['field_required'] = (string) ($this->target->settings['field_required'] ?? 'n');
        }

        return $settings;
    }

    /**
     * Step 1's pre-fill: scheme mode when every value names a scheme; otherwise token mode with
     * the type most values read as (semantic tokens, in the groups the matches fall in), and the
     * token most cells match as the default.
     *
     * @param list<array{0: Location, 1: ?string}> $cells
     */
    public static function suggest(array $cells, ManifestView $manifest): FieldSettings
    {
        $counts = [];
        foreach ($cells as [, $raw]) {
            $v = trim((string) $raw);
            if ($v !== '') {
                $counts[$v] = ($counts[$v] ?? 0) + 1;
            }
        }
        $values = array_map('strval', array_keys($counts));
        $matcher = new ValueMatcher();

        // Scheme mode when every value names a scheme.
        $schemes = [];
        foreach (array_keys($manifest->schemes()) as $name) {
            $schemes[] = ChoiceSet::schemeChoice($manifest, $name) + ['value' => null];
        }
        if ($values !== [] && $schemes !== []) {
            $all = $matcher->match($values, $schemes, 'scheme', $manifest->prefix());
            if (array_filter($all, fn (ValueMatch $m) => $m->confidence !== ValueMatch::EXACT) === []) {
                return new FieldSettings('scheme', null, [], [], [], [], self::mostUsed($all, $counts) ?? '', 'cards');
            }
        }

        // The type most cells read as, against every live token.
        $tokens = array_filter($manifest->tokens(), fn ($t) => ! $t['deprecated']);
        $choices = self::tokenChoices($tokens);
        $matches = $matcher->match($values, $choices, 'token', $manifest->prefix());
        $byType = [];
        foreach ($matches as $m) {
            $type = $m->unit === 'deltaE' ? 'color' : ($m->unit === 'px' ? 'dimension' : ($m->ref !== null && ! $m->isOutlier() ? (string) $tokens[$m->ref]['type'] : null));
            if ($type !== null) {
                $byType[$type] = ($byType[$type] ?? 0) + $counts[$m->value];
            }
        }
        if ($byType === []) {
            return new FieldSettings('token', null, [], [], [], [], '', 'dropdown');
        }
        arsort($byType);
        $type = (string) array_key_first($byType);

        $ofType = array_filter($tokens, fn ($t) => $t['type'] === $type);
        $semantic = array_filter($ofType, fn ($t) => $t['tier'] === 'semantic');
        $tiers = $semantic !== [] ? ['semantic'] : [];
        $pool = $semantic !== [] ? $semantic : $ofType;
        $groups = self::coveringGroups($values, $counts, $pool, $manifest->prefix());
        if ($groups !== []) {
            $pool = array_filter($pool, function ($t) use ($groups) {
                foreach ($groups as $g) {
                    if (str_starts_with((string) $t['name'], $g . '.')) {
                        return true;
                    }
                }

                return false;
            });
        }
        $matches = $matcher->match($values, self::tokenChoices($pool), 'token', $manifest->prefix());

        $display = in_array($type, ['color', 'dimension'], true) ? 'swatches' : 'dropdown';

        return new FieldSettings('token', null, $tiers, [$type], $groups, [], self::mostUsed($matches, $counts) ?? '', $display);
    }

    /**
     * Up to three token groups ("color.surface") that between them match the most cells with
     * confidence, picked greedily. Several tokens often share a value (a surface colour and the
     * text on a button); keeping to the groups that cover the field's values keeps those apart.
     *
     * @param list<string>                         $values
     * @param array<string, int>                   $counts
     * @param array<string, array<string, mixed>>  $pool
     * @return list<string> empty when grouping doesn't help
     */
    private static function coveringGroups(array $values, array $counts, array $pool, string $prefix): array
    {
        $byGroup = [];
        foreach ($pool as $name => $t) {
            $segments = explode('.', (string) $name);
            if (count($segments) > 2) {
                $byGroup[implode('.', array_slice($segments, 0, -1))][$name] = $t;
            }
        }
        $matcher = new ValueMatcher();
        $covers = [];
        foreach ($byGroup as $group => $tokens) {
            foreach ($matcher->match($values, self::tokenChoices($tokens), 'token', $prefix) as $m) {
                if ($m->isConfident()) {
                    $covers[$group][$m->value] = $counts[$m->value] ?? 0;
                }
            }
        }
        ksort($covers, SORT_STRING);
        $chosen = [];
        $covered = [];
        while (count($chosen) < 3) {
            $best = null;
            $bestGain = 0;
            foreach ($covers as $group => $hits) {
                $gain = array_sum(array_diff_key($hits, $covered));
                if (! in_array($group, $chosen, true) && $gain > $bestGain) {
                    $best = $group;
                    $bestGain = $gain;
                }
            }
            if ($best === null) {
                break;
            }
            $chosen[] = $best;
            $covered += $covers[$best];
        }
        sort($chosen);

        return $chosen;
    }

    /** @param array<string, array<string, mixed>> $tokens @return list<array<string, mixed>> */
    private static function tokenChoices(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $name => $t) {
            $out[] = ['ref' => (string) $name, 'label' => (string) $t['label'], 'type' => (string) $t['type'], 'value' => is_string($t['values']['root'] ?? null) ? $t['values']['root'] : null];
        }

        return $out;
    }

    /**
     * The ref most cells match confidently.
     *
     * @param list<ValueMatch>   $matches
     * @param array<string, int> $counts
     */
    private static function mostUsed(array $matches, array $counts): ?string
    {
        $by = [];
        foreach ($matches as $m) {
            if ($m->ref !== null && $m->isConfident()) {
                $by[$m->ref] = ($by[$m->ref] ?? 0) + ($counts[$m->value] ?? 0);
            }
        }
        if ($by === []) {
            return null;
        }
        // Most cells, then alphabetical.
        uksort($by, fn ($a, $b) => [$by[$b], $a] <=> [$by[$a], $b]);

        return (string) array_key_first($by);
    }

    /** ChoiceSet's choices with what the matcher needs: type and resolved value. @return list<array<string, mixed>> */
    private function matcherChoices(): array
    {
        $out = [];
        foreach ($this->choices as $ref => $choice) {
            if ($this->settings->isScheme()) {
                $out[] = ['ref' => $ref, 'label' => $choice['label'], 'type' => 'scheme', 'value' => null];
                continue;
            }
            $token = $this->manifest->token($ref);
            $out[] = ['ref' => $ref, 'label' => $choice['label'], 'type' => (string) ($token['type'] ?? ''), 'value' => is_string($token['values']['root'] ?? null) ? $token['values']['root'] : null];
        }

        return $out;
    }
}
