<?php

namespace BisonDigital\Variflow\Craft\doctor;

/**
 * variflow/doctor's checks, from facts gathered about the site (DoctorProbe gathers them), for
 * the command and the CP's Health page.
 * The same checks, statuses and layout as the EE add-on's Doctor, with Craft's advice. No Craft
 * calls, so every outcome can be tested.
 *
 * Facts (all optional; a missing fact skips its check):
 *   php, php_extensions (list), craft, craft_floor, plugin_version, installed_version,
 *   tables_missing (list), tokens_file, tokens_file_exists, tokens_file_readable,
 *   tokens_file_json (why it isn't JSON, or absent when it is), config_problems (list),
 *   output_dir, output_dir_exists, output_dir_writable, css_url, css_status (HTTP status, or null
 *   when it couldn't be reached), css_from_web (bool: asked from the CP; no answer is then
 *   "couldn't check from here", not a failure), live_build (id or null), live_build_age (seconds),
 *   file_changed (bool), live_files_missing (bool), auto_build (bool), usage_tracked (bool),
 *   assets_file (C6: the assets file beside the token file, when it exists), assets_file_readable
 *   (bool), assets_file_json (why it isn't JSON), assets (how many the site names),
 *   assets_missing (list of {asset, scheme, value, path}: "/…" files not under @webroot),
 *   motion (1.5.0: the live build's motion presets, MotionDoctor::facts(), or null when it has none),
 *   sources (list of {name, class, builtIn, available, uses}), source_failures (list of {name,
 *   reason}), unregistered_sources (source name => usage rows): content sources, as EE's
 *
 * Phase C5 may move the checks into platform/ with per-CMS advice (see the C0 report).
 */
