<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Parser\TokensStudioNormaliser;

/**
 * Works out what kind of export a set of files is and hands it to the right reader:
 * a resolver document, a Tokens Studio folder ("$themes.json" / "$metadata.json"), a Tokens Studio
 * single file, or DTCG files, one per mode.
 */
final class ExportFiles
{
    /**
     * @param array<string, string> $files relative path => JSON text
     * @param array<string, string> $hints file => "mode" or "group/mode" (DTCG files only)
     * @throws UnreadableExport
     */
    public function read(array $files, array $hints = []): ModeCatalog
    {
        if ($files === []) {
            throw new UnreadableExport('There are no files to import.');
        }
        $decoded = [];
        foreach ($files as $path => $json) {
            $path = ResolverReader::normalisePath((string) $path);
            try {
                $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new UnreadableExport(sprintf('%s isn\'t valid JSON: %s.', $path, $e->getMessage()));
            }
            if (in_array(basename($path), ['$themes.json'], true)) {
                if (! is_array($root)) {
                    throw new UnreadableExport(sprintf('%s should hold a list of themes.', $path));
                }
            } elseif (! $root instanceof \stdClass) {
                throw new UnreadableExport(sprintf('%s must contain a JSON object at the top level.', $path));
            }
            $decoded[$path] = $root;
        }
        $paths = array_keys($decoded);

        foreach ($decoded as $path => $root) {
            if ($root instanceof \stdClass && ResolverReader::looksLikeResolver($root)) {
                return (new ResolverReader())->read($path, $decoded);
            }
        }

        foreach ($decoded as $path => $root) {
            if (in_array(basename($path), ['$themes.json', '$metadata.json'], true)) {
                return $this->tokensStudioFolder(dirname($path) === '.' ? '' : dirname($path) . '/', $decoded);
            }
        }

        $studio = new TokensStudioNormaliser();
        if (count($decoded) === 1 && $studio->detect($decoded[$paths[0]])) {
            return (new TokensStudioReader($studio))->single($decoded[$paths[0]], $paths);
        }
        foreach ($decoded as $path => $root) {
            if ($studio->detect($root)) {
                throw new UnreadableExport(sprintf('%s is a Tokens Studio file. Import a Tokens Studio export on its own: one file, or a folder with $themes.json.', $path));
            }
        }

        return (new DtcgModeReader())->read($decoded, $hints);
    }

    /** @param array<string, mixed> $decoded */
    private function tokensStudioFolder(string $dir, array $decoded): ModeCatalog
    {
        $sets = [];
        foreach ($decoded as $path => $root) {
            if (! str_starts_with($path, $dir)) {
                continue;
            }
            $name = substr($path, strlen($dir));
            if (in_array($name, ['$themes.json', '$metadata.json'], true) || ! str_ends_with(strtolower($name), '.json')) {
                continue;
            }
            $sets[substr($name, 0, -5)] = $root;
        }
        if ($sets === []) {
            throw new UnreadableExport('The Tokens Studio folder has no token set files.');
        }

        return (new TokensStudioReader())->folder($sets, $decoded[$dir . '$themes.json'] ?? null, $decoded[$dir . '$metadata.json'] ?? null, array_keys($decoded));
    }
}
