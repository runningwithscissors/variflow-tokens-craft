<?php

namespace BisonDigital\Variflow\Platform\Cp;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * Token detail (artboard 2): the alias chain, the value in each scheme with its contrast results,
 * value formats and source location. Usage is summarised by usage() from UsageQuery rows.
 *
 * The manifest gives the chain and values. The live token set, when its source is still on disk,
 * adds the line number, what each scheme override points at, and colour formats.
 *
 * Each CMS says how its templates output a token ($templateTag: EE `{exp:variflow:value
 * name="…"}`, Craft `{{ variflowValue('…') }}`). Usage rows group entries by a neutral
 * "group" (EE: the channel, Craft: the section).
 */
final class TokenDetail
{
    public const USAGE_PER_PAGE = 25;

    public function __construct(
        private readonly ManifestView $manifest,
        private readonly ?TokenSet $set,
        private readonly Variflow $core,
        private readonly ?\Closure $templateTag = null,
    ) {
    }

    /** @return array<string, mixed>|null null for an unknown name */
    public function of(string $name): ?array
    {
        $token = $this->manifest->token($name);
        if ($token === null) {
            return null;
        }
        $name = (string) $token['name'];
        $source = $this->set?->get($name);
        $deprecated = (bool) ($token['deprecated'] ?? false);
        $prefixParts = explode('.', $name);
        array_pop($prefixParts);
        $preview = Preview::of($token);

        return [
            'name' => $name,
            'label' => (string) ($token['label'] ?? $name),
            'tier' => (string) $token['tier'],
            'type' => (string) $token['type'],
            'status' => $deprecated ? 'deprecated' : 'active',
            'replacement' => $deprecated ? $this->manifest->replacementFor($name) : null,
            'deprecatedMessage' => is_string($token['deprecatedMessage'] ?? null) ? $token['deprecatedMessage'] : null,
            'description' => is_string($token['description'] ?? null) && $token['description'] !== '' ? $token['description'] : null,
            'group' => implode('.', $prefixParts),
            'origin' => (string) ($token['origin'] ?? 'site'),
            'line' => $source?->line,
            'cssVar' => 'var(' . $token['cssName'] . ')',
            'templateTag' => $this->templateTag === null ? '{exp:variflow:value name="' . $name . '"}' : (string) ($this->templateTag)($name),
            'preview' => $preview,
            'value' => $preview['caption'] ?? Preview::text($token['values']['root'] ?? null),
            'defaultScheme' => $this->manifest->defaultScheme(),
            'defaultSchemeLabel' => $this->schemeLabel($this->manifest->defaultScheme()),
            'chain' => $this->chain($token),
            'schemes' => $this->schemes($token),
            'contrast' => $this->contrast($name),
            'formats' => $this->formats($token),
        ];
    }

    /**
     * Upstream (what this aliases, back to the first non-alias), this token, and the tokens that
     * alias it directly.
     *
     * @return array{up: list<array<string, mixed>>, down: list<array<string, mixed>>}
     */
    private function chain(array $token): array
    {
        $up = [];
        $seen = [$token['name'] => true];
        $next = $token['aliasOf'] ?? null;
        while (is_string($next) && ! isset($seen[$next]) && ($t = $this->manifest->token($next)) !== null) {
            $seen[$t['name']] = true;
            array_unshift($up, $this->link($t));
            $next = $t['aliasOf'] ?? null;
        }
        $down = [];
        foreach ($this->manifest->tokens() as $t) {
            if (($t['aliasOf'] ?? null) === $token['name']) {
                $down[] = $this->link($t);
            }
        }

        return ['up' => $up, 'down' => $down];
    }

    /** @return array<string, mixed> */
    private function link(array $t): array
    {
        return ['name' => $t['name'], 'label' => $t['label'] ?? $t['name'], 'tier' => $t['tier'], 'value' => Preview::text($t['values']['root'] ?? null), 'preview' => Preview::of($t)];
    }

    /** @return list<array<string, mixed>> */
    private function schemes(array $token): array
    {
        $out = [];
        $default = $this->manifest->defaultScheme();
        foreach ($this->manifest->schemes() as $scheme => $info) {
            $value = $token['values']['schemes'][$scheme] ?? $token['values']['root'] ?? null;
            $overridden = in_array($token['name'], $info['overrides'] ?? [], true);
            $out[] = [
                'name' => $scheme,
                'label' => (string) ($info['label'] ?? ucfirst($scheme)),
                'isDefault' => $scheme === $default,
                'overridden' => $overridden,
                'ref' => $overridden ? $this->overrideRef($scheme, (string) $token['name']) : ($token['aliasOf'] ?? null),
                'value' => Preview::text($value),
                'preview' => Preview::of($token, $value),
                'surface' => Preview::css($this->manifest->schemeColours($scheme)['surface']),
            ];
        }

        return $out;
    }