final class Doctor
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    /** Not checked, and not a problem: the CSS URL check from the CP that got no answer. */
    public const SKIP = 'skip';

    public const PHP_FLOOR = '8.2.0';
    public const CRAFT_FLOOR = '5.0.0';
    public const EXTENSIONS = ['json', 'mbstring', 'ctype'];

    /**
     * @param array<string, mixed> $f
     * @return list<array{key: string, status: string, label: string, detail: string, advice: string}>
     */
    public function check(array $f): array
    {
        $out = [];
        $add = function (string $key, string $status, string $label, string $detail, string $advice = '') use (&$out): void {
            $out[] = ['key' => $key, 'status' => $status, 'label' => $label, 'detail' => $detail, 'advice' => $status === self::OK ? '' : $advice];
        };

        if (isset($f['php'])) {
            $ok = version_compare((string) $f['php'], self::PHP_FLOOR, '>=');
            $add('php', $ok ? self::OK : self::FAIL, 'PHP', (string) $f['php'], 'Variflow needs PHP 8.2 or newer.');
        }
        if (isset($f['php_extensions'])) {
            $missing = array_values(array_diff(self::EXTENSIONS, (array) $f['php_extensions']));
            $add('extensions', $missing === [] ? self::OK : self::FAIL, 'PHP extensions', $missing === [] ? implode(', ', self::EXTENSIONS) : 'missing: ' . implode(', ', $missing), 'Ask your host to enable ' . implode(', ', $missing) . '.');
        }
        if (isset($f['craft'])) {
            $floor = (string) ($f['craft_floor'] ?? self::CRAFT_FLOOR);
            $ok = version_compare((string) $f['craft'], $floor, '>=');
            $add('craft', $ok ? self::OK : self::FAIL, 'Craft CMS', (string) $f['craft'], "Variflow needs Craft CMS {$floor} or newer.");
        }
        if (isset($f['plugin_version'], $f['installed_version'])) {
            $same = (string) $f['plugin_version'] === (string) $f['installed_version'];
            $add('update', $same ? self::OK : self::WARN, 'Plugin version', $same ? (string) $f['plugin_version'] : sprintf('files %s, installed %s', $f['plugin_version'], $f['installed_version']), 'Run php craft up so the database matches the plugin\'s files.');
        }
        if (array_key_exists('tables_missing', $f)) {
            $missing = (array) $f['tables_missing'];
            $add('migrations', $missing === [] ? self::OK : self::FAIL, 'Database', $missing === [] ? 'up to date' : 'missing: ' . implode(', ', $missing), 'Reinstall the plugin, or run php craft up.');
        }

        if (isset($f['tokens_file'])) {
            $file = (string) $f['tokens_file'];
            if (empty($f['tokens_file_exists'])) {
                // Expected on a fresh install; a failure once a build has gone live from it.
                $fresh = array_key_exists('live_build', $f) && $f['live_build'] === null;
                $add('tokens_file', $fresh ? self::WARN : self::FAIL, 'Token file', $file . ' not found', 'Create one with php craft variflow/init, or set tokensFile in config/variflow.php.');
            } elseif (empty($f['tokens_file_readable'])) {
                $add('tokens_file', self::FAIL, 'Token file', $file . ' isn\'t readable', 'Give the web server read access to the file.');
            } elseif (isset($f['tokens_file_json'])) {
                $add('tokens_file', self::FAIL, 'Token file', $file . ' isn\'t valid JSON: ' . $f['tokens_file_json'], 'Fix the file, then check it with php craft variflow/verify.');
            } else {
                $add('tokens_file', self::OK, 'Token file', $file);
            }
        }
        foreach ((array) ($f['config_problems'] ?? []) as $i => $problem) {
            $add('config_' . $i, self::FAIL, 'Configuration', (string) $problem, 'Fix the config/variflow.php setting named here.');
        }
        if (isset($f['output_dir'])) {
            $dir = (string) $f['output_dir'];
            if (empty($f['output_dir_exists'])) {
                $add('output_dir', self::WARN, 'Output folder', $dir . ' doesn\'t exist yet', 'The first build creates it; if that fails, create it and make it writable by the web server and the console user.');
            } elseif (empty($f['output_dir_writable'])) {
                $add('output_dir', self::FAIL, 'Output folder', $dir . ' isn\'t writable', 'Make it writable by the web server and by the user that runs php craft.');
            } else {
                $add('output_dir', self::OK, 'Output folder', $dir);
            }
        }

        if (array_key_exists('live_build', $f)) {
            if ($f['live_build'] === null) {
                $add('live_build', self::WARN, 'Live build', 'none', 'Run php craft variflow/build.');
            } else {
                $age = (int) ($f['live_build_age'] ?? 0);
                $changed = ! empty($f['file_changed']);
                if (! empty($f['live_files_missing'])) {
                    $add('live_build', self::FAIL, 'Live build', sprintf('#%d: its CSS or manifest is missing from the output folder', $f['live_build']), 'Run php craft variflow/build to write them again. Until then variflowCss() outputs nothing.');
                } else {
                    $add('live_build', $changed ? self::WARN : self::OK, 'Live build', sprintf('#%d, %s old%s', $f['live_build'], self::age($age), $changed ? '; the token file has changed since' : ''), 'Run php craft variflow/build to publish the current file.');
                }
            }
        }
        // The URL check only means something when the file is there to be served.
        if (array_key_exists('css_status', $f) && isset($f['css_url']) && empty($f['live_files_missing'])) {
            $status = $f['css_status'];
            $ok = is_int($status) && $status >= 200 && $status < 400;
            if ($status === null && ! empty($f['css_from_web'])) {
                $add('css_url', self::SKIP, 'CSS URL', $f['css_url'] . ' (couldn\'t check from here)', 'The web server got no answer requesting the site\'s own CSS; some hosts block that. Open the URL in a browser, or run php craft variflow/doctor.');
            } else {
                $add('css_url', $ok ? self::OK : self::FAIL, 'CSS URL', $f['css_url'] . ($status === null ? ' (no answer)' : ' → ' . $status), 'Check outputUrl points at outputDir on the web.');
            }
        }
        // Motion presets (1.5.0): the same check as EE's, with Craft's command and function.
        if (array_key_exists('motion', $f)) {
            $add('motion', ...\BisonDigital\Variflow\Platform\Build\MotionDoctor::check($f['motion'], 'php craft variflow/build', 'variflowMotionCss()'));
        }
        // Assets (C6). EE's doctor counts the assets file in "the token file has changed since";
        // Craft's also checks the file itself and that every "/…" file is under @webroot.
        if (isset($f['assets_file'])) {
            $file = (string) $f['assets_file'];
            if (empty($f['assets_file_readable'])) {
                $add('assets_file', self::FAIL, 'Assets file', $file . ' isn\'t readable', 'Give the web server read access to the file. Until then builds leave its assets out.');
            } elseif (isset($f['assets_file_json'])) {
                $add('assets_file', self::FAIL, 'Assets file', $file . ' isn\'t valid JSON: ' . $f['assets_file_json'], 'Fix the file, or put back the version in git, then check it with php craft variflow/verify.');
            } else {
                $add('assets_file', self::OK, 'Assets file', $file);
            }
        }
        if (array_key_exists('assets_missing', $f)) {
            $missing = (array) $f['assets_missing'];
            $count = (int) ($f['assets'] ?? 0);
            if ($missing === []) {
                $add('assets', self::OK, 'Asset files', $count === 0 ? 'none named' : sprintf('%d asset%s, every file found', $count, $count === 1 ? '' : 's'));
            } else {
                $lines = array_map(fn ($m) => sprintf('%s%s → %s', $m['asset'], ($m['scheme'] ?? null) === null ? '' : ' (' . $m['scheme'] . ')', $m['path']), $missing);
                $add('assets', self::FAIL, 'Asset files', sprintf('%d missing under @webroot: %s', count($missing), implode('; ', $lines)), 'Put each file there, or point the asset at another one on Tokens › Assets or in the token file. Until then a build fails.');
            }
        }
        if (isset($f['auto_build'])) {
            $add('auto_build', self::OK, 'Auto-build', $f['auto_build'] ? 'on' : 'off');
        }
        if (array_key_exists('usage_rows', $f)) {
            $rows = (int) $f['usage_rows'];
            $missing = ! empty($f['usage_unindexed']);
            $add('usage', $missing ? self::WARN : self::OK, 'Usage index', $missing ? 'empty, but content has Variflow values' : sprintf('%d reference%s', $rows, $rows === 1 ? '' : 's'), 'Run php craft variflow/usage-rebuild. Until then the build guard can\'t see that content.');
        }

        if (isset($f['sources'])) {
            $parts = [];
            foreach ((array) $f['sources'] as $src) {
                $parts[] = sprintf('%s%s: %d', $src['name'], empty($src['builtIn']) ? ' (' . $src['class'] . ')' : '', (int) ($src['uses'] ?? 0))
                    . (empty($src['available']) ? ' (not available)' : '');
            }
            $add('sources', self::OK, 'Content sources', implode('; ', $parts));
        }
        if (! empty($f['source_failures'])) {
            $lines = array_map(fn ($x) => $x['name'] . ': ' . $x['reason'], (array) $f['source_failures']);
            $add('source_failures', self::WARN, 'Content sources skipped', implode('; ', $lines), 'A plugin\'s content source was skipped or misbehaved, so Variflow can\'t fully see that plugin\'s stored tokens: a build may remove a token it uses, and renames may not reach it. Update or fix that plugin; details are in Craft\'s logs (category variflow).');
        }
        if (! empty($f['unregistered_sources'])) {
            $parts = [];
            foreach ((array) $f['unregistered_sources'] as $name => $n) {
                $parts[] = sprintf('%s: %d row%s', $name, $n, $n === 1 ? '' : 's');
            }
            $add('unregistered_sources', self::WARN, 'Usage from unknown sources', implode('; ', $parts), 'No installed plugin registers these sources any more, so renames can\'t reach their content. If the plugin was removed, php craft variflow/usage-rebuild drops the rows.');
        }

        return $out;
    }

    /** 0 when nothing failed (warnings are fine), 1 otherwise. @param list<array<string, string>> $checks */
    public static function exitCode(array $checks): int
    {
        foreach ($checks as $c) {
            if ($c['status'] === self::FAIL) {
                return 1;
            }
        }

        return 0;
    }

    /** "Everything looks right." or "1 problem, 3 warnings." @param list<array<string, string>> $checks */
    public static function summary(array $checks): string
    {
        $fails = count(array_filter($checks, fn ($c) => $c['status'] === self::FAIL));
        $warns = count(array_filter($checks, fn ($c) => $c['status'] === self::WARN));

        return $fails === 0 && $warns === 0 ? 'Everything looks right.' : sprintf('%d problem%s, %d warning%s.', $fails, $fails === 1 ? '' : 's', $warns, $warns === 1 ? '' : 's');
    }

    private static function age(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => $seconds . ' s',
            $seconds < 7200 => intdiv($seconds, 60) . ' min',
            $seconds < 172800 => intdiv($seconds, 3600) . ' h',
            default => intdiv($seconds, 86400) . ' days',
        };
    }
}
