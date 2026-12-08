<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;


/**
 * Tiers from how the export is organised and how each token's value behaves, in priority order:
 *
 *  1. a collection, set or group named like a tier ("Primitives", "core", "semantic", "components");
 *  2. a derive rule inference adds: semantic, as Variflow treats any derived colour;
 *  3. a component-like path ("button.…", "color.card.…") whose tokens refer to semantic ones:
 *     component. Every component token is also a reference, so this comes before rule 5;
 *  4. a plain value that's the same in every mode: primitive;
 *  5. a reference, or a value that differs between modes: semantic.
 *
 * A tier the export already set is never replaced. The tier goes on the highest group whose
 * tokens all agree, and on single tokens otherwise.
 */
final class TierInference
{
    public const WORDS = [
        'primitive' => 'primitive', 'primitives' => 'primitive', 'base' => 'primitive', 'core' => 'primitive', 'palette' => 'primitive', 'palettes' => 'primitive',
        'semantic' => 'semantic', 'semantics' => 'semantic', 'alias' => 'semantic', 'aliases' => 'semantic', 'theme' => 'semantic', 'themes' => 'semantic', 'system' => 'semantic',
        'component' => 'component', 'components' => 'component',
    ];
    public const COMPONENTS = [
        'button', 'buttons', 'btn', 'card', 'cards', 'input', 'inputs', 'field', 'form', 'nav', 'navbar', 'navigation', 'menu', 'modal', 'dialog',
        'badge', 'chip', 'tag', 'tab', 'tabs', 'tooltip', 'toast', 'alert', 'banner', 'header', 'footer', 'sidebar', 'select', 'checkbox', 'radio',
        'switch', 'toggle', 'avatar', 'table', 'breadcrumb', 'pagination', 'progress', 'slider', 'accordion', 'dropdown', 'popover', 'hero', 'link-button',
    ];
    /** A first segment that names a type, so the component word can be second: "color.button.background". */
    private const TYPE_WORDS = ['color', 'colors', 'colour', 'colours', 'space', 'spacing', 'size', 'sizing', 'radius', 'radii', 'font', 'typography', 'shadow', 'elevation', 'dimension', 'opacity', 'border'];

    public const REASONS = [
        'collection' => 'named like a tier',
        'group' => 'in a group named like a tier',
        'derived' => 'derived from another colour',
        'component' => 'a component token that refers to semantic tokens',
        'literal' => 'the same plain value in every mode',
        'reference' => 'a reference to another token',
        'differs' => 'a value that differs between modes',
    ];

    /**
     * @param array<string, string> $derived token => the colour its accepted derive rule comes from
     * @return array{proposals: list<Proposal>, notInferred: list<array{kind: string, target: string, reason: string}>, perToken: array<string, array{tier: string, code: string}>}
     */
    public function run(Draft $draft, array $derived = []): array
    {
        $names = $draft->names();
        $existing = [];
        $prelim = [];
        foreach ($names as $name) {
            $tier = $draft->meta($name, 'tier');
            if (is_string($tier)) {
                $existing[$name] = $tier;
                continue;
            }
            $prelim[$name] = $this->basic($draft, $name, $derived);
        }

        // Component: a component-like path whose references are all to semantic (or component) tokens.
        $tiers = $prelim;
        foreach ($prelim as $name => $t) {
            if (in_array($t['code'], ['collection', 'group', 'derived'], true) || ! self::componentPath($name)) {
                continue;
            }
            $targets = $this->aliasTargets($draft, $name);
            if ($targets === []) {
                continue;
            }
            $ok = true;
            foreach ($targets as $target) {
                $tt = $existing[$target] ?? ($prelim[$target]['tier'] ?? null);
                $ok = $ok && in_array($tt, ['semantic', 'component'], true);
            }
            if ($ok) {
                $tiers[$name] = ['tier' => 'component', 'code' => 'component', 'reason' => sprintf('A %s token that refers to semantic tokens (%s).', self::componentWord($name), implode(', ', array_slice($targets, 0, 2)))];
            }
        }

        // The highest groups whose tokens all agree get the tier; the rest get it one by one.
        $groups = [];
        foreach ($names as $name) {
            $segments = explode('.', $name);
            for ($i = 1; $i < count($segments); $i++) {
                $groups[implode('.', array_slice($segments, 0, $i))][] = $name;
            }
        }
        uksort($groups, fn ($a, $b) => substr_count($a, '.') <=> substr_count($b, '.') ?: 0);
        $covered = [];
        $proposals = [];
        foreach ($groups as $group => $members) {
            if (count($members) < 2 || isset($covered[$members[0]])) {
                continue;
            }
            $tier = null;
            foreach ($members as $m) {
                if (! isset($tiers[$m]) || ($tier !== null && $tiers[$m]['tier'] !== $tier)) {
                    $tier = false;
                    break;
                }
                $tier = $tiers[$m]['tier'];
            }
            if (! is_string($tier) || $draft->set->has($group)) {
                continue;
            }
            $codes = [];
            foreach ($members as $m) {
                $covered[$m] = true;
                $codes[$tiers[$m]['code']][] = $m;
            }
            $proposals[] = new Proposal(InferenceOptions::TIER, $group, $tier, $this->groupReason($tiers, $members, $codes), [
                'scope' => 'group',
                'tokens' => count($members),
                'reasons' => array_map('count', $codes),
            ]);
        }
        foreach ($names as $name) {
            if (isset($tiers[$name]) && ! isset($covered[$name])) {
                $proposals[] = new Proposal(InferenceOptions::TIER, $name, $tiers[$name]['tier'], $tiers[$name]['reason'], [
                    'scope' => 'token',
                    'tokens' => 1,
                    'reasons' => [$tiers[$name]['code'] => 1],
                ]);
            }
        }
        $order = array_flip($names);
        $first = function (Proposal $p) use ($order, $names): int {
            if (isset($order[$p->target])) {
                return $order[$p->target];
            }
            foreach ($names as $i => $n) {
                if (str_starts_with($n, $p->target . '.')) {
                    return $i;
                }
            }

            return PHP_INT_MAX;
        };
        usort($proposals, fn (Proposal $a, Proposal $b) => $first($a) <=> $first($b));

        return [
            'proposals' => $proposals,
            'notInferred' => [],
            'perToken' => array_map(fn ($t) => ['tier' => $t['tier'], 'code' => $t['code']], $tiers),
        ];
    }

