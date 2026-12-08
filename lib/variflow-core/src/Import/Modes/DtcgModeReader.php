<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

/**
 * DTCG files, one per mode: Figma's own variable export ("Export modes" writes one
 * <Mode>.tokens.json per mode, with the mode in $extensions["com.figma.modeName"]) and the
 * plugins that copy it.
 *
 * A file's mode comes from the developer (--mode=<file>:<mode> or <file>:<group>/<mode>), else
 * com.figma.modeName, else the file name. Its group is the one given, else its folder ("Modes"
 * for files at the top). Figma doesn't write the collection's name into the file, so a folder per
 * collection is how collections are told apart. A group with one mode is shared by every mode,
 * and a lone file with no mode is read as it is.
 */
final class DtcgModeReader
{
    public const DEFAULT_GROUP = 'Modes';
    public const FIGMA_MODE = 'com.figma.modeName';

    /**
     * @param array<string, \stdClass> $files relative path => decoded file
     * @param array<string, string>    $hints file (path or base name) => "mode" or "group/mode"
     */
    public function read(array $files, array $hints): ModeCatalog
    {
        $layers = [];
        $common = [];
        $groups = [];
        $notes = [];

        if (count($files) === 1 && $hints === []) {
            $path = (string) array_key_first($files);
            $root = $files[$path];
            if (! is_string($root->{'$extensions'}->{self::FIGMA_MODE} ?? null)) {
                return new ModeCatalog(ModeCatalog::FORMAT_DTCG, [$path => self::strip($root)], [$path], [], [$path]);
            }
        }

        foreach ($files as $path => $root) {
            $path = (string) $path;
            [$group, $mode] = $this->place($path, $root, $hints);
            if (isset($groups[$group][$mode])) {
                throw new UnreadableExport(sprintf('Two files are mode "%s" of group "%s" (%s and %s). Name each file\'s mode with --mode=<file>:<mode>.', $mode, $group, $groups[$group][$mode][0], $path));
            }
            $layers[$path] = self::strip($root);
            $groups[$group][$mode] = [$path];
        }

        return new ModeCatalog(ModeCatalog::FORMAT_DTCG, $layers, $common, $groups, array_keys($files), $notes);
    }

    /**
     * @param array<string, string> $hints
     * @return array{0: string, 1: string} group, mode
     */
    private function place(string $path, \stdClass $root, array $hints): array
    {
        $hint = $hints[$path] ?? $hints[basename($path)] ?? null;
        $dir = dirname($path);
        $group = $dir === '.' || $dir === '' ? self::DEFAULT_GROUP : basename($dir);
        if ($hint !== null && trim($hint) !== '') {
            $hint = trim($hint);
            if (str_contains($hint, '/')) {
                [$g, $m] = explode('/', $hint, 2);
                if (trim($g) !== '') {
                    $group = trim($g);
                }
                $hint = trim($m);
            }
            if ($hint !== '') {
                return [$group, $hint];
            }
        }
        $figma = $root->{'$extensions'}->{self::FIGMA_MODE} ?? null;
        if (is_string($figma) && trim($figma) !== '') {
            return [$group, trim($figma)];
        }

        return [$group, self::stem($path)];
    }

    /** "Light.tokens.json" → "Light". */
    public static function stem(string $path): string
    {
        $name = basename($path);
        foreach (['.tokens.json', '.json', '.tokens'] as $suffix) {
            if (str_ends_with(strtolower($name), $suffix)) {
                return substr($name, 0, -strlen($suffix));
            }
        }

        return $name;
    }

    /** The file's tokens without its root $extensions (Figma's mode name, an old Variflow block). */
    private static function strip(\stdClass $root): \stdClass
    {
        $copy = TokenTree::copy($root);
        unset($copy->{'$extensions'}, $copy->{'$schema'});

        return $copy;
    }
}
