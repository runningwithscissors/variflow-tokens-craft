<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * One Tokens picker's saved settings: a channel field (Fluid included), a Grid column (Grid in
 * Fluid included) or a Bloqs atom definition. Renames, swaps and remaps change what content
 * stores; this says how the picker's own settings follow:
 *
 *   - in token mode, every occurrence of the old name in `variflow_explicit` becomes the new one
 *     (order kept, no duplicate if the new name is listed already), and a `variflow_default`
 *     equal to it does too;
 *   - scheme-mode settings and the tier, type and group filters are never rewritten. A filter-only
 *     picker the old name passed and the new one doesn't is reported instead (lost()).
 */
final class PickerSetting
{
    public const FIELD = 'field';
    public const GRID = 'grid';
    public const BLOQS = 'bloqs';
    public const STORES = [self::FIELD, self::GRID, self::BLOQS];

    /** The keys a rewrite may change; everything else in the settings is left as it is. */
    public const KEYS = ['variflow_explicit', 'variflow_default'];

    /** @param array<string, mixed> $settings as stored */
    public function __construct(
        public readonly string $store,
        public readonly int $id,
        public readonly string $label,
        public readonly array $settings,
    ) {
    }

    /** Whether the explicit list or the default names $name (token mode only). */
    public function mentions(string $name): bool
    {
        return $this->renamed($name, $name . "\0") !== null;
    }

    /**
     * The settings with $from renamed to $to, or null when nothing changes (scheme mode, or no
     * explicit entry or default names $from).
     *
     * @return array<string, mixed>|null
     */
    public function renamed(string $from, string $to): ?array
    {
        if ($from === '' || $from === $to || str_starts_with($from, 'scheme:') || FieldSettings::fromArray($this->settings)->isScheme()) {
            return null;
        }
        $settings = $this->settings;
        $changed = false;
        $explicit = self::names($settings['variflow_explicit'] ?? []);
        if (in_array($from, $explicit, true)) {
            $out = [];
            foreach ($explicit as $name) {
                $name = $name === $from ? $to : $name;
                if (! in_array($name, $out, true)) {
                    $out[] = $name;
                }
            }
            $settings['variflow_explicit'] = $out;
            $changed = true;
        }
        if (trim((string) ($settings['variflow_default'] ?? '')) === $from) {
            $settings['variflow_default'] = $to;
            $changed = true;
        }

        return $changed ? $settings : null;
    }

    /**
     * Why this picker would stop offering the token once content stores $to instead of $from, or
     * null when it won't. Only a token-mode picker with no explicit list that filters by tier,
     * type or group can lose it: the old name passed the filter and the new one doesn't.
     *
     * @param array{name: string, tier: ?string, type: ?string} $from
     * @param array{name: string, tier: ?string, type: ?string} $to   null tier/type = unknown, passes
     */
    public function lost(array $from, array $to): ?string
    {
        $s = FieldSettings::fromArray($this->settings);
        if ($s->isScheme() || $s->explicit !== [] || ($s->tiers === [] && $s->types === [] && $s->groups === [])) {
            return null;
        }
        if (self::failing($s, $from) !== null) {
            return null;
        }
        $why = self::failing($s, $to);

        return $why === null ? null : sprintf('%s filters by %s; %s is outside it.', $this->label, $why, $to['name']);
    }

    /**
     * What a rewrite of $from to $to does to these pickers: the settings that change, and the
     * filter-only pickers that would stop offering the token.
     *
     * @param list<self> $pickers
     * @return array{changes: list<array{0: self, 1: array<string, mixed>}>, warnings: list<string>}
     */
    public static function plan(array $pickers, string $from, string $to, ?ManifestView $live): array
    {
        $changes = [];
        $warnings = [];
        if (str_starts_with($from, 'scheme:')) {
            return ['changes' => [], 'warnings' => []];
        }
        [$old, $new] = self::tokens($live, $from, $to);
        foreach ($pickers as $picker) {
            $settings = $picker->renamed($from, $to);
            if ($settings !== null) {
                $changes[] = [$picker, $settings];
            } elseif ($live !== null && ($warning = $picker->lost($old, $new)) !== null) {
                $warnings[] = $warning;
            }
        }

        return ['changes' => $changes, 'warnings' => $warnings];
    }

