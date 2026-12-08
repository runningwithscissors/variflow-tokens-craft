<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

/**
 * RFC 6901 pointers and RFC 6902 operations on decoded JSON (objects as stdClass).
 */
final class JsonPointer
{
    /** @param list<string> $segments */
    public static function build(array $segments): string
    {
        return implode('', array_map(fn ($s) => '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $s), $segments));
    }

    /** @return list<string> */
    public static function parse(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }

        return array_map(fn ($s) => str_replace(['~1', '~0'], ['/', '~'], $s), array_slice(explode('/', $pointer), 1));
    }

    public static function get(mixed $doc, string $pointer): mixed
    {
        foreach (self::parse($pointer) as $segment) {
            if ($doc instanceof \stdClass && property_exists($doc, $segment)) {
                $doc = $doc->$segment;
            } elseif (is_array($doc) && array_key_exists((int) $segment, $doc) && ctype_digit($segment)) {
                $doc = $doc[(int) $segment];
            } else {
                throw new \OutOfBoundsException("No value at {$pointer}");
            }
        }

        return $doc;
    }

    public static function has(mixed $doc, string $pointer): bool
    {
        try {
            self::get($doc, $pointer);

            return true;
        } catch (\OutOfBoundsException) {
            return false;
        }
    }

    /**
     * Apply operations to a deep copy of $doc.
     *
     * @param list<array{op: string, path: string, value?: mixed}> $operations
     */
    public static function apply(mixed $doc, array $operations): mixed
    {
        $doc = self::copy($doc);
        foreach ($operations as $op) {
            $segments = self::parse($op['path']);
            $key = array_pop($segments);
            $parent = self::get($doc, self::build($segments));
            if (! $parent instanceof \stdClass) {
                throw new \OutOfBoundsException("Only object members can be patched: {$op['path']}");
            }
            match ($op['op']) {
                'add', 'replace' => $parent->$key = self::copy($op['value']),
                'remove' => self::remove($parent, (string) $key, $op['path']),
                default => throw new \InvalidArgumentException("Unsupported op {$op['op']}"),
            };
        }

        return $doc;
    }

    public static function copy(mixed $value): mixed
    {
        return json_decode((string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION), false);
    }

    private static function remove(\stdClass $parent, string $key, string $path): void
    {
        if (! property_exists($parent, $key)) {
            throw new \OutOfBoundsException("Nothing to remove at {$path}");
        }
        unset($parent->$key);
    }
}
