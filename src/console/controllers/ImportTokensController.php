<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceOptions;
use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceResult;
use BisonDigital\Variflow\Core\Import\Modes\Inference\Proposal;
use BisonDigital\Variflow\Core\Import\Modes\Inference\TierInference;
use BisonDigital\Variflow\Core\Import\Modes\ModeOptions;
use BisonDigital\Variflow\Core\Import\Modes\ModeReview;
use BisonDigital\Variflow\Platform\Import\ImportRefused;
use BisonDigital\Variflow\Platform\Import\ImportService;
use BisonDigital\Variflow\Platform\Import\TokensImportService;
use BisonDigital\Variflow\Platform\Support\Quiet;
use Craft;

/**
 * A draft token file from a Figma, Tokens Studio or DTCG resolver export, its modes as schemes
 * (EE's variflow:import:tokens).
 *
 *   php craft variflow/import-tokens <file|folder> [<file> …] [--default=<mode>] [--schemes-from=<group>]
 *     [--use=<group>:<mode>,…] [--mode=<file>:<mode>,…] [--extras=<file>] [--no-labels] [--no-tiers]
 *     [--no-pairs] [--no-derive] [--out=<path>] [--use-as-token-file] [--site=<handle|id>] [--force] [--json]
 *
 * Writes <token file basename>.import.json next to the token file (or --out), never the token
 * file itself, and refuses to overwrite a draft without --force. When it can't decide (several
 * mode groups, no default) it lists the choices and writes nothing. Exit codes: 0 done,
 * 1 unreadable or empty export, 2 a choice to make, or a config or output problem.
 * --use and --mode take several values separated by commas (Yii's console reads repeated options
 * as the last one). Paths are from the project root.
 */
class ImportTokensController extends SiteController
{
    public const EXIT_UNREADABLE = 1;
    public const EXIT_PROBLEM = 2;

    /** @var string|null The mode that becomes the base and the default scheme, e.g. Light. */
    public $default;

    /** @var string|null The mode group whose modes become schemes. */
    public $schemesFrom;

    /** @var array For another mode group, the mode to use: Density:Compact (comma-separated). */
    public $use = [];

    /** @var array A DTCG file's mode, optionally with its group: Dark.tokens.json:Dark (comma-separated). */
    public $mode = [];

    /** @var string|null A Variflow extras file. */
    public $extras;

    /** @var bool Don't write inferred editor labels. */
    public $noLabels = false;

    /** @var bool Don't write inferred tiers. */
    public $noTiers = false;

    /** @var bool Don't write inferred contrast pairs. */
    public $noPairs = false;

    /** @var bool Don't turn hover and pressed shades into derive rules. */
    public $noDerive = false;

    /** @var string|null Where to write the draft. */
    public $out;

    /** @var bool On a site with no token file, make the draft the token file. Alone, uses the saved draft. */
    public $useAsTokenFile = false;

