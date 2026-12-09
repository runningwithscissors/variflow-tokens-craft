<?php

namespace BisonDigital\Variflow\Platform\Build;

/**
 * A synthetic token file for timing builds: tools/bench.php and variflow:doctor --bench build
 * the same set.
 *
 * About 40% primitives, 50% semantic aliases and 10% component aliases, with 4 schemes each
 * overriding about 10% of the semantic tokens, 20 derived values (black, white and transparent
 * mixes) and 10 contrast pairs. Random colours, so most pairs fail with warnings, never errors.
 * The same count and seed always give the same file.
 */
final class BenchSet
{
    public const DERIVED = 20;
    public const SCHEMES = ['light', 'muted', 'dark', 'brand'];

    public static function json(int $count = 300, int $seed = 42): string
    {
        return (string) json_encode(self::doc($count, $seed), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The same set as an array. With $group, every token sits under that group ("bench.color.p0")
     * and references follow, so it can be added to an existing token file; the schemes and
     * contrast pairs are in $doc['$extensions']['variflow'] for the caller to merge.
     *
     * @return array<string, mixed>
     */
    public static function doc(int $count = 300, int $seed = 42, string $group = ''): array
    {
        $count = max(50, $count);
        $p = $group === '' ? '' : $group . '.';
        $r = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $primitives = (int) round($count * 0.4);
        $semantic = (int) round($count * 0.5) - self::DERIVED;
        $component = $count - $primitives - $semantic - self::DERIVED;

        $doc = [
            'color' => ['$type' => 'color'],
            'semantic' => ['$type' => 'color'],
            'component' => ['$type' => 'color', '$extensions' => ['variflow' => ['tier' => 'component']]],
        ];
        for ($i = 0; $i < $primitives; $i++) {
            $doc['color']['p' . $i] = ['$value' => sprintf('#%06x', $r->getInt(0, 0xffffff))];
        }
        for ($i = 0; $i < $semantic; $i++) {
            $doc['semantic']['s' . $i] = ['$value' => '{' . $p . 'color.p' . $r->getInt(0, $primitives - 1) . '}'];
        }
        for ($i = 0; $i < self::DERIVED; $i++) {
            $doc['semantic']['d' . $i] = ['$value' => '#000000', '$extensions' => ['variflow' => ['derive' => [
                'from' => $p . 'semantic.s' . $r->getInt(0, $semantic - 1), 'mix' => ['black', 'white', 'transparent'][$i % 3], 'amount' => 0.15,
            ]]]];
        }
        for ($i = 0; $i < $component; $i++) {
            $doc['component']['c' . $i] = ['$value' => '{' . $p . 'semantic.s' . $r->getInt(0, $semantic - 1) . '}'];
        }

        $schemes = [];
        $perScheme = max(1, (int) round($semantic * 0.1));
        foreach (self::SCHEMES as $name) {
            $overrides = [];
            foreach ($r->pickArrayKeys(range(0, $semantic - 1), $perScheme) as $i) {
                $overrides[$p . 'semantic.s' . $i] = '{' . $p . 'color.p' . $r->getInt(0, $primitives - 1) . '}';
            }
            $schemes[$name] = ['overrides' => $overrides];
        }
        // The colours are random, so a text pair could fall below ContrastChecker::TEXT_UNREADABLE_BELOW
        // and fail the build. ui pairs are checked the same way but never fail it.
        $pairs = [];
        for ($i = 0; $i < 10; $i++) {
            $pairs[] = ['fg' => $p . 'semantic.s' . $i, 'bg' => $p . 'semantic.s' . ($i + 10), 'rule' => 'ui'];
        }
        $extensions = ['variflow' => ['schemes' => $schemes, 'defaultScheme' => 'light', 'contrastPairs' => $pairs]];
        if ($group !== '') {
            $doc = [$group => $doc];
        }
        $doc['$extensions'] = $extensions;

        return $doc;
    }

    /**
     * An existing token file (decoded) with $count generated tokens added under "bench", their
     * scheme overrides merged into the file's schemes and their contrast pairs appended.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function mergeInto(array $file, int $count, int $seed = 42): array
    {
        $bench = self::doc($count, $seed, 'bench');
        $ext = $bench['$extensions']['variflow'];
        unset($bench['$extensions']);
        $file['bench'] = $bench['bench'];
        foreach ($ext['schemes'] as $name => $scheme) {
            if (isset($file['$extensions']['variflow']['schemes'][$name])) {
                $existing = $file['$extensions']['variflow']['schemes'][$name]['overrides'] ?? [];
                $file['$extensions']['variflow']['schemes'][$name]['overrides'] = $existing + $scheme['overrides'];
            }
        }
        $file['$extensions']['variflow']['contrastPairs'] = array_merge($file['$extensions']['variflow']['contrastPairs'] ?? [], $ext['contrastPairs']);

        return $file;
    }

    /** The median of $runs timings of $fn, in milliseconds. */
    public static function median(callable $fn, int $runs = 10): float
    {
        $times = [];
        for ($i = 0; $i < max(1, $runs); $i++) {
            $start = hrtime(true);
            $fn();
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);
        $n = count($times);

        return $n % 2 === 1 ? $times[intdiv($n, 2)] : ($times[$n / 2 - 1] + $times[$n / 2]) / 2;
    }
}
