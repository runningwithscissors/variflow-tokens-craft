<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

/**
 * A DTCG 2025.10 resolver document (the Resolver Module, a Final Community Group Report of
 * 2025-10-28): sets become shared layers and each modifier a mode group whose contexts are its
 * modes, merged in resolutionOrder.
 *
 * Sources are inline token trees or $ref: "#/sets/name", or a file among those given, relative
 * to the resolver file, optionally with a "#/pointer". Remote URLs aren't fetched. A modifier's
 * "default" is used as the default mode when none is given.
 */
final class ResolverReader
{
    private string $dir = '';
    /** @var array<string, \stdClass> */
    private array $files = [];
    private \stdClass $doc;

    public static function looksLikeResolver(\stdClass $root): bool
    {
        return is_array($root->resolutionOrder ?? null);
    }

    /**
     * @param array<string, \stdClass> $files every file given, relative path => decoded
     */
    public function read(string $resolverPath, array $files): ModeCatalog
    {
        $this->doc = $files[$resolverPath];
        $this->files = $files;
        $this->dir = dirname($resolverPath) === '.' ? '' : dirname($resolverPath) . '/';
        $layers = [];
        $common = [];
        $groups = [];
        $defaults = [];
        $notes = [];
        $seen = [];

        foreach ($this->doc->resolutionOrder as $i => $item) {
            [$kind, $name, $node] = $this->orderItem($item, $i);
            if (isset($seen[$kind . ':' . $name])) {
                continue;
            }
            $seen[$kind . ':' . $name] = true;
            if ($kind === 'set') {
                foreach ($this->sources($node->sources ?? null, "set \"{$name}\"") as $j => $tree) {
                    $key = "set:{$name}#{$j}";
                    $layers[$key] = $tree;
                    $common[] = $key;
                }
                continue;
            }
            $contexts = $node->contexts ?? $node->context ?? null;
            if (! $contexts instanceof \stdClass || get_object_vars($contexts) === []) {
                throw new UnreadableExport(sprintf('Modifier "%s" has no contexts.', $name));
            }
            foreach (get_object_vars($contexts) as $context => $sources) {
                $context = (string) $context;
                $groups[$name][$context] = [];
                foreach ($this->sources($sources, "context \"{$context}\" of modifier \"{$name}\"") as $j => $tree) {
                    $key = "modifier:{$name}/{$context}#{$j}";
                    $layers[$key] = $tree;
                    $groups[$name][$context][] = $key;
                }
            }
            if (count($groups[$name]) === 1) {
                $notes[] = sprintf('Modifier "%s" has only one context.', $name);
            }
            if (is_string($node->default ?? null) && isset($groups[$name][$node->default])) {
                $defaults[$name] = $node->default;
            }
        }

        return new ModeCatalog(ModeCatalog::FORMAT_RESOLVER, $layers, $common, $groups, array_keys($files), $notes, $defaults);
    }

    /** @return array{0: string, 1: string, 2: \stdClass} kind, name, node */
    private function orderItem(mixed $item, int $i): array
    {
        if (! $item instanceof \stdClass) {
            throw new UnreadableExport(sprintf('resolutionOrder item %d isn\'t an object.', $i));
        }
        if (is_string($item->{'$ref'} ?? null)) {
            $ref = $item->{'$ref'};
            if (preg_match('~^#/(sets|modifiers)/(.+)$~', $ref, $m) !== 1) {
                throw new UnreadableExport(sprintf('resolutionOrder item %d refers to %s; only #/sets/… and #/modifiers/… are allowed there.', $i, $ref));
            }
            $name = self::unescape($m[2]);
            $node = $this->doc->{$m[1]}->{$name} ?? null;
            if (! $node instanceof \stdClass) {
                throw new UnreadableExport(sprintf('resolutionOrder refers to %s, which isn\'t in the resolver file.', $ref));
            }

            return [$m[1] === 'sets' ? 'set' : 'modifier', $name, $node];
        }
        $type = $item->type ?? null;
        if (! in_array($type, ['set', 'modifier'], true)) {
            throw new UnreadableExport(sprintf('resolutionOrder item %d is neither a $ref nor an inline set or modifier.', $i));
        }

        return [$type, is_string($item->name ?? null) ? $item->name : "{$type} " . ($i + 1), $item];
    }

    /** @return list<\stdClass> */
    private function sources(mixed $sources, string $where, int $depth = 0): array
    {
        if (! is_array($sources)) {
            throw new UnreadableExport(sprintf('The sources of %s aren\'t a list.', $where));
        }
        $out = [];
        foreach ($sources as $source) {
            if (! $source instanceof \stdClass) {
                throw new UnreadableExport(sprintf('A source of %s isn\'t an object.', $where));
            }
            if (! is_string($source->{'$ref'} ?? null)) {
                $out[] = TokenTree::copy($source);
                continue;
            }
            $ref = $source->{'$ref'};
            if (preg_match('~^#/sets/(.+)$~', $ref, $m) === 1) {
                $set = $this->doc->sets->{self::unescape($m[1])} ?? null;
                if (! $set instanceof \stdClass || $depth > 8) {
                    throw new UnreadableExport(sprintf('%s refers to %s, which isn\'t in the resolver file.', ucfirst($where), $ref));
                }
                array_push($out, ...$this->sources($set->sources ?? null, $where, $depth + 1));
                continue;
            }
            if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $ref) === 1) {
                throw new UnreadableExport(sprintf('%s refers to %s; remote files aren\'t fetched. Download it and import it with the others.', ucfirst($where), $ref));
            }
            [$file, $pointer] = array_pad(explode('#', $ref, 2), 2, '');
            $path = self::normalisePath($this->dir . $file);
            $root = $this->files[$path] ?? null;
            if ($root === null) {
                throw new UnreadableExport(sprintf('%s refers to %s, which wasn\'t among the files given.', ucfirst($where), $file));
            }
            $node = self::pointer($root, $pointer);
            if (! $node instanceof \stdClass) {
                throw new UnreadableExport(sprintf('%s refers to %s, which isn\'t a token group.', ucfirst($where), $ref));
            }
            $copy = TokenTree::copy($node);
            unset($copy->{'$schema'});
            $out[] = $copy;
        }

        return $out;
    }

    private static function pointer(\stdClass $root, string $pointer): mixed
    {
        $node = $root;
        foreach (array_filter(explode('/', $pointer), fn ($p) => $p !== '') as $part) {
            $part = self::unescape($part);
            if (! $node instanceof \stdClass || ! property_exists($node, $part)) {
                return null;
            }
            $node = $node->$part;
        }

        return $node;
    }

    public static function normalisePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    private static function unescape(string $s): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $s);
    }
}