    /** @return array{tier: string, code: string, reason: string} */
    private function basic(Draft $draft, string $name, array $derived): array
    {
        $named = $this->named($draft, $name);
        if ($named !== null) {
            return $named;
        }
        if (isset($derived[$name])) {
            return ['tier' => 'semantic', 'code' => 'derived', 'reason' => sprintf('Derived from %s.', $derived[$name])];
        }
        $refs = $draft->referenceIn($name);
        if ($refs !== 'none') {
            return ['tier' => 'semantic', 'code' => 'reference', 'reason' => 'A reference to another token.'];
        }
        if ($draft->sameEverywhere($name)) {
            return ['tier' => 'primitive', 'code' => 'literal', 'reason' => count($draft->schemes) > 1 ? 'The same plain value in every mode.' : 'A plain value.'];
        }

        return ['tier' => 'semantic', 'code' => 'differs', 'reason' => 'A value that differs between modes.'];
    }

    /** Rule 1: the export's collection, set or a group in the token's path is named like a tier. */
    private function named(Draft $draft, string $name): ?array
    {
        $found = [];
        foreach ($draft->layers[$name] ?? [] as [$what, $piece]) {
            $tier = self::WORDS[strtolower(trim($piece))] ?? null;
            if ($tier !== null) {
                $found[$tier] ??= ['tier' => $tier, 'code' => 'collection', 'reason' => sprintf('In the %s named %s.', $what, $piece)];
            }
        }
        if ($found === []) {
            $segments = explode('.', $name);
            array_pop($segments);
            foreach ($segments as $segment) {
                $tier = self::WORDS[strtolower($segment)] ?? null;
                if ($tier !== null) {
                    $found[$tier] ??= ['tier' => $tier, 'code' => 'group', 'reason' => sprintf('In the group named %s.', $segment)];
                }
            }
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    public static function componentPath(string $name): bool
    {
        return self::componentWord($name) !== null;
    }

    private static function componentWord(string $name): ?string
    {
        $segments = array_map('strtolower', explode('.', $name));
        if (count($segments) < 2) {
            return null;
        }
        if (in_array($segments[0], self::COMPONENTS, true)) {
            return $segments[0];
        }
        if (count($segments) > 2 && in_array($segments[0], self::TYPE_WORDS, true) && in_array($segments[1], self::COMPONENTS, true)) {
            return $segments[1];
        }

        return null;
    }

    /** @return list<string> the tokens a token's value refers to as a whole, in any scheme */
    private function aliasTargets(Draft $draft, string $name): array
    {
        $out = [];
        foreach ($draft->schemes as $scheme) {
            $raw = $draft->raw($name, $scheme);
            if (! Draft::isReference($raw)) {
                return [];
            }
            $target = (string) \BisonDigital\Variflow\Core\Model\Reference::aliasTarget($raw);
            $out[$target] = true;
        }

        return array_keys($out);
    }

    /**
     * @param array<string, array{tier: string, code: string, reason: string}> $tiers
     * @param list<string> $members
     * @param array<string, list<string>> $codes
     */
    private function groupReason(array $tiers, array $members, array $codes): string
    {
        if (count($codes) === 1) {
            $code = (string) array_key_first($codes);
            if (in_array($code, ['collection', 'group'], true)) {
                return sprintf('%d tokens. %s', count($members), $tiers[$members[0]]['reason']);
            }

            return sprintf('%d tokens, each %s.', count($members), self::REASONS[$code]);
        }
        $parts = [];
        foreach ($codes as $code => $list) {
            $parts[] = sprintf('%s (%d)', self::REASONS[$code], count($list));
        }

        return sprintf('%d tokens: %s.', count($members), implode(', ', $parts));
    }
}