    /** What a scheme override points at ("color.pine.300"), or its literal value. */
    private function overrideRef(string $scheme, string $token): ?string
    {
        $override = $this->set?->scheme($scheme)?->override($token);
        if ($override === null) {
            return null;
        }
        $aliases = DependencyGraph::aliasesIn($override->raw);
        if ($aliases !== []) {
            return $aliases[0];
        }

        return is_scalar($override->raw) ? (string) $override->raw : null;
    }

    /**
     * The manifest's contrast results that involve this token, as the pair's other side.
     *
     * @return list<array<string, mixed>>
     */
    private function contrast(string $name): array
    {
        $out = [];
        foreach ($this->manifest->contrast() as $result) {
            if (($result['fg'] ?? null) !== $name && ($result['bg'] ?? null) !== $name) {
                continue;
            }
            $asText = $result['fg'] === $name;
            $other = $asText ? $result['bg'] : $result['fg'];
            $out[] = [
                'scheme' => $result['scheme'] ?? null,
                'schemeLabel' => $this->schemeLabel($result['scheme'] ?? null),
                'role' => $asText ? 'fg' : 'bg',
                'other' => $other,
                'otherLabel' => $this->manifest->token((string) $other)['label'] ?? $other,
                'rule' => $result['rule'] ?? 'text',
                'need' => ($result['rule'] ?? 'text') === 'text' ? 4.5 : 3.0,
                'ratio' => isset($result['ratio']) ? (float) $result['ratio'] : null,
                'pass' => (bool) ($result['pass'] ?? false),
                // 1.3.0: the variant combination, for pairs a component's variants change.
                'variant' => is_string($result['variant'] ?? null) ? $result['variant'] : null,
            ];
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}> label => value, e.g. [HEX, #2f5d50] */
    private function formats(array $token): array
    {
        $root = $token['values']['root'] ?? null;
        if (is_array($token['motion'] ?? null)) {
            return $this->motionFormats($token, $token['motion']);
        }
        if ($token['type'] !== 'color' || $this->set === null) {
            return [['CSS', Preview::text($root)]];
        }
        try {
            $resolved = $this->core->resolve($this->set, (string) $token['name'], $this->manifest->defaultScheme());
        } catch (\Throwable) {
            $resolved = null;
        }
        $color = $resolved?->value;
        $rgba = $color instanceof Color ? ColorMath::toSrgba($color) : null;
        if ($rgba === null) {
            return [['CSS', Preview::text($root)]];
        }
        $srgb = ColorMath::fromSrgba($rgba);
        $rgb = array_map(fn ($v) => (int) round($v * 255), array_slice($srgb->components, 0, 3));
        $out = [
            ['HEX', $srgb->hex . ($srgb->alpha < 1 ? sprintf('%02x', (int) round($srgb->alpha * 255)) : '')],
            ['RGB', implode(' ', $rgb) . ($srgb->alpha < 1 ? ' / ' . round($srgb->alpha * 100) . '%' : '')],
        ];
        $lch = ColorMath::toOklch($color);
        if ($lch !== null) {
            $out[] = ['OKLCH', sprintf('%s %s %s', self::num($lch[0], 2), self::num($lch[1], 3), $lch[2] === null ? 'none' : self::num($lch[2], 1))];
        }
        if (is_string($root) && strcasecmp($root, $out[0][1]) !== 0) {
            $out[] = ['CSS', $root];
        }

        return $out;
    }

    /**
     * An easing (1.4.0): its four numbers, the spring and its settle time, and the CSS, with the
     * Bézier fallback and the settle-time property a spring compiles to. A transition: its parts.
     *
     * @param array<string, mixed> $motion the manifest's motion entry
     * @return list<array{0: string, 1: string}>
     */
    private function motionFormats(array $token, array $motion): array
    {
        $root = $token['values']['root'] ?? null;
        $css = is_scalar($root) ? (string) $root : '';
        $num = fn ($v) => self::num((float) $v, 4);
        if ($token['type'] === 'transition') {
            $out = [];
            if (isset($motion['durationMs'])) {
                $out[] = ['Duration', $num($motion['durationMs']) . 'ms'];
            }
            if (is_array($motion['easing'] ?? null)) {
                $out = [...$out, ...$this->easingFormats($motion['easing'], (string) $token['cssName'], is_string($motion['easingToken'] ?? null) ? $motion['easingToken'] : null)];
            }
            if (isset($motion['delayMs'])) {
                $out[] = ['Delay', $num($motion['delayMs']) . 'ms'];
            }
            $out[] = ['CSS', $css];

            return $out;
        }
        $out = $this->easingFormats($motion, (string) $token['cssName'], null);
        $out[] = ['CSS', $css];
        if (($motion['spring'] ?? null) !== null || str_starts_with($css, 'linear(')) {
            $b = array_map($num, $motion['bezier'] ?? []);
            $out[] = ['Fallback', 'cubic-bezier(' . implode(', ', $b) . ') in @supports not (transition-timing-function: linear(0, 1))'];
        }
        if (is_int($motion['settleMs'] ?? null)) {
            $out[] = ['Duration property', $token['cssName'] . '-duration: ' . $motion['settleMs'] . 'ms'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $easing
     * @return list<array{0: string, 1: string}>
     */
    private function easingFormats(array $easing, string $cssName, ?string $ref): array
    {
        $num = fn ($v) => self::num((float) $v, 4);
        $out = [];
        if ($ref !== null) {
            $out[] = ['Easing', $ref];
        }
        $b = $easing['bezier'] ?? null;
        if (is_array($b) && count($b) === 4) {
            $out[] = ['Bézier', sprintf('x1 %s · y1 %s · x2 %s · y2 %s', ...array_map($num, $b))];
        }
        $spring = $easing['spring'] ?? null;
        if (is_array($spring)) {
            if (($spring['kind'] ?? null) === 'physics') {
                $out[] = ['Spring', sprintf('stiffness %s · damping %s · mass %s', $num($spring['stiffness'] ?? 0), $num($spring['damping'] ?? 0), $num($spring['mass'] ?? 1))];
            } else {
                $d = $spring['duration'] ?? [];
                $out[] = ['Spring', sprintf('duration %s%s · bounce %s', $num($d['value'] ?? 0), (string) ($d['unit'] ?? 'ms'), $num($spring['bounce'] ?? 0))];
            }
            if (is_int($easing['settleMs'] ?? null)) {
                $out[] = ['Settles in', $easing['settleMs'] . 'ms'];
            }
        }

        return $out;
    }

    /**
     * Usage summary and one page of rows, aggregated per entry, field and location.
     *
     * @param list<array<string, mixed>> $rows from UsageQuery::rows()
     * @param array<string, mixed>       $query group (EE: channel, Craft: section), field, page (raw)
     * @return array<string, mixed>
     */
    public static function usage(array $rows, array $query = [], int $perPage = self::USAGE_PER_PAGE): array
    {
        $groups = [];
        $fields = [];
        $chips = [];
        $entries = [];
        foreach ($rows as $r) {
            $groups[$r['groupId']] = $r['group'];
            $fields[$r['fieldId']] = $r['field'];
            $chips[$r['field']] = ($chips[$r['field']] ?? 0) + 1;
            $entries[$r['entryId']] = true;
        }
        arsort($chips);
        asort($groups);
        asort($fields);

        $group = filter_var($query['group'] ?? null, FILTER_VALIDATE_INT);
        $field = filter_var($query['field'] ?? null, FILTER_VALIDATE_INT);
        $group = $group !== false && isset($groups[$group]) ? $group : null;
        $field = $field !== false && isset($fields[$field]) ? $field : null;

        $grouped = [];
        foreach ($rows as $r) {
            if (($group !== null && $r['groupId'] !== $group) || ($field !== null && $r['fieldId'] !== $field)) {
                continue;
            }
            $key = $r['entryId'] . '|' . $r['fieldId'] . '|' . $r['location'] . '|' . ($r['reference'] ?? '');
            if ($r['entryId'] === 0) {
                // Content outside entries (another add-on's): one row per item.
                $key .= '|' . ($r['source'] ?? '') . ':' . ($r['itemId'] ?? '');
            }
            if (! isset($grouped[$key])) {
                $grouped[$key] = $r + ['refs' => 0];
            }
            $grouped[$key]['refs']++;
        }
        $list = array_values($grouped);
        $pages = max(1, (int) ceil(count($list) / $perPage));
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);
        $page = $page === false || $page < 1 ? 1 : min($page, $pages);

        return [
            'refs' => count($rows),
            'entries' => count($entries),
            'fields' => count($fields),
            'groups' => count($groups),
            'chips' => $chips,
            'groupOptions' => $groups,
            'fieldOptions' => $fields,
            'group' => $group,
            'field' => $field,
            'matched' => count($list),
            'page' => $page,
            'pages' => $pages,
            'rows' => array_slice($list, ($page - 1) * $perPage, $perPage),
            'all' => $list,
        ];
    }

    private function schemeLabel(?string $scheme): ?string
    {
        return $scheme === null ? null : (string) ($this->manifest->scheme($scheme)['label'] ?? ucfirst($scheme));
    }

    private static function num(float $v, int $dp): string
    {
        $s = rtrim(rtrim(number_format($v, $dp, '.', ''), '0'), '.');

        return $s === '-0' ? '0' : $s;
    }
}
