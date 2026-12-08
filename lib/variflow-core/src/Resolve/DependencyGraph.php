<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Resolve;

use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;

/**
 * Who refers to whom. Edges come from aliases (nested ones in composites included) and from
 * renames (old name → new name). Built for the base set, or for one scheme, where an
 * override replaces the token's own edges.
 */
final class DependencyGraph
{
    /** @var array<string, list<string>> node => names it refers to (sorted, unique) */
    private array $edges = [];

    /** @var array<string, list<string>> name => nodes that refer to it */
    private array $reverse = [];

    private function __construct()
    {
    }

    public static function build(TokenSet $set, ?string $scheme = null): self
    {
        return self::withOverrides($set, $scheme === null ? [] : ($set->scheme($scheme)?->overrides ?? []));
    }

    /**
     * The graph with a set of overrides applied: a scheme's, a variant's (1.3.0), or both merged.
     *
     * @param array<string, \BisonDigital\Variflow\Core\Model\SchemeOverride> $overrides token => override
     */
    public static function withOverrides(TokenSet $set, array $overrides): self
    {
        $graph = new self();

        foreach ($set->tokens as $name => $token) {
            // An override replaces the token's value and derivation in that scheme.
            $refs = isset($overrides[$name]) ? self::aliasesIn($overrides[$name]->raw) : $token->allReferences();
            $graph->addNode($name, $refs);
        }
        foreach ($set->renames as $from => $rename) {
            if (! $set->has($from)) {
                $graph->addNode($from, [$rename->to]);
            }
        }

        return $graph;
    }

    /**
     * Every alias target inside a raw (decoded JSON) value.
     *
     * @return list<string>
     */
    public static function aliasesIn(mixed $raw): array
    {
        if (is_string($raw)) {
            $target = Reference::aliasTarget($raw);

            return $target === null ? [] : [$target];
        }
        if ($raw instanceof \stdClass) {
            $raw = get_object_vars($raw);
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            array_push($out, ...self::aliasesIn($v));
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public function nodes(): array
    {
        return array_keys($this->edges);
    }

    /** @return list<string> */
    public function dependenciesOf(string $name, bool $transitive = false): array
    {
        return $transitive ? $this->walk($name, $this->edges) : ($this->edges[$name] ?? []);
    }

    /** @return list<string> */
    public function dependentsOf(string $name, bool $transitive = false): array
    {
        return $transitive ? $this->walk($name, $this->reverse) : ($this->reverse[$name] ?? []);
    }

    /**
     * Nodes with dependencies before dependents. Cycle members are included once, in a
     * stable order.
     *
     * @return list<string>
     */
    public function topologicalOrder(): array
    {
        $order = [];
        $state = [];
        $nodes = $this->nodes();
        sort($nodes);
        foreach ($nodes as $node) {
            $this->visit($node, $state, $order);
        }

        return $order;
    }

    /**
     * Each cycle once, as a name path. A path starts at its alphabetically smallest member and
     * follows edges in order; the closing edge back to the start is implied.
     *
     * @return list<list<string>>
     */
    public function cycles(): array
    {
        $cycles = [];
        foreach ($this->stronglyConnected() as $component) {
            $members = array_flip($component);
            $start = min($component);
            if (count($component) === 1 && ! in_array($start, $this->edges[$start] ?? [], true)) {
                continue;
            }
            $path = $this->cyclePath($start, $members);
            if ($path !== null) {
                $cycles[] = $path;
            }
        }
        usort($cycles, fn ($a, $b) => $a <=> $b);

        return $cycles;
    }

    /** @param list<string> $refs */
    private function addNode(string $name, array $refs): void
    {
        $refs = array_values(array_unique($refs));
        sort($refs);
        $this->edges[$name] = $refs;
        foreach ($refs as $ref) {
            $this->reverse[$ref][] = $name;
            sort($this->reverse[$ref]);
        }
    }

    /**
     * @param array<string, list<string>> $adjacency
     * @return list<string>
     */
    private function walk(string $from, array $adjacency): array
    {
        $seen = [];
        $queue = $adjacency[$from] ?? [];
        while ($queue !== []) {
            $next = array_shift($queue);
            if (isset($seen[$next]) || $next === $from) {
                continue;
            }
            $seen[$next] = true;
            array_push($queue, ...($adjacency[$next] ?? []));
        }
        $out = array_keys($seen);
        sort($out);

        return $out;
    }

    /**
     * @param array<string, int> $state 1 = visiting, 2 = done
     * @param list<string>       $order
     */
    private function visit(string $node, array &$state, array &$order): void
    {
        if (isset($state[$node])) {
            return;
        }
        $state[$node] = 1;
        foreach ($this->edges[$node] ?? [] as $dep) {
            if (isset($this->edges[$dep])) {
                $this->visit($dep, $state, $order);
            }
        }
        $state[$node] = 2;
        $order[] = $node;
    }

    /**
     * Tarjan's algorithm, iterating nodes in sorted order.
     *
     * @return list<list<string>>
     */
    private function stronglyConnected(): array
    {
        $index = 0;
        $indices = [];
        $low = [];
        $onStack = [];
        $stack = [];
        $components = [];

        $nodes = $this->nodes();
        sort($nodes);

        $strong = function (string $v) use (&$strong, &$index, &$indices, &$low, &$onStack, &$stack, &$components): void {
            $indices[$v] = $low[$v] = $index++;
            $stack[] = $v;
            $onStack[$v] = true;
            foreach ($this->edges[$v] ?? [] as $w) {
                if (! isset($this->edges[$w])) {
                    continue;
                }
                if (! isset($indices[$w])) {
                    $strong($w);
                    $low[$v] = min($low[$v], $low[$w]);
                } elseif (! empty($onStack[$w])) {
                    $low[$v] = min($low[$v], $indices[$w]);
                }
            }
            if ($low[$v] === $indices[$v]) {
                $component = [];
                do {
                    $w = array_pop($stack);
                    $onStack[$w] = false;
                    $component[] = $w;
                } while ($w !== $v);
                $components[] = $component;
            }
        };

        foreach ($nodes as $node) {
            if (! isset($indices[$node])) {
                $strong($node);
            }
        }

        return $components;
    }

    /**
     * A path from $start back to $start inside one strongly connected component,
     * taking the alphabetically first edge at each step.
     *
     * @param array<string, int> $members
     * @return list<string>|null
     */
    private function cyclePath(string $start, array $members): ?array
    {
        $path = [$start];
        $onPath = [$start => true];
        $find = function (string $node) use (&$find, &$path, &$onPath, $start, $members): bool {
            foreach ($this->edges[$node] ?? [] as $next) {
                if ($next === $start) {
                    return true;
                }
                if (! isset($members[$next]) || isset($onPath[$next])) {
                    continue;
                }
                $path[] = $next;
                $onPath[$next] = true;
                if ($find($next)) {
                    return true;
                }
                array_pop($path);
                unset($onPath[$next]);
            }

            return false;
        };

        return $find($start) ? $path : null;
    }
}
