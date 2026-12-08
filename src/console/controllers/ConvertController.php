<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Platform\Convert\Conversion;
use BisonDigital\Variflow\Platform\Convert\ConversionPlan;
use BisonDigital\Variflow\Platform\Convert\ConvertOptions;
use BisonDigital\Variflow\Platform\Convert\ConvertRefused;
use BisonDigital\Variflow\Platform\Convert\ConvertService;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use Craft;

/**
 * Convert a Plain Text, Dropdown, Radio Buttons or Color field to a Variflow Token field, mapping
 * every stored value onto a token (EE's variflow:convert, Phase C4b).
 *
 *   php craft variflow/convert <field handle> [--settings=<json file>] [--map=<json file>]
 *     [--accept-medium] [--keep-raw] [--dry-run] [--json] [--site=<handle|id>] | --resume=<id> | --list
 *
 * Exact and High matches map on their own; Medium needs --accept-medium (or --map); outliers
 * become the field default unless --map names a token, or --keep-raw keeps them. Converting
 * switches the field's type (project config), so it's refused when admin changes are off; the
 * review and --dry-run always work. Exit codes: 0 done or dry run · 1 refused · 2 a problem.
 */
class ConvertController extends SiteController
{
    /** @var string|null A JSON file of Variflow settings ({"variflow_mode": "token", …}). Default: the review's suggestion. */
    public $settings;

    /** @var string|null A JSON file mapping stored values: {"#FBFAF7": "color.surface.default", "#ff0000": "", "x": "keep"}. */
    public $map;

    /** @var bool Map medium-confidence values to their nearest token. */
    public $acceptMedium = false;

    /** @var bool Keep outliers as their raw values instead of the field default. */
    public $keepRaw = false;

    /** @var bool Show what would change, and write nothing. */
    public $dryRun = false;

    /** @var string|null Finish an interrupted conversion by its ID. */
    public $resume;

    /** @var bool List past conversions. */
    public $list = false;

    /** @var string|null Testing: stop after this many batches. */
    public $stopAfter;

