<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Site\StarterTokens;
use BisonDigital\Variflow\Platform\Support\Quiet;
use Craft;

/**
 * Writes a starter token file (or, with --demo, the Fernhaven demo set) and prints the
 * config/variflow.php lines to add.
 *
 *   php craft variflow/init [--demo] [--path=<file>] [--site=<handle|id>] [--force]
 */
class InitController extends SiteController
{
    /** @var string|null Where to write it (default: tokensFile, or config/tokens/site.tokens.json). */
    public $path;

    /** @var bool Overwrite an existing file. */
    public $force = false;

    /** @var bool Write the Fernhaven demo set (five schemes, derived values, contrast pairs) instead of the small starter. */
    public $demo = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'path', 'force', 'demo']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['p' => 'path', 'f' => 'force']);
    }

    /** Write a starter token file. */
    public function actionIndex(): int
    {
        $site = $this->selectedSites(false)[0];
        $root = rtrim((string) Craft::getAlias('@root'), '/');
        $path = (string) ($this->path ?: $site->tokensFile);
        if (! str_starts_with($path, '/')) {
            $path = $root . '/' . $path;
        }

        if (is_file($path) && ! $this->force) {
            $this->fail("{$path} already exists. Use --force to overwrite it.");
        }
        if (! is_dir(dirname($path)) && ! Quiet::run(fn () => mkdir(dirname($path), 0775, true)) && ! is_dir(dirname($path))) {
            $this->fail("Can't create the folder " . dirname($path) . '.');
        }
        try {
            $contents = self::contents((bool) $this->demo);
        } catch (\RuntimeException $e) {
            $this->fail($e->getMessage());
        }
        if (Quiet::run(fn () => file_put_contents($path, $contents)) === false) {
            $this->fail("Can't write {$path}.");
        }

        $relative = str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
        $this->info("Wrote {$relative}.");
        $this->write();
        $this->write('To change the defaults, add to config/variflow.php:');
        $this->write(self::configLines($relative));
        $this->write();
        $this->info('Then run: php craft variflow/build');

        return 0;
    }

    /** What init writes: the starter, or the Fernhaven demo with --demo. */
    public static function contents(bool $demo): string
    {
        if (! $demo) {
            return StarterTokens::json('variflow/init');
        }
        $path = Plugin::demoPath();
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException('The demo token file is missing from the plugin (resources/demo/fernhaven.tokens.json). Install the plugin again.');
        }

        return $json;
    }

    /** The config/variflow.php lines to print after init. */
    public static function configLines(string $relativePath): string
    {
        $file = str_starts_with($relativePath, 'config/') ? '@config/' . substr($relativePath, 7) : $relativePath;

        return implode("\n", [
            '<?php',
            '',
            'return [',
            "    'tokensFile' => '{$file}',",
            "    'prefix' => 'vf',",
            "    'outputDir' => '@webroot/variflow-tokens',",
            "    'contrastStrict' => false,",
            '];',
        ]);
    }
}
