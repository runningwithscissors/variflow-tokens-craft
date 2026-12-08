<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

/**
 * Framework maps that ship with the core, in core/maps/<name>.map.json. A site turns one on by
 * name (variflow_maps = ['bootstrap-5.3']).
 */
final class BuiltInMaps
{
    /** @return list<string> */
    public static function names(): array
    {
        $names = [];
        foreach (glob(self::dir() . '/*.map.json') ?: [] as $file) {
            $names[] = basename($file, '.map.json');
        }
        sort($names);

        return $names;
    }

    public static function path(string $name): ?string
    {
        if (preg_match('/^[a-z0-9][a-z0-9.-]*$/', $name) !== 1) {
            return null;
        }
        $file = self::dir() . '/' . $name . '.map.json';

        return is_file($file) ? $file : null;
    }

    public static function get(string $name): ?string
    {
        $path = self::path($name);
        $json = $path === null ? false : file_get_contents($path);

        return $json === false ? null : $json;
    }

    private static function dir(): string
    {
        return dirname(__DIR__, 2) . '/maps';
    }
}
