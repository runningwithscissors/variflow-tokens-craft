<?php

namespace BisonDigital\Variflow\Platform\Cp;

use BisonDigital\Variflow\Platform\Changes\PendingIndex;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * The token browser (artboard 1): the live manifest filtered by tier, type, status, group and a
 * search, one page at a time, with usage counts from the usage index.
 *
 * Entry refs are direct picks (variflow_usage). The line under them is indirect use from the
 * manifest: tokens that depend on this one, so a primitive with 0 picks isn't mistaken for dead
 * (canvas note a4).
 *
 * Component variants (1.3.0): when the listed tokens include a group with variants, a strip names
 * each variant (with how often content picks it); choosing one shows that group's tokens with the
 * variant's values.
 */
final class TokenBrowser
{
    public const PER_PAGE = 50;
    public const TIERS = ['primitive', 'semantic', 'component'];
    public const STATUSES = ['active', 'deprecated', 'pending'];

    /**
     * @param array<string, int> $directCounts reference => direct uses
     */
    public function __construct(
        private readonly ManifestView $manifest,
        private readonly array $directCounts,
        // Open renames and deprecations (Phase 5b): "Pending rename → … · waiting for file".
        private readonly PendingIndex $pending = new PendingIndex([]),
    ) {
    }

    /**
     * @param array<string, mixed> $query raw query values: tier, type, status, group, q, page
     * @return array<string, mixed>
     */
    public function page(array $query): array
    {
        $tokens = $this->manifest->tokens();
        $types = [];
        $groups = [];
        $tiers = array_fill_keys(self::TIERS, 0);
        foreach ($tokens as $name => $token) {
            $types[(string) $token['type']] = ($types[(string) $token['type']] ?? 0) + 1;
            $groups[self::group($name)] = true;
            if (isset($tiers[$token['tier']])) {
                $tiers[$token['tier']]++;
            }
        }
        ksort($groups);

        $filters = $this->filters($query, array_keys($types), array_keys($groups));
        $matches = array_values(array_filter($tokens, fn (array $t) => $this->matches($t, $filters)));
        $variants = $this->variantStrip($matches, $filters['variant']);
        $pages = max(1, (int) ceil(count($matches) / self::PER_PAGE));
        $page = min($filters['page'], $pages);
        $slice = array_slice($matches, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return [
            'filters' => ['page' => $page] + $filters,
            'total' => count($tokens),
            'matched' => count($matches),
            'page' => $page,
            'pages' => $pages,
            'tiers' => $tiers,
            'types' => $types,
            'groups' => array_keys($groups),
            'variants' => $variants,
            'rows' => array_map(fn (array $t) => $this->row($t, $filters['variant']), $slice),
        ];
    }

    /**
     * The variant groups whose tokens are among $matches, each with its variants: label, the
     * reference, direct uses, and whether it's the one being shown.
     *
     * @param list<array<string, mixed>> $matches
     * @return list<array<string, mixed>>
     */
    private function variantStrip(array $matches, string $active): array
    {
        $names = array_flip(array_map(fn ($t) => (string) $t['name'], $matches));
        $out = [];
        foreach ($this->manifest->variantGroups() as $path => $group) {
            $shown = false;
            foreach (array_keys($names) as $name) {
                if (str_starts_with((string) $name, $path . '.')) {
                    $shown = true;
                    break;
                }
            }
            if (! $shown) {
                continue;
            }
            $variants = [];
            foreach ($group['variants'] as $v) {
                $variants[] = [
                    'ref' => (string) $v['ref'],
                    'label' => (string) $v['label'],
                    'default' => (bool) $v['default'],
                    'used' => $this->directCounts[(string) $v['ref']] ?? 0,
                    'active' => $active === $v['ref'] || ($v['default'] && ! str_starts_with($active, $group['key'] . ':')),
                    'changes' => count((array) $v['overrides']),
                ];
            }
            $out[] = ['group' => (string) $path, 'key' => (string) $group['key'], 'label' => (string) $group['label'], 'tokens' => count((array) $group['tokens']), 'variants' => $variants];
        }

        return $out;
    }

    /**
     * @param string $variant a variant reference to show the token as, when it's one of the tokens
     *        that variant's group changes (1.3.0)
     * @return array<string, mixed>
     */
    public function row(array $token, string $variant = ''): array
    {
        $name = (string) $token['name'];
        $shownAs = null;
        if ($variant !== '' && ($found = $this->manifest->variant($variant)) !== null && ! $found[1]['default']
            && is_array($found[1]['values'][$name] ?? null)) {
            $token['values'] = ['base' => $token['values']['base'] ?? null] + $found[1]['values'][$name];
            $shownAs = ['ref' => $variant, 'label' => (string) $found[1]['label'], 'overridden' => in_array($name, (array) $found[1]['overrides'], true)];
        }
        $root = $token['values']['root'] ?? null;
        $varies = 0;
        foreach ($token['values']['schemes'] ?? [] as $value) {
            if ($value !== $root) {
                $varies++;
            }
        }
        // Content saved before a rename still stores the old name; it uses this token too.
        $direct = $this->directCounts[$name] ?? 0;
        foreach ($this->manifest->renamedFrom($name) as $old) {
            $direct += $this->directCounts[$old] ?? 0;
        }
        $dependents = (int) ($token['dependents'] ?? 0);
        $deprecated = (bool) ($token['deprecated'] ?? false);
        $preview = Preview::of($token);

        return [
            'name' => $name,
            'label' => (string) ($token['label'] ?? $name),
            'tier' => (string) $token['tier'],
            'type' => (string) $token['type'],
            // An easing or transition reads as its caption: "Spring · settles in 983ms", "150ms · Enter · 0ms".
            'value' => $preview['caption'] ?? Preview::text($root),
            'varies' => $varies,
            'alias' => $token['aliasOf'] ?? null,
            'direct' => $direct,
            'dependents' => $dependents,
            'via' => self::via($direct, $dependents),
            'status' => $deprecated ? 'deprecated' : 'active',
            'replacement' => $deprecated ? $this->manifest->replacementFor($name) : null,
            'deprecatedMessage' => $deprecated && is_string($token['deprecatedMessage'] ?? null) ? $token['deprecatedMessage'] : null,
            'preview' => $preview,
            'pending' => ($item = $this->pending->of($name)) === null ? null : ['id' => $item->id, 'kind' => $item->kind, 'to' => $item->toRef, 'status' => $item->status],
            'variant' => $shownAs,
        ];
    }

    /** The token's top-level group ("color" for color.action.primary). */
    public static function group(string $name): string
    {
        return explode('.', $name, 2)[0];
    }

    /** The line under Entry refs: "direct", "via 3 tokens", "+ via 2 tokens", or "compiled CSS only". */
    public static function via(int $direct, int $dependents): string
    {
        if ($dependents === 0) {
            return $direct > 0 ? 'direct' : 'compiled CSS only';
        }
        $via = sprintf('via %d token%s', $dependents, $dependents === 1 ? '' : 's');

        return $direct > 0 ? '+ ' . $via : $via;
    }

    /**
     * Unknown values fall back to "any", so a stale or hand-edited link still shows something.
     *
     * @param list<string> $types
     * @param list<string> $groups
     * @return array{tier: string, type: string, status: string, group: string, q: string, page: int, variant: string}
     */
    private function filters(array $query, array $types, array $groups): array
    {
        $variant = trim((string) ($query['variant'] ?? ''));
        $variant = $variant !== '' && $this->manifest->variant($variant) !== null ? $variant : '';

        $pick = fn (string $key, array $allowed) => in_array($query[$key] ?? '', $allowed, true) ? (string) $query[$key] : '';
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);

        return [
            'tier' => $pick('tier', self::TIERS),
            'type' => $pick('type', $types),
            'status' => $pick('status', self::STATUSES),
            'group' => $pick('group', $groups),
            'q' => mb_substr(trim((string) ($query['q'] ?? '')), 0, 100),
            'page' => $page === false || $page < 1 ? 1 : $page,
            'variant' => $variant,
        ];
    }

    /** @param array<string, mixed> $f */
    private function matches(array $token, array $f): bool
    {
        if ($f['tier'] !== '' && $token['tier'] !== $f['tier']) {
            return false;
        }
        if ($f['type'] !== '' && $token['type'] !== $f['type']) {
            return false;
        }
        if ($f['status'] === 'pending') {
            if (! $this->pending->has((string) $token['name'])) {
                return false;
            }
        } elseif ($f['status'] !== '' && (($token['deprecated'] ?? false) ? 'deprecated' : 'active') !== $f['status']) {
            return false;
        }
        if ($f['group'] !== '' && self::group((string) $token['name']) !== $f['group']) {
            return false;
        }
        if ($f['q'] !== '') {
            $haystack = mb_strtolower($token['name'] . ' ' . ($token['label'] ?? '') . ' ' . Preview::text($token['values']['root'] ?? null));
            foreach (preg_split('/\s+/', mb_strtolower($f['q'])) as $word) {
                if ($word !== '' && ! str_contains($haystack, $word)) {
                    return false;
                }
            }
        }

        return true;
    }
}