    /** @var bool Overwrite an existing draft file. */
    public $force = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'json', 'default', 'schemesFrom', 'use', 'mode', 'extras', 'noLabels', 'noTiers', 'noPairs', 'noDerive', 'out', 'useAsTokenFile', 'force']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['o' => 'out', 'f' => 'force']);
    }

    /** Import a Figma or Tokens Studio design system as a draft token file. */
    public function actionIndex(): int
    {
        $site = $this->selectedSites(false)[0];
        if ($site->problems !== []) {
            $this->error('Configuration problem: ' . implode(' ', $site->problems));

            return self::EXIT_PROBLEM;
        }
        $root = rtrim(Craft::getAlias('@root'), '/');
        $use = (bool) $this->useAsTokenFile;
        if ($use) {
            if (file_exists($site->tokensFile)) {
                $this->error(sprintf('This site already has a token file (%s), so nothing was written. --use-as-token-file never replaces one: replace it by hand, or point tokensFile in config/variflow.php at the draft.', ImportService::relative($site->tokensFile, $root)));

                return self::EXIT_PROBLEM;
            }
            if ($this->json) {
                $this->error('--json writes nothing, so it can\'t be used with --use-as-token-file.');

                return self::EXIT_PROBLEM;
            }
            if ($this->paths() === []) {
                return $this->useDraft($this->draftPath($site->tokensFile, $root), $site->tokensFile, $root);
            }
        }
        $paths = array_map(fn ($p) => str_starts_with($p, '/') || file_exists($p) ? $p : $root . '/' . $p, $this->paths());
        $service = new TokensImportService($this->plugin()->builds->core());

        try {
            $files = $service->readPaths($paths);
            $extras = null;
            if ($this->text($this->extras) !== null) {
                $e = (string) $this->text($this->extras);
                $extras = $service->readExtrasPath(str_starts_with($e, '/') || file_exists($e) ? $e : $root . '/' . $e);
            }
            $use_ = $this->pairs('--use', $this->use);
            $mode_ = $this->pairs('--mode', $this->mode);
            if ($use_ === null || $mode_ === null) {
                return self::EXIT_PROBLEM;
            }
            $review = $service->review($files, new ModeOptions(
                $this->text($this->default),
                $this->text($this->schemesFrom),
                $use_,
                new InferenceOptions(! $this->noLabels, ! $this->noTiers, ! $this->noPairs, ! $this->noDerive),
                $extras,
            ), $mode_);
        } catch (ImportRefused $e) {
            $this->error($e->getMessage());

            return self::EXIT_UNREADABLE;
        }

        if ($this->json) {
            $out = $review->toArray();
            if ($review->json !== null) {
                $out['draft'] = json_decode($review->json);
            }
            $this->stdout(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

            return $review->ok() ? 0 : self::EXIT_PROBLEM;
        }
        if (! $review->ok()) {
            $this->printChoices($review);

            return self::EXIT_PROBLEM;
        }
        $this->printReview($review);
        if (! $review->valid()) {
            $this->error('The draft doesn\'t validate, so it wasn\'t written: ' . implode(' ', $review->problems));

            return self::EXIT_PROBLEM;
        }

        if (! \BisonDigital\Variflow\Craft\controllers\ImportController::writable()) {
            $this->write();
            $this->error(\BisonDigital\Variflow\Craft\controllers\ImportController::READ_ONLY . ' (--json prints the draft.)');

            return self::EXIT_PROBLEM;
        }
        $out = $this->draftPath($site->tokensFile, $root);
        if (realpath($out) !== false && realpath($out) === realpath($site->tokensFile)) {
            $this->error('That\'s the live token file. Import never writes it; pick another --out.');

            return self::EXIT_PROBLEM;
        }
        if (is_file($out) && ! $this->force) {
            $this->error(sprintf('%s already exists. Use --force to overwrite it.', ImportService::relative($out, $root)));

            return self::EXIT_PROBLEM;
        }
        if (! TokensImportService::folder(dirname($out))) {
            $this->error("Can't create the folder " . dirname($out) . '.');

            return self::EXIT_PROBLEM;
        }
        if (Quiet::run(fn () => file_put_contents($out, (string) $review->json)) === false) {
            $this->error("Can't write {$out}.");

            return self::EXIT_PROBLEM;
        }

        $relative = ImportService::relative($out, $root);
        $this->write();
        $this->info("Wrote {$relative}. It validates with no errors.");
        if ($use) {
            return $this->useDraft($out, $site->tokensFile, $root);
        }
        $this->write('Check it against this site\'s content before you use it:');
        $this->write("  php craft variflow/verify --file={$relative}");
        $this->write('Then commit it as your token file:');
        if (! is_file($site->tokensFile)) {
            $this->write(InitController::configLines($relative));
        } else {
            $this->write(sprintf('  replace %s with it, or point tokensFile in config/variflow.php at it, and run variflow/build.', ImportService::relative($site->tokensFile, $root)));
        }

        return 0;
    }

    /** Where the draft goes (or is): --out, relative to the project, else next to the token file. */
    private function draftPath(string $tokensFile, string $root): string
    {
        $out = (string) ($this->out ?: ImportService::defaultOutput($tokensFile));

        return str_starts_with($out, '/') ? $out : $root . '/' . $out;
    }

    /** --use-as-token-file: the draft becomes the token file, never over one. */
    private function useDraft(string $draft, string $tokensFile, string $root): int
    {
        if (! \BisonDigital\Variflow\Craft\controllers\ImportController::writable()) {
            $this->error(\BisonDigital\Variflow\Craft\controllers\ImportController::READ_ONLY);

            return self::EXIT_PROBLEM;
        }
        $tokens = ImportService::relative($tokensFile, $root);
        $why = TokensImportService::useAsTokenFile($draft, $tokensFile);
        if ($why !== null) {
            $this->error(match ($why) {
                'exists' => sprintf('This site already has a token file (%s), so the draft wasn\'t used.', $tokens),
                'missing' => sprintf('There\'s no draft at %s. Import an export first, or name the draft with --out.', ImportService::relative($draft, $root)),
                default => sprintf('Can\'t rename %s to %s. Check that the folder is writable.', ImportService::relative($draft, $root), $tokens),
            });

            return self::EXIT_PROBLEM;
        }
        $this->info(sprintf('%s is now the token file (renamed from %s).', $tokens, ImportService::relative($draft, $root)));
        $this->write('Build it to publish its CSS:');
        $this->write('  php craft variflow/build');

        return 0;
    }

    private function printReview(ModeReview $review): void
    {
        $this->write(sprintf(
            '%s (%d file%s) → %d tokens · %d scheme%s (%d overrides) · %d skipped',
            self::formatName($review->format),
            count($review->files),
            count($review->files) === 1 ? '' : 's',
            $review->tokens,
            count($review->schemes),
            count($review->schemes) === 1 ? '' : 's',
            $review->overrides(),
            count($review->skipped),
        ));
        if ($review->schemesFrom !== null) {
            $this->write(sprintf('  Schemes from %s, default %s:', $review->schemesFrom, $review->default));
            foreach ($review->schemes as $s) {
                $this->write(sprintf('    %-20s %-24s %s', $s['name'], $s['label'], $s['default'] ? 'default' : $s['overrides'] . ' override' . ($s['overrides'] === 1 ? '' : 's')));
            }
        } else {
            $this->write('  No modes: the tokens are read as they are, without schemes.');
        }
        foreach ($review->groups as $g) {
            if ($g['role'] === 'fixed' && count($g['modes']) > 1) {
                $this->write(sprintf('  %s uses %s.', $g['name'], $g['using']));
            }
        }
        if ($review->leftOut !== []) {
            $this->write('');
            $this->write('Left out (other groups\' modes):');
            foreach ($review->leftOut as $l) {
                $this->write(sprintf('  %s: %s, %d token%s differ%s from %s', $l['group'], $l['mode'], $l['differing'], $l['differing'] === 1 ? '' : 's', $l['differing'] === 1 ? 's' : '', $l['using']));
            }
        }
        if ($review->skipped !== []) {
            $this->write('');
            $this->write('Skipped (not imported):');
            foreach ($review->skipped as $s) {
                $this->write('  ' . $s['message']);
            }
        }
        if ($review->warnings !== []) {
            $this->write('');
            $this->write('Warnings:');
            foreach ($review->warnings as $w) {
                $this->write('  ' . $w['message']);
            }
        }
        if ($review->inference !== null) {
            $this->printInference($review->inference);
        }
        if ($review->extras !== null) {
            $this->printExtras($review);
        }
    }

    private function printExtras(ModeReview $review): void
    {
        $this->write('');
        $conflicts = count($review->extrasConflicts());
        $this->write(sprintf('From the extras file %s%s:', $review->extras['file'], $conflicts === 0 ? '' : sprintf(' (%d left out)', $conflicts)));
        foreach ($review->extras['lines'] as $l) {
            if ($l['kind'] === 'pair') {
                continue;
            }
            $what = match ($l['kind']) {
                'file' => 'the file',
                'scheme' => 'scheme ' . $l['target'] . (isset($l['detail']) ? ' "' . $l['detail'] . '"' : ''),
                default => $l['kind'] . ' ' . $l['target'],
            };
            $this->write(sprintf('  %s %s: %s%s', $l['status'] === 'added' ? '+' : '!', $what, implode(', ', $l['added']), $l['status'] === 'added' ? '' : ' — ' . $l['message']));
        }
        $pairs = $review->extrasOf('pair');
        if ($pairs !== [] || $review->inference?->supplied !== []) {
            $written = array_filter($pairs, fn ($p) => $p['status'] === 'added');
            $failing = array_filter($written, fn ($p) => ($p['pass'] ?? false) === false);
            $this->write(sprintf('  + contrast pairs: %d written instead of inferred: %d pass, %d fail in at least one scheme', count($written), count($written) - count($failing), count($failing)));
            foreach ($pairs as $p) {
                if ($p['status'] !== 'added') {
                    $this->write(sprintf('    ! %s on %s: %s', $p['fg'], $p['bg'], $p['message']));
                } elseif (($p['pass'] ?? false) === false) {
                    $this->write(sprintf('    %s on %s (%s): %s:1 in %s, needs %s:1', $p['fg'], $p['bg'], $p['rule'], self::ratio($p['ratio'] ?? null), $p['scheme'] ?? '?', self::ratio($p['required'] ?? null)));
                }
            }
        }
    }

    private const KIND_NAMES = [
        InferenceOptions::LABEL => ['Labels', '--no-labels'],
        InferenceOptions::TIER => ['Tiers', '--no-tiers'],
        InferenceOptions::PAIR => ['Contrast pairs', '--no-pairs'],
        InferenceOptions::DERIVE => ['Derive rules', '--no-derive'],
    ];

    private function printInference(InferenceResult $inference): void
    {
        $this->write('');
        $this->write('Inferred:');
        foreach (self::KIND_NAMES as $kind => [$label, $flag]) {
            $proposals = $inference->of($kind);
            if (isset($inference->supplied[$kind])) {
                $this->write(sprintf('  %-15s from %s, not inferred (below)', $label, $inference->supplied[$kind]));
                continue;
            }
            if (! ($inference->enabled[$kind] ?? false)) {
                $this->write(sprintf('  %-15s off (%s): %d not written', $label, $flag, count($proposals)));
                continue;
            }
            $applied = $inference->applied($kind);
            $line = match ($kind) {
                InferenceOptions::LABEL => sprintf('%d written', $applied),
                InferenceOptions::TIER => sprintf('%d token%s: %s', array_sum($inference->tiers), array_sum($inference->tiers) === 1 ? '' : 's', implode(', ', array_map(fn ($t, $n) => "{$n} {$t}", array_keys($inference->tiers), $inference->tiers)) ?: 'none'),
                InferenceOptions::PAIR => (function () use ($proposals, $applied): string {
                    $written = array_filter($proposals, fn (Proposal $p) => $p->accepted);
                    $failing = count(array_filter($written, fn (Proposal $p) => ($p->detail['pass'] ?? false) === false));

                    return sprintf('%d written: %d pass, %d fail in at least one scheme', $applied, $applied - $failing, $failing);
                })(),
                default => sprintf('%d written%s', $applied, $inference->mixTarget !== null ? sprintf(', mixing toward %s%s', $inference->mixTarget, $inference->mixTargetCreated ? ' (added: black or white per scheme)' : '') : ''),
            };
            $this->write(sprintf('  %-15s %s', $label, $line));
            if ($kind === InferenceOptions::TIER && $inference->tierReasons !== []) {
                $this->write('    ' . implode(', ', array_map(fn ($code, $n) => $n . ' ' . (TierInference::REASONS[$code] ?? $code), array_keys($inference->tierReasons), $inference->tierReasons)));
            }
        }
        foreach ($inference->of(InferenceOptions::DERIVE) as $p) {
            if ($p->accepted && $inference->enabled[InferenceOptions::DERIVE]) {
                $this->write(sprintf('    %s: %s', $p->target, $p->reason));
            }
        }
        $failing = array_filter($inference->of(InferenceOptions::PAIR), fn (Proposal $p) => $p->accepted && ($p->detail['pass'] ?? false) === false);
        if ($failing !== [] && $inference->enabled[InferenceOptions::PAIR]) {
            $this->write('  Failing pairs (written, so variflow/verify flags them):');
            foreach (array_slice($failing, 0, 20) as $p) {
                $this->write(sprintf('    %s on %s (%s): %s:1 in %s, needs %s:1', $p->value['fg'], $p->value['bg'], $p->value['rule'], self::ratio($p->detail['ratio'] ?? null), $p->detail['scheme'] ?? '?', self::ratio($p->detail['required'] ?? null)));
            }
            if (count($failing) > 20) {
                $this->write(sprintf('    and %d more (--json lists them all)', count($failing) - 20));
            }
        }

        $not = array_filter($inference->notInferred, fn ($n) => $inference->enabled[$n['kind']] ?? false);
        if ($not !== []) {
            $this->write('');
            $this->write('Not inferred (left as they are):');
            foreach (self::KIND_NAMES as $kind => [$label]) {
                $mine = array_filter($not, fn ($n) => $n['kind'] === $kind);
                if ($mine !== []) {
                    $this->write('  ' . $label . ':');
                }
                foreach ($mine as $n) {
                    $this->write(sprintf('    %s%s', $n['target'] === '' ? '' : $n['target'] . ': ', $n['reason']));
                }
            }
        }
    }

    private static function ratio(mixed $value): string
    {
        return is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') : '?';
    }

    private function printChoices(ModeReview $review): void
    {
        $this->error($review->problems[0] ?? 'Choose how to import this export.');
        $this->write('');
        $this->write(sprintf('%s, %d file%s. Mode groups:', self::formatName($review->format), count($review->files), count($review->files) === 1 ? '' : 's'));
        foreach ($review->groups as $g) {
            $this->write(sprintf('  %s: %s', $g['name'], implode(', ', $g['modes'])));
        }
        $this->write('');
        $this->write('Nothing was written. Run it again with your choice, for example:');
        $group = $review->schemesFrom ?? (array_values(array_filter($review->groups, fn ($g) => count($g['modes']) > 1))[0]['name'] ?? null);
        $modes = [];
        foreach ($review->groups as $g) {
            if ($g['name'] === $group) {
                $modes = $g['modes'];
            }
        }
        $this->write(sprintf(
            '  php craft variflow/import-tokens %s --schemes-from=%s --default=%s',
            implode(' ', array_map('escapeshellarg', $this->paths())),
            escapeshellarg((string) $group),
            escapeshellarg((string) ($modes[0] ?? '<mode>')),
        ));
    }

    private static function formatName(string $format): string
    {
        return match ($format) {
            'tokens-studio' => 'Tokens Studio export',
            'dtcg-resolver' => 'DTCG resolver document',
            default => 'DTCG export',
        };
    }

    /** @return list<string> the files and folders named (the positional arguments) */
    private function paths(): array
    {
        $out = [];
        // The console request's positional values start with the route itself.
        foreach (array_slice(Craft::$app->getRequest()->getParams(), 1, null, true) as $key => $value) {
            if (is_int($key) && is_string($value) && $value !== '' && ! str_starts_with($value, '-')) {
                $out[] = $value;
            }
        }

        return $out;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * "Dark.tokens.json:Dark" → [file => mode]; the last ":" splits, so file names may hold one.
     *
     * @param array|string $values
     * @return array<string, string>|null null after an error
     */
    private function pairs(string $option, mixed $values): ?array
    {
        $out = [];
        foreach (is_array($values) ? $values : explode(',', (string) $values) as $pair) {
            $pair = trim((string) $pair);
            if ($pair === '') {
                continue;
            }
            $at = strrpos($pair, ':');
            if ($at === false || $at === 0) {
                $this->error(sprintf('%s needs <name>:<mode>, e.g. %s=Light.tokens.json:Light.', $option, $option));

                return null;
            }
            $out[trim(substr($pair, 0, $at))] = trim(substr($pair, $at + 1));
        }

        return $out;
    }
}
