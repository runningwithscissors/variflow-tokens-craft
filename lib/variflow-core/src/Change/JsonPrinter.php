<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

/**
 * Prints decoded JSON (objects as stdClass) with a given indent unit, keeping key order,
 * unescaped unicode and slashes.
 */
final class JsonPrinter
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public static function pretty(mixed $value, string $unit = '  ', string $indent = ''): string
    {
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);
            if ($members === []) {
                return '{}';
            }
            $inner = $indent . $unit;
            $lines = [];
            foreach ($members as $key => $child) {
                $lines[] = $inner . self::scalar((string) $key) . ': ' . self::pretty($child, $unit, $inner);
            }

            return "{\n" . implode(",\n", $lines) . "\n" . $indent . '}';
        }
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            $inner = $indent . $unit;

            return "[\n" . implode(",\n", array_map(fn ($v) => $inner . self::pretty($v, $unit, $inner), $value)) . "\n" . $indent . ']';
        }

        return self::scalar($value);
    }

    /** One line: { "a": 1, "b": [1, 2] } */
    public static function inline(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);

            return $members === [] ? '{}' : '{ ' . implode(', ', array_map(fn ($k, $v) => self::scalar((string) $k) . ': ' . self::inline($v), array_keys($members), $members)) . ' }';
        }
        if (is_array($value)) {
            return '[' . implode(', ', array_map([self::class, 'inline'], $value)) . ']';
        }

        return self::scalar($value);
    }

    public static function scalar(mixed $value): string
    {
        return (string) json_encode($value, self::FLAGS);
    }
}