    /**
     * The tier and type the filters see for the old and the new name. Before a rename the new name
     * isn't live, so it takes the old token's; after one, the old name follows the live renames.
     * A name neither has (a remap of a reference that was already broken) is unknown: it passes
     * the tier and type filters, and only its name is checked against groups.
     *
     * @return array{0: array{name: string, tier: ?string, type: ?string}, 1: array{name: string, tier: ?string, type: ?string}}
     */
    public static function tokens(?ManifestView $live, string $from, string $to): array
    {
        $old = $live?->tokens()[$from] ?? $live?->token($from);
        $new = $live?->tokens()[$to] ?? $live?->token($to) ?? $old;
        $attrs = fn (string $name, ?array $t) => ['name' => $name, 'tier' => isset($t['tier']) ? (string) $t['tier'] : null, 'type' => isset($t['type']) ? (string) $t['type'] : null];

        return [$attrs($from, $old), $attrs($to, $new)];
    }

    /**
     * @param list<self> $pickers
     * @return array{field: int, grid: int, bloqs: int}
     */
    public static function counts(array $pickers): array
    {
        $out = array_fill_keys(self::STORES, 0);
        foreach ($pickers as $p) {
            $out[$p->store]++;
        }

        return $out;
    }

    /** "2 field settings, 1 Grid column, 4 Bloqs atoms" (the stores with any), or '' for none. */
    public static function phrase(array $counts): string
    {
        $words = [self::FIELD => ['field setting', 'field settings'], self::GRID => ['Grid column', 'Grid columns'], self::BLOQS => ['Bloqs atom', 'Bloqs atoms']];
        $parts = [];
        foreach ($words as $store => [$one, $many]) {
            $n = (int) ($counts[$store] ?? 0);
            if ($n > 0) {
                $parts[] = $n . ' ' . ($n === 1 ? $one : $many);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Whether $current still has $expect's explicit list and default (what a write expects to
     * find: the value before a rewrite, or what the rewrite wrote before an undo).
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $expect
     */
    public static function holds(array $current, array $expect): bool
    {
        return self::names($current['variflow_explicit'] ?? []) === self::names($expect['variflow_explicit'] ?? [])
            && trim((string) ($current['variflow_default'] ?? '')) === trim((string) ($expect['variflow_default'] ?? ''));
    }

    /**
     * $current with $new's explicit list and default; every other key stays as it is now.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $new
     * @return array<string, mixed>
     */
    public static function merged(array $current, array $new): array
    {
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $new)) {
                $current[$key] = $new[$key];
            } else {
                unset($current[$key]);
            }
        }

        return $current;
    }

    /** @return list<string> an explicit list, as FieldSettings reads it */
    private static function names(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value) ?: [];
        }

        return array_values(array_filter(array_map(fn ($v) => trim((string) $v), is_array($value) ? $value : []), fn ($v) => $v !== ''));
    }

    /** The first filter $token fails, as "group color.brand", "type color" or "tier semantic". */
    private static function failing(FieldSettings $s, array $token): ?string
    {
        if ($s->groups !== []) {
            $in = false;
            foreach ($s->groups as $group) {
                if ($token['name'] === $group || str_starts_with($token['name'], rtrim($group, '.') . '.')) {
                    $in = true;
                    break;
                }
            }
            if (! $in) {
                return (count($s->groups) === 1 ? 'group ' : 'groups ') . implode(', ', $s->groups);
            }
        }
        if ($s->types !== [] && $token['type'] !== null && ! in_array($token['type'], $s->types, true)) {
            return (count($s->types) === 1 ? 'type ' : 'types ') . implode(', ', $s->types);
        }
        if ($s->tiers !== [] && $token['tier'] !== null && ! in_array($token['tier'], $s->tiers, true)) {
            return (count($s->tiers) === 1 ? 'tier ' : 'tiers ') . implode(', ', $s->tiers);
        }

        return null;
    }
}
