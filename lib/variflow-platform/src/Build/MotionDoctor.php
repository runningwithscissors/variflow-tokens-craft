<?php

namespace BisonDigital\Variflow\Platform\Build;

/**
 * The doctor's motion presets check (1.5.0), shared by EE's variflow:doctor and Craft's
 * variflow/doctor: what the live build has, and whether its motion stylesheet and script are in
 * the output folder. Each CMS passes its own build command and tag for the advice.
 */
final class MotionDoctor
{
    /**
     * The facts from a live build's manifest; null when it has no motion presets.
     *
     * @param array<string, mixed>|null $manifest
     * @param callable(string): bool    $exists   whether a file in the site's output folder exists
     * @return array{entrances: int, interactions: int, reducedMotion: string, reduced: int, filesMissing: bool}|null
     */
    public static function facts(?array $manifest, callable $exists, BuildRecord $live): ?array
    {
        $presets = is_array($manifest['motion']['presets'] ?? null) ? $manifest['motion']['presets'] : [];
        if ($presets === []) {
            return null;
        }
        $kinds = array_count_values(array_map(fn ($p) => (string) ($p['kind'] ?? ''), $presets));

        return [
            'entrances' => $kinds['entrance'] ?? 0,
            'interactions' => $kinds['interaction'] ?? 0,
            'reducedMotion' => (string) ($manifest['motion']['reducedMotion'] ?? 'soften'),
            'reduced' => count((array) ($manifest['motion']['reduced'] ?? [])),
            'filesMissing' => ! $exists((string) $live->motionFile()) || ! $exists((string) $live->motionScriptFile()),
        ];
    }

    /**
     * The check: [status ("ok" or "warn"), label, detail, advice].
     *
     * @param array<string, mixed>|null $motion facts()
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    public static function check(?array $motion, string $build, string $tag): array
    {
        if ($motion === null) {
            return ['ok', 'Motion presets', 'none in the token file', ''];
        }
        if (! empty($motion['filesMissing'])) {
            return ['warn', 'Motion presets', 'the live build\'s motion stylesheet or script is missing from the output folder', sprintf('Run %s to write them again. Until then %s links to missing files.', $build, $tag)];
        }
        $e = (int) ($motion['entrances'] ?? 0);
        $i = (int) ($motion['interactions'] ?? 0);
        $mode = (string) ($motion['reducedMotion'] ?? 'soften');
        $reduced = (int) ($motion['reduced'] ?? 0);

        return ['ok', 'Motion presets', sprintf('%d entrance%s, %d interaction%s; reduced motion: %s%s', $e, $e === 1 ? '' : 's', $i, $i === 1 ? '' : 's', $mode, $reduced > 0 ? sprintf(' (%d reduced-motion value%s from the token file)', $reduced, $reduced === 1 ? '' : 's') : ''), ''];
    }
}
