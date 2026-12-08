<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Core\Import\Classification;
use BisonDigital\Variflow\Platform\Import\ImportRefused;
use BisonDigital\Variflow\Platform\Import\ImportService;
use BisonDigital\Variflow\Platform\Support\Quiet;
use Craft;

/**
 * A draft token file from a site's existing CSS custom properties (EE's variflow:import).
 *
 *   php craft variflow/import <file.css> [--out=<path>] [--site=<handle|id>] [--force] [--json]
 *
 * Writes <token file basename>.import.json next to the token file (or --out), never the token file
 * itself, and refuses to overwrite a draft without --force. Paths are from the project root.
 * Exit codes: 0 done, 1 unreadable or empty CSS, 2 config or output problem.
 */
class ImportController extends SiteController
{
    public const EXIT_UNREADABLE = 1;
    public const EXIT_PROBLEM = 2;

    /** @var string|null Where to write the draft (default: next to the token file, as <name>.import.json). */
    public $out;

    /** @var bool Overwrite an existing draft file. */
    public $force = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'out', 'force', 'json']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['o' => 'out', 'f' => 'force']);
    }

    /** Import CSS custom properties as a draft token file. */
    public function actionIndex(string $file = ''): int
    {
        $site = $this->selectedSites(false)[0];
        if ($site->problems !== []) {
            $this->error('Configuration problem: ' . implode(' ', $site->problems));

            return self::EXIT_PROBLEM;
        }
        $root = rtrim(Craft::getAlias('@root'), '/');
        if (trim($file) === '') {
            $this->error('Name the CSS file to import: php craft variflow/import <file.css>');

            return self::EXIT_UNREADABLE;
        }
        $path = str_starts_with($file, '/') ? $file : (is_file($file) ? (string) realpath($file) : $root . '/' . $file);
        $css = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($css === false) {
            $this->error("Can't read {$file}.");

            return self::EXIT_UNREADABLE;
        }

        $service = new ImportService($this->plugin()->builds->core(), $root);
        try {
            // The command line has no 1 MB limit.
            $service->check($css, false);
        } catch (ImportRefused $e) {
            $this->error($e->getMessage());

            return self::EXIT_UNREADABLE;
        }
        $review = $service->review($css, new Classification());

        if ($this->json) {
            $this->stdout(json_encode($review->draft->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

            return 0;
        }

        self::printReview(fn (string $l) => $this->write($l), $review->summary(), $review->draft->unclassified, $review->draft->notes);

        if (! $review->valid) {
            $this->error('The draft doesn\'t validate, so it wasn\'t written: ' . implode(' ', $review->problems));

            return self::EXIT_PROBLEM;
        }
        if (! \BisonDigital\Variflow\Craft\controllers\ImportController::writable()) {
            $this->write();
            $this->error(\BisonDigital\Variflow\Craft\controllers\ImportController::READ_ONLY . ' (--json prints the draft.)');

            return self::EXIT_PROBLEM;
        }
        $out = (string) ($this->out ?: ImportService::defaultOutput($site->tokensFile));
        if (! str_starts_with($out, '/')) {
            $out = $root . '/' . $out;
        }
        if (realpath($out) !== false && realpath($out) === realpath($site->tokensFile)) {
            $this->error('That\'s the live token file. Import never writes it; pick another --out.');

            return self::EXIT_PROBLEM;
        }
        if (is_file($out) && ! $this->force) {
            $this->error(sprintf('%s already exists. Use --force to overwrite it.', ImportService::relative($out, $root)));

            return self::EXIT_PROBLEM;
        }
        if (! is_dir(dirname($out)) && ! Quiet::run(fn () => mkdir(dirname($out), 0775, true)) && ! is_dir(dirname($out))) {
            $this->error("Can't create the folder " . dirname($out) . '.');

            return self::EXIT_PROBLEM;
        }
        if (Quiet::run(fn () => file_put_contents($out, $review->json)) === false) {
            $this->error("Can't write {$out}.");

            return self::EXIT_PROBLEM;
        }

        $relative = ImportService::relative($out, $root);
        $this->write();
        $this->info("Wrote {$relative}. It validates with no errors.");
        $this->write('Review it, then commit it as your token file:');
        if (! is_file($site->tokensFile)) {
            $this->write(InitController::configLines($relative));
        } else {
            $this->write(sprintf('  replace %s with it, or point tokensFile in config/variflow.php at it.', ImportService::relative($site->tokensFile, $root)));
        }
        $this->write('Check it with: php craft variflow/verify');

        return 0;
    }

    /**
     * @param \Closure(string): void $write
     * @param array<string, mixed> $summary
     * @param list<array{original: string, value: string, reason: string, context: string}> $unclassified
     * @param list<string> $notes
     */
    public static function printReview(\Closure $write, array $summary, array $unclassified, array $notes): void
    {
        $write(sprintf(
            '%d custom properties → %d tokens · %d scheme%s (%d overrides) · %d unclassified',
            $summary['properties'],
            $summary['tokens'],
            $summary['schemes'],
            $summary['schemes'] === 1 ? '' : 's',
            $summary['overrides'],
            $summary['unclassified'],
        ));
        $write(sprintf('  Confidence: %d high, %d medium', $summary['confidence']['high'], $summary['confidence']['medium']));
        $types = array_map(fn ($t, $n) => "{$n} {$t}", array_keys($summary['byType']), $summary['byType']);
        if ($types !== []) {
            $write('  Types: ' . implode(', ', $types));
        }
        if ($unclassified !== []) {
            $write('');
            $write('Unclassified (not imported):');
            foreach ($unclassified as $u) {
                $write(sprintf('  %s: %s — %s (%s)', $u['original'], $u['value'], $u['reason'], $u['context']));
            }
        }
        foreach ($notes as $note) {
            $write('  Note: ' . $note);
        }
    }
}
