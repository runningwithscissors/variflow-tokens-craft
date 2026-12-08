<?php

namespace BisonDigital\Variflow\Craft\doctor;

use BisonDigital\Variflow\Craft\migrations\Install;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Assets\AssetFileCheck;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\TokenSources;
use BisonDigital\Variflow\Platform\Support\Quiet;
use Craft;

/**
 * Gathers Doctor's facts from Craft and the site, for variflow/doctor and the CP's Health page.
 * Every lookup is guarded: the doctor must never die. Without $http the CSS URL is given but not
 * requested (the CP asks for it after the page loads).
 */
final class DoctorProbe
{
    /** @return array<string, mixed> */
    public function facts(SiteConfig $site, bool $http = true): array
    {
        $plugin = Plugin::getInstance();
        $f = [
            'php' => PHP_VERSION,
            'php_extensions' => array_values(array_filter(Doctor::EXTENSIONS, 'extension_loaded')),
            'craft' => Craft::$app->getVersion(),
            'plugin_version' => $plugin->getVersion(),
        ];
        $installed = $this->guard(fn () => Craft::$app->getPlugins()->getStoredPluginInfo($plugin->handle)['version'] ?? null);
        if (is_string($installed)) {
            $f['installed_version'] = $installed;
        }
        $db = Craft::$app->getDb();
        $f['tables_missing'] = array_values(array_map(
            fn ($t) => $db->getSchema()->getRawTableName($t),
            array_filter(Install::TABLES, fn ($t) => ! $db->tableExists($t)),
        ));

        $f['tokens_file'] = self::relative($site->tokensFile);
        $f['tokens_file_exists'] = is_file($site->tokensFile);
        $f['tokens_file_readable'] = is_readable($site->tokensFile);
        if ($f['tokens_file_readable']) {
            $problem = self::jsonProblem((string) Quiet::run(fn () => file_get_contents($site->tokensFile)));
            if ($problem !== null) {
                $f['tokens_file_json'] = $problem;
            }
        }
        $f['config_problems'] = $site->problems;
        $f['output_dir'] = self::relative($site->outputDir);
        $f['output_dir_exists'] = is_dir($site->outputDir);
        $f['output_dir_writable'] = is_dir($site->outputDir) ? is_writable($site->outputDir) : is_writable(dirname($site->outputDir));

        $builds = $plugin->builds;
        $live = $this->guard(fn () => $builds->store()->live($site->siteId));
        $f['live_build'] = $live?->id;
        if ($live !== null) {
            $files = $builds->files();
            $f['live_build_age'] = time() - $live->createdAt->getTimestamp();
            $sources = TokenSources::read($files, $site);
            $f['file_changed'] = $sources->site !== null && $sources->hash() !== $live->fileHash;
            $f['live_files_missing'] = ! $files->exists($site->path((string) $live->cssFile)) || ! $files->exists($site->path((string) $live->manifestFile));
            // Motion presets (1.5.0): what the live build has, and whether its files are there.
            $f['motion'] = $this->guard(function () use ($files, $site, $live) {
                $manifest = json_decode((string) $files->read($site->path((string) $live->manifestFile)), true);

                return \BisonDigital\Variflow\Platform\Build\MotionDoctor::facts(is_array($manifest) ? $manifest : null, fn (string $file) => $files->exists($site->path($file)), $live);
            });
            if ($live->cssFile !== null) {
                // Without $http the URL is still given, so the CP can check it after the page loads.
                $f['css_url'] = $site->url($live->cssFile);
                if ($http) {
                    $f['css_status'] = self::head($f['css_url']);
                }
            }
        }
        foreach ($this->assetFacts($site) as $key => $value) {
            $f[$key] = $value;
        }
        $f['auto_build'] = $site->autoBuild;
        $f['usage_rows'] = $this->guard(fn () => (int) (new \craft\db\Query())->from('{{%variflow_usage}}')->where(['siteId' => $site->siteId])->count());
        $this->guard(function () use ($plugin, $site, &$f): void {
            // Content sources: each registered one with its usage rows, those skipped or
            // misbehaving this request, and rows whose source nobody registers (EE's checks).
            $registry = $plugin->usage->sources();
            $counts = [];
            foreach ((new \craft\db\Query())->select(['source', 'n' => 'COUNT(*)'])->from('{{%variflow_usage}}')->where(['siteId' => $site->siteId])->groupBy(['source'])->all() as $r) {
                $counts[(string) $r['source']] = (int) $r['n'];
            }
            $f['sources'] = [];
            foreach ($registry->registered() as $src) {
                $f['sources'][] = $src + ['uses' => $counts[$src['name']] ?? 0];
                unset($counts[$src['name']]);
            }
            $f['source_failures'] = $registry->failures();
            $f['unregistered_sources'] = $counts;
        });
        $f['usage_unindexed'] = $this->guard(fn () => in_array($site->siteId, $plugin->usage->unindexedSites(), true), false);

        return $f;
    }

    /**
     * The assets file and the files assets name (C6). Skipped when the token file doesn't load:
     * the token file check reports that.
     *
     * @return array<string, mixed>
     */
    private function assetFacts(SiteConfig $site): array
    {
        $f = [];
        $file = $site->assetsFile();
        if (is_file($file)) {
            $f['assets_file'] = self::relative($file);
            $f['assets_file_readable'] = is_readable($file);
            if ($f['assets_file_readable']) {
                $problem = self::jsonProblem((string) Quiet::run(fn () => file_get_contents($file)));
                if ($problem !== null) {
                    $f['assets_file_json'] = $problem;
                }
            }
        }
        $set = $this->guard(fn () => TokenSources::read(Plugin::getInstance()->builds->files(), $site)->load(Plugin::getInstance()->builds->core()));
        if ($set !== null) {
            $f['assets'] = count($set->assets);
            $f['assets_missing'] = [];
            foreach ((new AssetFileCheck(Plugin::getInstance()->builds->files()))->check($set, $site) as $issue) {
                $f['assets_missing'][] = [
                    'asset' => (string) ($issue->params['asset'] ?? ''),
                    'scheme' => $issue->scheme,
                    'path' => (string) ($issue->params['path'] ?? ''),
                ];
            }
        }

        return $f;
    }

    /** An HTTP status for a HEAD request, or null when there's no answer within $timeout seconds. */
    public static function head(string $url, float $timeout = 5): ?int
    {
        $context = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1]]);
        $headers = Quiet::run(fn () => get_headers($url, false, $context));
        if (! is_array($headers) || $headers === []) {
            return null;
        }
        $status = null;
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1]; // the last one, after redirects
            }
        }

        return $status;
    }

    private static function jsonProblem(string $json): ?string
    {
        json_decode($json);

        return json_last_error() === JSON_ERROR_NONE ? null : json_last_error_msg();
    }

    /** The user PHP runs as: in the CP the web server's, which Rebuild from file and auto-build use. */
    public static function runAs(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $user = Quiet::run(fn () => posix_getpwuid(posix_geteuid()));
            if (is_array($user) && ($user['name'] ?? '') !== '') {
                return (string) $user['name'];
            }
        }

        return (string) (getenv('USER') ?: get_current_user());
    }

    public static function relative(string $path): string
    {
        $root = rtrim((string) Craft::getAlias('@root'), '/') . '/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    private function guard(callable $fn, mixed $fallback = null): mixed
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return $fallback;
        }
    }
}
