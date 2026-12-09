<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Diff;

use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Token;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Usage\RemovedInUse;
use BisonDigital\Variflow\Core\Usage\UsageProvider;
use BisonDigital\Variflow\Core\Variant\VariantScope;

/**
 * Compares two token sets. Values are compared in their serialised, resolved form, so a change
 * of notation that doesn't change the CSS value isn't reported.
 */
final class Differ
{
    public function __construct(
        private readonly Resolver $resolver = new Resolver(),
        private readonly ValueSerializer $serializer = new ValueSerializer(),
    ) {
    }

    public function diff(TokenSet $from, TokenSet $to, ?UsageProvider $usage = null): Diff
    {
        $counts = $usage?->directCounts() ?? [];
        $fromGraph = DependencyGraph::build($from);
        $toGraph = DependencyGraph::build($to);
        $impact = function (string $name, TokenSet $set, DependencyGraph $graph) use ($usage, $counts): array {
            // Variant overrides refer to tokens too (1.3.0); a set without variants has no extra graphs.
            $all = $graph->dependentsOf($name, true);
            foreach (VariantScope::graphs($set) as $g) {
                $all = [...$all, ...$g->dependentsOf($name, true)];
            }
            $dependents = array_values(array_filter(array_unique($all), fn ($n) => $set->has($n)));
            sort($dependents);
            $direct = (int) ($counts[$name] ?? 0);
            $total = $direct;
            foreach ($dependents as $dependent) {
                $total += (int) ($counts[$dependent] ?? 0);
            }

            return [
                'directRefs' => $usage === null ? null : $direct,
                'dependentTokens' => count($dependents),
                'totalRefs' => $usage === null ? null : $total,
            ];
        };

        $entries = [];
        $handled = [];

        // Renames declared in the new set: the old name existed, the new one now does.
        foreach ($to->renames as $old => $rename) {
            if ($from->has($old) && ! $to->has($old) && $to->has($rename->to)) {
                $entries[] = new DiffEntry(DiffKind::Renamed, $old, $rename->to, [], $impact($old, $from, $fromGraph));
                $handled['from'][$old] = true;
                $handled['to'][$rename->to] = true;
            }
        }

        $removed = [];
        foreach ($from->tokens as $name => $token) {
            if (! $to->has($name) && ! isset($handled['from'][$name])) {
                $removed[] = $name;
                $entries[] = new DiffEntry(DiffKind::Removed, $name, null, [], $impact($name, $from, $fromGraph));
            }
        }
        $added = [];
        foreach ($to->tokens as $name => $token) {
            if (! $from->has($name) && ! isset($handled['to'][$name])) {
                $added[] = $name;
                $entries[] = new DiffEntry(DiffKind::Added, $name, null, [], $impact($name, $to, $toGraph));
            }
        }

        $schemeNames = array_values(array_unique([...array_keys($from->schemes), ...array_keys($to->schemes)]));
        sort($schemeNames);

        foreach ($from->tokens as $name => $before) {
            $after = $to->get($name);
            if ($after === null) {
                continue;
            }
            $changes = $this->changes($from, $to, $before, $after, $schemeNames);
            if ($changes !== []) {
                $entries[] = new DiffEntry(DiffKind::Changed, $name, null, $changes, $impact($name, $from, $fromGraph));
            }
            $beforeTarget = $this->aliasTarget($before);
            $afterTarget = $this->aliasTarget($after);
            if ($beforeTarget !== null && $afterTarget !== null && $beforeTarget !== $afterTarget) {
                $entries[] = new DiffEntry(DiffKind::AliasTarget, $name, null, ['target' => ['before' => $beforeTarget, 'after' => $afterTarget]], $impact($name, $from, $fromGraph));
            }
            if (! $before->isDeprecated() && $after->isDeprecated()) {
                $entries[] = new DiffEntry(DiffKind::Deprecated, $name, null, ['message' => is_string($after->deprecated) ? $after->deprecated : null], $impact($name, $from, $fromGraph));
            } elseif ($before->isDeprecated() && ! $after->isDeprecated()) {
                $entries[] = new DiffEntry(DiffKind::Undeprecated, $name, null, [], $impact($name, $from, $fromGraph));
            }
        }

        array_push($entries, ...$this->schemeEntries($from, $to));
        array_push($entries, ...$this->variantEntries($from, $to, $usage === null ? null : $counts));

        return new Diff(
            $entries,
            $this->probableRenames($from, $to, $removed, $added, $schemeNames),
            $usage === null ? [] : RemovedInUse::find($to, $usage),
            $usage !== null,
        );
    }

    /**
     * @param list<string> $schemeNames
     * @return array<string, mixed>
     */
    private function changes(TokenSet $from, TokenSet $to, Token $before, Token $after, array $schemeNames): array
    {
        $changes = [];
        $typeBefore = $this->resolver->typeOf($from, $before->name)?->value;
        $typeAfter = $this->resolver->typeOf($to, $after->name)?->value;
        if ($typeBefore !== $typeAfter) {
            $changes['type'] = ['before' => $typeBefore, 'after' => $typeAfter];
        }
        if ($before->tier !== $after->tier) {
            $changes['tier'] = ['before' => $before->tier->value, 'after' => $after->tier->value];
        }
        $deriveBefore = $before->derive?->toArray();
        $deriveAfter = $after->derive?->toArray();
        if ($deriveBefore !== $deriveAfter) {
            $changes['derive'] = ['before' => $deriveBefore, 'after' => $deriveAfter];
        }

        $values = [];
        $base = [$this->value($from, $before->name, null), $this->value($to, $after->name, null)];
        if ($base[0] !== $base[1]) {
            $values['base'] = ['before' => $base[0], 'after' => $base[1]];
        }
        foreach ($schemeNames as $scheme) {
            $pair = [
                $from->scheme($scheme) === null ? null : $this->value($from, $before->name, $scheme),
                $to->scheme($scheme) === null ? null : $this->value($to, $after->name, $scheme),
            ];
            if ($pair[0] !== $pair[1] && $from->scheme($scheme) !== null && $to->scheme($scheme) !== null) {
                $values['schemes'][$scheme] = ['before' => $pair[0], 'after' => $pair[1]];
            }
        }
        if ($values !== []) {
            $changes['values'] = $values;
        }

        return $changes;
    }