    /** @var string|null Testing: entries per batch. */
    public $batch;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'json', 'settings', 'map', 'acceptMedium', 'keepRaw', 'dryRun', 'resume', 'list', 'stopAfter', 'batch']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun', 'l' => 'list']);
    }

    /** Convert a field's stored values to tokens. */
    public function actionIndex(string $field = ''): int
    {
        $site = $this->selectedSites(false)[0];
        $raw = [
            'settings' => $this->settings ?? false,
            'map' => $this->map ?? false,
            'accept-medium' => (bool) $this->acceptMedium,
            'keep-raw' => (bool) $this->keepRaw,
            'dry-run' => (bool) $this->dryRun,
            'json' => (bool) $this->json,
            'resume' => $this->resume ?? false,
            'list' => (bool) $this->list,
            'stop-after' => $this->stopAfter ?? false,
            'batch' => $this->batch ?? false,
        ];
        try {
            $options = ConvertOptions::parse($field === '' ? null : $field, $raw, fn (string $path) => self::read($path));
        } catch (\InvalidArgumentException $e) {
            $this->error(str_replace('variflow:convert <field short name>, or <grid field>:<column name> for a Grid column', 'php craft variflow/convert <field handle>', $e->getMessage()));
            exit(ConvertOptions::EXIT_PROBLEM);
        }
        $plugin = $this->plugin();
        $service = $plugin->conversions->service();

        if ($options->list) {
            $this->listConversions($service, $site, $options->json);
        }
        if ($options->resume !== null) {
            if (! $plugin->conversions->allowed()) {
                $this->done($options, ['refused' => 'admin changes off'], ConvertOptions::EXIT_REFUSED, $plugin->conversions->refusedMessage());
            }
            $this->resume($service, $options);
        }

        $manifest = $this->manifest($site);
        try {
            $target = $service->target($site->siteId, (string) $options->target);
        } catch (ConvertRefused $e) {
            $this->error($e->getMessage());
            exit(ConvertOptions::exitFor($e));
        }
        $settings = $options->settings ?? $service->suggest($target, $manifest);
        $problems = $service->settingsProblems($settings, $manifest);
        if ($problems !== []) {
            $this->error('The Variflow settings can\'t be used: ' . implode(' ', $problems));
            exit(ConvertOptions::EXIT_PROBLEM);
        }

        $plan = $service->plan($target, $settings, $manifest, $options->decisions(), $options->keepRaw, $options->acceptMedium);
        $dry = $service->dryRun($plan);
        $out = ['target' => $target->key(), 'settings' => $settings->toArray(), 'rows' => self::rows($plan), 'summary' => $dry];

        if (! $options->json) {
            $this->printReview($plan, $settings, $dry, $options);
        }
        foreach ($plan->rows() as $row) {
            if ($row['error'] !== null) {
                $this->done($options, $out + ['refused' => $row['error']], ConvertOptions::EXIT_REFUSED, $row['error']);
            }
        }
        if ($options->dryRun) {
            $this->done($options, $out + ['dry_run' => true], ConvertOptions::EXIT_OK, 'Dry run: nothing was written.');
        }
        if (! $plugin->conversions->allowed()) {
            $this->done($options, $out + ['refused' => 'admin changes off'], ConvertOptions::EXIT_REFUSED, $plugin->conversions->refusedMessage());
        }

        try {
            $conversion = $service->convert($plan, $plan->hash(), 0, true, $options->stopAfter, $options->batch);
        } catch (ConvertRefused $e) {
            if ($e->reason === ConvertRefused::MEDIUM && ! $options->json) {
                $this->write();
                $this->write('Medium confidence (check these):');
                foreach ($plan->undecidedMediums() as $row) {
                    $this->write(sprintf('  %s → %s (%s)', $row['value'], $row['match']->ref, self::distance($row['match']->toArray())));
                }
            }
            $this->done($options, $out + ['refused' => $e->getMessage()], ConvertOptions::exitFor($e), $e->getMessage());
        }
        $this->reportConversion($conversion, $options, $out);
    }

    private function resume(ConvertService $service, ConvertOptions $options): never
    {
        try {
            $conversion = $service->resume((int) $options->resume, $options->stopAfter, $options->batch);
        } catch (ConvertRefused $e) {
            $this->done($options, ['refused' => $e->getMessage()], ConvertOptions::exitFor($e), $e->getMessage());
        }
        $this->reportConversion($conversion, $options, []);
    }

    /** @param array<string, mixed> $out */
    private function reportConversion(Conversion $c, ConvertOptions $options, array $out): never
    {
        $out['conversion'] = ['id' => $c->id, 'status' => $c->status, 'counts' => $c->counts, 'note' => $c->note];
        if ($c->status === Conversion::FAILED) {
            $this->done($options, $out, ConvertOptions::EXIT_PROBLEM, sprintf('Conversion #%d stopped: %s Finish it with --resume=%d.', $c->id, $c->note, $c->id));
        }
        if ($c->status === Conversion::RUNNING) {
            $this->done($options, $out, ConvertOptions::EXIT_OK, sprintf('Conversion #%d stopped after the batches asked for. Finish it with --resume=%d.', $c->id, $c->id));
        }
        $message = sprintf(
            'Converted "%s" (#%d): %d cell%s in %d entr%s, %d revision%s saved%s.',
            $c->target,
            $c->id,
            $c->count('written'),
            $c->count('written') === 1 ? '' : 's',
            $c->count('entries'),
            $c->count('entries') === 1 ? 'y' : 'ies',
            $c->count('revisions'),
            $c->count('revisions') === 1 ? '' : 's',
            $c->count('skipped') > 0 ? sprintf(', %d skipped because they changed during the run', $c->count('skipped')) : '',
        );
        if (! $options->json && ($c->counts['unversioned'] ?? []) !== []) {
            $this->write('No revisions in (versioning off): ' . implode(', ', (array) $c->counts['unversioned']));
        }
        $this->done($options, $out, ConvertOptions::EXIT_OK, $message . sprintf(' Undo with: php craft variflow/convert-undo %d', $c->id));
    }

    private function listConversions(ConvertService $service, SiteConfig $site, bool $json): never
    {
        $list = $service->recent($site->siteId);
        if ($json) {
            $this->stdout(json_encode(array_map(fn (Conversion $c) => ['id' => $c->id, 'target' => $c->target, 'status' => $c->status, 'counts' => $c->counts, 'created_at' => $c->createdAt->format(DATE_ATOM)], $list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            exit(ConvertOptions::EXIT_OK);
        }
        if ($list === []) {
            $this->write('No conversions yet.');
        }
        foreach ($list as $c) {
            $this->write(sprintf('#%d  %s  %s  %s  %d cells, %d entries', $c->id, $c->createdAt->format('Y-m-d H:i'), str_pad($c->status, 8), $c->target, $c->count('written'), $c->count('entries')));
        }
        exit(ConvertOptions::EXIT_OK);
    }

    /** @param array<string, mixed> $dry */
    private function printReview(ConversionPlan $plan, FieldSettings $settings, array $dry, ConvertOptions $options): void
    {
        $t = $plan->target;
        $this->write(sprintf('%s (%s, %s) → Variflow Token', $t->label(), $t->key(), $t->typeLabel()));
        $this->write(sprintf('  Settings: %s', json_encode(array_filter($settings->toArray(), fn ($v) => $v !== [] && $v !== ''), JSON_UNESCAPED_SLASHES)));
        $this->write(sprintf('  Templates keep %s; it now outputs var(--…). Use %s for the literal value.', $t->tag(), $t->valueTag()));
        $this->write();
        foreach ($plan->rows() as $row) {
            $m = $row['match'];
            $to = match ($row['mapTo']) {
                '' => 'field default',
                ConversionPlan::KEEP_RAW => 'keep raw value',
                default => $row['mapTo'],
            };
            $this->write(sprintf(
                '  %-24s %5d  %-12s %-28s → %s%s',
                $row['value'] === '' ? '(empty)' : mb_strimwidth($row['value'], 0, 24, '…'),
                $row['cells'],
                $m->confidence . ($m->confidence === 'medium' ? ' (check)' : ''),
                ($m->ref ?? '—') . (self::distance($m->toArray()) !== '' ? ' ' . self::distance($m->toArray()) : ''),
                $to,
                $row['error'] !== null ? '  ✗ ' . $row['error'] : '',
            ));
        }
        $this->write();
        $this->write(sprintf(
            '%d distinct values → %d tokens · %d cells to write in %d entries · %d revisions',
            $dry['values'],
            $dry['tokens'],
            $dry['writes'],
            $dry['write_entries'],
            $dry['revisions'],
        ));
        if ($dry['unversioned'] !== []) {
            $this->write('  Revisions are off in: ' . implode(', ', $dry['unversioned']) . ' (no revisions there).');
        }
        if ($dry['outliers'] > 0) {
            $this->write(sprintf('  %d outlier value(s) in %d entries become %s.', $dry['outliers'], $dry['outlier_entries'], $options->keepRaw ? 'raw values (unresolved for editors)' : 'the field default'));
        }
    }

    /** @param array<string, mixed> $out */
    private function done(ConvertOptions $options, array $out, int $code, string $message): never
    {
        if ($options->json) {
            $this->stdout(json_encode($out + ['message' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        } else {
            $this->write();
            $code === ConvertOptions::EXIT_OK ? $this->info($message) : $this->error($message);
        }
        exit($code);
    }

    private function manifest(SiteConfig $site): ManifestView
    {
        $manifest = $this->plugin()->builds->live($site)->manifest();
        if ($manifest === null) {
            $this->error('There\'s no live build, so there are no tokens to convert to. Run php craft variflow/build first.');
            exit(ConvertOptions::EXIT_PROBLEM);
        }

        return new ManifestView($manifest);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(ConversionPlan $plan): array
    {
        return array_map(fn ($r) => ['value' => $r['value'], 'cells' => $r['cells'], 'entries' => $r['entries'], 'match' => $r['match']->toArray(), 'map_to' => $r['mapTo'] === ConversionPlan::KEEP_RAW ? 'keep' : $r['mapTo'], 'error' => $r['error']], $plan->rows());
    }

    /** @param array<string, mixed> $m */
    private static function distance(array $m): string
    {
        return match ($m['unit']) {
            'deltaE' => $m['distance'] > 0 ? sprintf('ΔE %.1f', $m['distance']) : '',
            'px' => $m['distance'] > 0 ? sprintf('%spx off', rtrim(rtrim(sprintf('%.2f', $m['distance']), '0'), '.')) : '',
            default => '',
        };
    }

    private static function read(string $path): ?string
    {
        $root = rtrim(Craft::getAlias('@root'), '/');
        $file = str_starts_with($path, '/') ? $path : (is_file($path) ? $path : $root . '/' . $path);
        $text = is_file($file) && is_readable($file) ? file_get_contents($file) : false;

        return $text === false ? null : $text;
    }
}
