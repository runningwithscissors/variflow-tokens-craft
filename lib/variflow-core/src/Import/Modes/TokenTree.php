<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Reference;

/** Helpers over decoded DTCG trees (objects as stdClass). */
final class TokenTree
{
    public static function isToken(mixed $node): bool
    {
        return $node instanceof \stdClass && property_exists($node, '$value');
    }

    /** Deep merge: groups merge, a token replaces what was there. */
    public static function merge(\stdClass $target, \stdClass $source): void
    {
        foreach (get_object_vars($source) as $key => $child) {
            $existing = $target->$key ?? null;
            if ($child instanceof \stdClass && ! self::isToken($child) && $existing instanceof \stdClass && ! self::isToken($existing)) {
                self::merge($existing, $child);
            } else {
                $target->$key = $child;
            }
        }
    }

    public static function copy(\stdClass $tree): \stdClass
    {
        $copy = json_decode((string) json_encode($tree, JSON_PRESERVE_ZERO_FRACTION), false);

        return $copy instanceof \stdClass ? $copy : new \stdClass();
    }

    /**
     * Every token, in document order, with the $type it declares or inherits from its groups.
     *
     * @return array<string, array{segments: list<string>, type: ?string, node: \stdClass}> keyed by the dotted path
     */
    public static function flatten(\stdClass $tree): array
    {
        $out = [];
        self::walk($tree, [], null, $out, 0);

        return $out;
    }

    /**
     * @param list<string> $path
     * @param array<string, array{segments: list<string>, type: ?string, node: \stdClass}> $out
     */
    private static function walk(\stdClass $node, array $path, ?string $type, array &$out, int $depth): void
    {
        if ($depth > 64) {
            return;
        }
        if (is_string($node->{'$type'} ?? null)) {
            $type = $node->{'$type'};
        }
        foreach (get_object_vars($node) as $key => $child) {
            $key = (string) $key;
            if (str_starts_with($key, '$') || ! $child instanceof \stdClass) {
                continue;
            }
            $childPath = [...$path, $key];
            if (self::isToken($child)) {
                $out[implode('.', $childPath)] = [
                    'segments' => $childPath,
                    'type' => is_string($child->{'$type'} ?? null) ? $child->{'$type'} : $type,
                    'node' => $child,
                ];
            } else {
                self::walk($child, $childPath, $type, $out, $depth + 1);
            }
        }
    }

    /**
     * Groups holding plain values (text, numbers, lists) beside or instead of tokens: what
     * flatten() passes over. An object with fields but no $value (a typography style written
     * flat, say) is the usual case. Its own object children aren't walked; it's reported once.
     * A Tokens Studio group's own "type" and "description" don't count.
     *
     * @return array<string, list<string>> dotted path ("" for the top level) => its plain keys
     */
    public static function strays(\stdClass $tree): array
    {
        $out = [];
        self::strayWalk($tree, [], $out, 0);

        return $out;
    }

    /**
     * @param list<string> $path
     * @param array<string, list<string>> $out
     */
    private static function strayWalk(\stdClass $node, array $path, array &$out, int $depth): void
    {
        if ($depth > 64) {
            return;
        }
        $plain = [];
        foreach (get_object_vars($node) as $key => $child) {
            $key = (string) $key;
            if (! str_starts_with($key, '$') && ! $child instanceof \stdClass && ! in_array($key, ['type', 'description'], true)) {
                $plain[] = $key;
            }
        }
        if ($plain !== []) {
            $out[implode('.', $path)] = $plain;

            return;
        }
        foreach (get_object_vars($node) as $key => $child) {
            $key = (string) $key;
            if (! str_starts_with($key, '$') && $child instanceof \stdClass && ! self::isToken($child)) {
                self::strayWalk($child, [...$path, $key], $out, $depth + 1);
            }
        }
    }

    /** A comparable string for a value: object keys sorted, 1.0 and 1 the same, hex in lower case. */
    public static function canonical(mixed $value): string
    {
        return (string) json_encode(self::normalise($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function normalise(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
            ksort($value);

            return array_map(self::normalise(...), $value) + ['__object' => true];
        }
        if (is_array($value)) {
            return array_map(self::normalise(...), $value);
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^#[0-9a-f]+$/i', $value) === 1) {
            return strtolower($value);
        }

        return $value;
    }

    /** A scheme name from a mode name: "Dark · night forest" → "dark-night-forest". */
    public static function slug(string $name): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', self::ascii($name)), '-'));

        return $slug;
    }

    /** A token name segment Variflow accepts, or null when nothing usable is left. */
    public static function segment(string $segment): ?string
    {
        if (Naming::isValidSegment($segment)) {
            return $segment;
        }
        $clean = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', self::ascii($segment)), '-_');

        return $clean !== '' && Naming::isValidSegment($clean) ? $clean : null;
    }

    /**
     * Rewrites {references} inside a value with a name map.
     *
     * @param array<string, string> $names old dotted name => new
     */
    public static function renameReferences(mixed $value, array $names): mixed
    {
        if ($names === []) {
            return $value;
        }
        if (is_string($value)) {
            $target = Reference::aliasTarget($value);

            return $target !== null && isset($names[$target]) ? '{' . $names[$target] . '}' : $value;
        }
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $k => $v) {
                $out->$k = self::renameReferences($v, $names);
            }

            return $out;
        }
        if (is_array($value)) {
            return array_map(fn ($v) => self::renameReferences($v, $names), $value);
        }

        return $value;
    }

    private static function ascii(string $s): string
    {
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($t)) {
                return $t;
            }
        }

        return $s;
    }
}