    /** @return list<DiffEntry> */
    private function schemeEntries(TokenSet $from, TokenSet $to): array
    {
        $entries = [];
        foreach ($to->schemes as $name => $scheme) {
            if ($from->scheme($name) === null) {
                $entries[] = new DiffEntry(DiffKind::SchemeAdded, $name, null, ['overrides' => count($scheme->overrides)]);
            }
        }
        foreach ($from->schemes as $name => $before) {
            $after = $to->scheme($name);
            if ($after === null) {
                $entries[] = new DiffEntry(DiffKind::SchemeRemoved, $name);
                continue;
            }
            $changes = [];
            foreach ($after->overrides as $token => $override) {
                $old = $before->override($token);
                if ($old === null) {
                    $changes['added'][$token] = self::raw($override->raw);
                } elseif (self::raw($old->raw) !== self::raw($override->raw)) {
                    $changes['changed'][$token] = ['before' => self::raw($old->raw), 'after' => self::raw($override->raw)];
                }
            }
            foreach ($before->overrides as $token => $override) {
                if ($after->override($token) === null) {
                    $changes['removed'][$token] = self::raw($override->raw);
                }
            }
            if ($before->label !== $after->label) {
                $changes['label'] = ['before' => $before->label, 'after' => $after->label];
            }
            foreach (['added', 'changed', 'removed'] as $key) {
                if (isset($changes[$key])) {
                    ksort($changes[$key], SORT_STRING);
                }
            }
            if ($changes !== []) {
                $entries[] = new DiffEntry(DiffKind::SchemeChanged, $name, null, $changes);
            }
        }

        return $entries;
    }

    /**
     * Component variants added or removed, named by reference ("button:outline"). A removed group
     * removes each of its variants. A removed variant that content still uses is also on the
     * blocking list; listing it here keeps the summary from reading "no changes" when it isn't.
     *
     * @param array<string, int>|null $counts direct usage counts, null when usage isn't known
     * @return list<DiffEntry>
     */
    private function variantEntries(TokenSet $from, TokenSet $to, ?array $counts): array
    {
        $impact = function (string $ref) use ($counts): array {
            $n = $counts === null ? null : (int) ($counts[$ref] ?? 0);

            return ['directRefs' => $n, 'dependentTokens' => 0, 'totalRefs' => $n];
        };
        $entries = [];
        foreach ($from->variantGroups as $group) {
            foreach ($group->variants as $name => $variant) {
                $ref = $group->ref((string) $name);
                if ($to->variant($ref) === null) {
                    $entries[] = new DiffEntry(DiffKind::VariantRemoved, $ref, null, ['group' => $group->group], $impact($ref));
                }
            }
        }
        foreach ($to->variantGroups as $group) {
            foreach ($group->variants as $name => $variant) {
                $ref = $group->ref((string) $name);
                if ($from->variant($ref) === null) {
                    $entries[] = new DiffEntry(DiffKind::VariantAdded, $ref, null, ['group' => $group->group], $impact($ref));
                }
            }
        }

        return $entries;
    }

    /**
     * Removed/added pairs with the same type, identical resolved values everywhere and the same
     * description. A suggestion only.
     *
     * @param list<string> $removed
     * @param list<string> $added
     * @param list<string> $schemeNames
     * @return list<array{from: string, to: string}>
     */
    private function probableRenames(TokenSet $from, TokenSet $to, array $removed, array $added, array $schemeNames): array
    {
        $out = [];
        $claimed = [];
        foreach ($removed as $old) {
            foreach ($added as $new) {
                if (isset($claimed[$new])) {
                    continue;
                }
                if ($this->resolver->typeOf($from, $old) !== $this->resolver->typeOf($to, $new)
                    || $from->get($old)?->description !== $to->get($new)?->description) {
                    continue;
                }
                $same = $this->value($from, $old, null) !== null && $this->value($from, $old, null) === $this->value($to, $new, null);
                foreach ($schemeNames as $scheme) {
                    $same = $same && ($from->scheme($scheme) === null || $to->scheme($scheme) === null
                        || $this->value($from, $old, $scheme) === $this->value($to, $new, $scheme));
                }
                if ($same) {
                    $out[] = ['from' => $old, 'to' => $new];
                    $claimed[$new] = true;
                    break;
                }
            }
        }

        return $out;
    }

    private function aliasTarget(Token $token): ?string
    {
        return $token->value instanceof Alias && $token->derive === null ? $token->value->target : null;
    }

    /** @return string|array<string, string>|null */
    private function value(TokenSet $set, string $name, ?string $scheme): string|array|null
    {
        $resolved = $this->resolver->resolve($set, Reference::token($name), $scheme);

        return $resolved->resolved && $resolved->value !== null ? $this->serializer->serialize($resolved->value) : null;
    }

    private static function raw(mixed $raw): mixed
    {
        return json_decode((string) json_encode($raw), true);
    }
}
