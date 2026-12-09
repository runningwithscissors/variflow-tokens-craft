<?php

namespace BisonDigital\Variflow\Platform\Build;

use BisonDigital\Variflow\Core\Compile\CompileOptions;
use BisonDigital\Variflow\Core\Compile\CompileRefused;
use BisonDigital\Variflow\Core\Compile\FrameworkMap;
use BisonDigital\Variflow\Core\Compile\MapPlanner;
use BisonDigital\Variflow\Core\Compile\TailwindTheme;
use BisonDigital\Variflow\Core\Diff\Diff;
use BisonDigital\Variflow\Core\Exception\InvalidTokenFile;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Usage\UsageProvider;
use BisonDigital\Variflow\Core\Validate\Issue;
use BisonDigital\Variflow\Core\Validate\ValidateOptions;
use BisonDigital\Variflow\Core\Validate\ValidationReport;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Assets\AssetFileCheck;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\TokenSources;
use BisonDigital\Variflow\Platform\Support\Clock;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * The build pipeline: read → load → validate (with real usage) → diff against live → compile →
 * write hashed files (and, with a grid, the layout stylesheet) → publish → prune old files → fire
 * the publish hook.
 *
 * A failed or interrupted build never changes the live build or touches its files.
 * Builds are never licence-gated: an unlicensed site must still get its CSS.
 */
final class BuildService
{
    /** @var \Closure(BuildRecord): void|null */
    private ?\Closure $onPublished;

    /** @var list<array<string, mixed>> map coverage from the last run (MapPlan::summary()) */
    private array $maps = [];

    public function __construct(
        private readonly Variflow $core,
        private readonly BuildStore $store,
        private readonly FileStore $files,
        private readonly BuildLock $lock,
        private readonly Clock $clock,
        ?callable $onPublished = null,
        // Tests may fix the retention; otherwise each site's keep_builds decides.
        private readonly ?Retention $retention = null,
    ) {
        $this->onPublished = $onPublished === null ? null : \Closure::fromCallable($onPublished);
    }

    /**
     * The same hash for the same files, whichever way they're read. Without an assets file it's
     * the hash earlier versions recorded, so adding this changed no live build.
     */
    public static function fileHash(?string $base, string $site, ?string $assets = null): string
    {
        return hash('sha256', ($base ?? '') . "\0" . $site . ($assets === null ? '' : "\0assets\0" . $assets));
    }

    public function build(SiteConfig $site, UsageProvider $usage, string $trigger = 'cli', bool $force = false): BuildResult
    {
        return $this->locked($site, fn () => $this->run($site, $usage, $trigger, $force, false)->withMaps($this->maps));
    }

    /** Validate and diff without writing anything. */
    public function verify(SiteConfig $site, UsageProvider $usage): BuildResult
    {
        return $this->run($site, $usage, 'cli', false, true)->withMaps($this->maps);
    }

    /**
     * @param int|string $target a build ID, or "previous": the newest earlier build whose CSS
     *                           differs from the live build's (a forced rebuild or a rebuild
     *                           after an undo can leave identical builds next to each other)
     */
    public function rollback(SiteConfig $site, int|string $target): BuildResult
    {
        return $this->locked($site, function () use ($site, $target): BuildResult {
            $live = $this->store->live($site->siteId);
            $build = $target === 'previous' ? $this->previous($site, $live) : $this->store->find((int) $target);
            $refuse = fn (string $why) => BuildResult::problem($site->shortName, $why);

            if ($build === null) {
                return $refuse($target === 'previous' ? 'There is no earlier build to roll back to.' : "Build #{$target} doesn't exist.");
            }
            if ($build->siteId !== $site->siteId) {
                return $refuse("Build #{$build->id} belongs to another site.");
            }
            if ($build->status === BuildRecord::FAILED) {
                return $refuse("Build #{$build->id} failed, so it has no CSS to publish.");
            }
            if ($build->status === BuildRecord::LIVE) {
                return $refuse("Build #{$build->id} is already live.");
            }
            if (! $build->hasFiles() || ! $this->files->exists($site->path((string) $build->cssFile))) {
                return $refuse("Build #{$build->id}'s files have been removed by retention, so it can't be republished.");
            }

            $this->store->makeLive($site->siteId, (int) $build->id);
            $now = $this->store->find((int) $build->id) ?? $build;
            $this->published($now);
            $tailwind = $this->tailwind($site, $this->files->read($site->path((string) $now->manifestFile)));

            return new BuildResult(
                BuildResult::ROLLED_BACK,
                $site->shortName,
                $now,
                messages: [sprintf('%s is live again%s.', $now->label(), $live === null ? '' : sprintf(' (replacing #%d)', $live->id)), ...$tailwind],
                cssUrl: $site->url((string) $now->cssFile),
            );
        });
    }

    /** @return list<BuildRecord> newest first */
    public function history(SiteConfig $site, int $limit = 50): array
    {
        return $this->store->history($site->siteId, $limit);
    }

    // -- pipeline ------------------------------------------------------------------------------

    private function run(SiteConfig $site, UsageProvider $usage, string $trigger, bool $force, bool $verifyOnly): BuildResult
    {
        $this->maps = [];
        if ($site->problems !== []) {
            return BuildResult::problem($site->shortName, 'Configuration problem: ' . implode(' ', $site->problems));
        }

        // 1. Read.
        $missing = [];
        $siteJson = $this->files->read($site->tokensFile);
        if ($siteJson === null) {
            $missing[] = $site->tokensFile;
        }
        $baseJson = null;
        if ($site->baseTokensFile !== null) {
            $baseJson = $this->files->read($site->baseTokensFile);
            if ($baseJson === null) {
                $missing[] = $site->baseTokensFile;
            }
        }
        $maps = [];
        foreach ($site->maps as $mapFile) {
            $map = $this->files->read($mapFile);
            if ($map === null) {
                $missing[] = $mapFile;
            } else {
                $maps[] = $map;
            }
        }
        if ($missing !== []) {
            $report = new ValidationReport(array_map(
                fn ($path) => Issue::error('file_missing', sprintf('Can\'t read %s.', $path), ['path' => $path]),
                $missing,
            ));
            $record = $verifyOnly ? null : $this->fail($site, '', $report, null, $trigger);

            return new BuildResult(BuildResult::PROBLEM, $site->shortName, $record, $report, messages: ['A token file is missing or unreadable.'], exitCode: BuildResult::EXIT_PROBLEM);
        }

        // The assets file (1.4.0) is optional: the Assets page creates it on its first save.
        $sources = new TokenSources((string) $siteJson, $baseJson, $this->files->read($site->assetsFile()));
        $fileHash = $sources->hash();

        // 2. Load.
        try {
            $set = $sources->load($this->core);
        } catch (InvalidTokenFile $e) {
            $record = $verifyOnly ? null : $this->fail($site, $fileHash, $e->report, null, $trigger);

            return new BuildResult($verifyOnly ? BuildResult::VERIFIED : BuildResult::FAILED, $site->shortName, $record, $e->report, messages: [($record === null ? '' : $record->label() . ' failed: ') . $e->getMessage()], exitCode: BuildResult::EXIT_ERRORS);
        }

        // Which rules of each framework map apply, for the coverage line.
        $planner = new MapPlanner();
        foreach ($maps as $json) {
            try {
                $this->maps[] = $planner->plan($set, FrameworkMap::parse($json))->summary();
            } catch (\InvalidArgumentException) {
                // map_invalid is reported by validation.
            }
        }

        // 3. Validate against real usage. 4. Diff against the live build.
        $options = new ValidateOptions($site->contrastStrict, $maps);
        $report = $this->core->validate($set, $usage, $site->prefix, $options);
        // Asset files (1.4.0) live under the webroot, which only the platform knows.
        $assetIssues = (new AssetFileCheck($this->files))->check($set, $site);
        if ($assetIssues !== []) {
            $report = new ValidationReport([...$report->issues, ...$assetIssues]);
        }
        $live = $this->store->live($site->siteId);
        $diff = $this->diffAgainst($live, $site, $set, $usage);

        if ($report->hasErrors()) {
            $record = $verifyOnly ? null : $this->fail($site, $fileHash, $report, $diff, $trigger);
            $count = count($report->errors());

            return new BuildResult(
                $verifyOnly ? BuildResult::VERIFIED : BuildResult::FAILED,
                $site->shortName,
                $record,
                $report,
                $diff,
                [sprintf('%s%d error%s; %s', $record === null ? '' : $record->label() . ' failed: ', $count, $count === 1 ? '' : 's', $verifyOnly ? 'a build would fail.' : 'nothing was published. The live build is unchanged.')],
                exitCode: BuildResult::EXIT_ERRORS,
            );
        }
        if ($verifyOnly) {
            return new BuildResult(BuildResult::VERIFIED, $site->shortName, null, $report, $diff, ['No errors; a build would publish.']);
        }

        // 5. Compile.
        try {
            $compiled = $this->core->compile($set, new CompileOptions($site->prefix, false, $maps, $site->contrastStrict, $site->reducedMotion));
        } catch (CompileRefused $e) {
            $record = $this->fail($site, $fileHash, $e->report, $diff, $trigger);

            return new BuildResult(BuildResult::FAILED, $site->shortName, $record, $e->report, $diff, [$record->label() . ' failed: ' . $e->getMessage()], exitCode: BuildResult::EXIT_ERRORS);
        }

        $source = $sources->snapshot();
        if ($live !== null && ! $force && $live->cssHash() === $compiled->hash) {
            // The live build's files can go missing (a deploy that wipes the output folder). The
            // output is identical, so writing them back restores the live build as it was.
            $missing = ! $this->files->exists($site->path((string) $live->cssFile)) || ! $this->files->exists($site->path((string) $live->manifestFile))
                || ($compiled->layoutFileName !== null && ! $this->files->exists($site->path($compiled->layoutFileName)))
                || ($compiled->motionFileName !== null && ! $this->files->exists($site->path($compiled->motionFileName)))
                || ($compiled->motionScriptFileName !== null && ! $this->files->exists($site->path($compiled->motionScriptFileName)));
            $message = sprintf('Unchanged: the output matches live %s. Nothing published.', lcfirst($live->label()));
            if ($missing) {
                try {
                    $this->writeFiles($site, $compiled, $source);
                } catch (\RuntimeException $e) {
                    return BuildResult::problem($site->shortName, 'The live build\'s files are missing and couldn\'t be written again: ' . $e->getMessage(), $report);
                }
                $message = sprintf('Unchanged: the output matches live %s. Its files were missing from the output folder; wrote them again.', lcfirst($live->label()));
            }

            return new BuildResult(BuildResult::UNCHANGED, $site->shortName, $live, $report, $diff, [$message, ...$this->tailwind($site, $compiled->manifestJson)], $site->url((string) $live->cssFile), $compiled->notes);
        }

        // 6. Write. A write failure leaves the live build alone.
        try {
            $this->writeFiles($site, $compiled, $source);
        } catch (\RuntimeException $e) {
            return BuildResult::problem($site->shortName, 'Couldn\'t write the build files: ' . $e->getMessage(), $report);
        }

        // 7. Publish.
        $record = new BuildRecord(null, $site->siteId, $fileHash, BuildRecord::LIVE, $compiled->cssFileName, $compiled->manifestFileName, self::json($report->toArray()), $diff === null ? null : self::json($diff->toArray()), $trigger, $this->clock->now());
        $id = $this->store->publish($record);
        $record = $this->store->find($id) ?? $record->with(['id' => $id]);

        // 8. Prune. 9. Hook.
        $this->prune($site);
        $this->published($record);
        $tailwind = $this->tailwind($site, $compiled->manifestJson);

        $warnings = count($report->warnings());

        return new BuildResult(
            BuildResult::PUBLISHED,
            $site->shortName,
            $record,
            $report,
            $diff,
            [sprintf('Published %s%s.', lcfirst($record->label()), $warnings === 0 ? '' : sprintf(', with %d warning%s', $warnings, $warnings === 1 ? '' : 's')), ...$tailwind],
            $site->url($compiled->cssFileName),
            $compiled->notes,
        );
    }

    /** The build's files: CSS, manifest, source and, with a grid, the layout stylesheet; with motion presets, the motion stylesheet and script (1.5.0). */
    private function writeFiles(SiteConfig $site, \BisonDigital\Variflow\Core\Compile\CompileResult $compiled, string $source): void
    {
        $this->files->write($site->path($compiled->cssFileName), $compiled->css);
        $this->files->write($site->path($compiled->manifestFileName), $compiled->manifestJson);
        // The sources a hash was built from: two different sets of files can compile to the same
        // CSS (a reformatted token file, an assets file emptied), so this one may be replaced.
        $this->files->replace($site->path('tokens.' . $compiled->hash . '.source.json'), $source);
        if ($compiled->layoutCss !== null && $compiled->layoutFileName !== null) {
            $this->files->write($site->path($compiled->layoutFileName), $compiled->layoutCss);
        }
        if ($compiled->motionCss !== null && $compiled->motionFileName !== null && $compiled->motionScriptFileName !== null) {
            $this->files->write($site->path($compiled->motionFileName), $compiled->motionCss);
            $this->files->write($site->path($compiled->motionScriptFileName), (string) $compiled->motionJs);
        }
    }

    /**
     * The Tailwind CSS v4 theme for the live build, written to the site's Tailwind file when it set
     * one and the file differs. Runs after publishing, so a failure is reported, not a failed build.
     *
     * @return list<string> what happened, for the build's messages; nothing when there's nothing to say
     */
    private function tailwind(SiteConfig $site, ?string $manifestJson): array
    {
        if ($site->tailwindFile === null) {
            return [];
        }
        $manifest = $manifestJson === null ? null : json_decode($manifestJson, true);
        if (! is_array($manifest)) {
            return ['Couldn\'t write the Tailwind theme: the build\'s manifest is missing.'];
        }
        $css = (new TailwindTheme($manifest))->css($site->tailwindReplace);
        if ($this->files->read($site->tailwindFile) === $css) {
            return [];
        }
        try {
            $this->files->replace($site->tailwindFile, $css);
        } catch (\RuntimeException $e) {
            return ['Couldn\'t write the Tailwind theme: ' . $e->getMessage()];
        }

        return [sprintf('Wrote the Tailwind theme to %s.', $site->tailwindFile)];
    }

    private function diffAgainst(?BuildRecord $live, SiteConfig $site, TokenSet $set, UsageProvider $usage): ?Diff
    {
        $sourceFile = $live?->sourceFile();
        $sources = TokenSources::fromSnapshot($sourceFile === null ? null : $this->files->read($site->path($sourceFile)));
        if ($sources === null) {
            return null;
        }
        try {
            $previous = $sources->load($this->core);
        } catch (InvalidTokenFile) {
            return null;
        }

        return $this->core->diff($previous, $set, $usage);
    }

    private function fail(SiteConfig $site, string $fileHash, ValidationReport $report, ?Diff $diff, string $trigger): BuildRecord
    {
        $record = new BuildRecord(null, $site->siteId, $fileHash, BuildRecord::FAILED, null, null, self::json($report->toArray()), $diff === null ? null : self::json($diff->toArray()), $trigger, $this->clock->now());
        $id = $this->store->recordFailure($record);

        return $record->with(['id' => $id]);
    }

    private function prune(SiteConfig $site): void
    {
        $plan = ($this->retention ?? new Retention($site->keepBuilds))->plan($this->store->history($site->siteId, 1000));
        foreach ($plan['deleteFiles'] as $file) {
            $this->files->delete($site->path($file));
        }
        foreach ($plan['prune'] as $build) {
            $this->store->pruneFiles((int) $build->id);
        }
    }

    private function previous(SiteConfig $site, ?BuildRecord $live): ?BuildRecord
    {
        $liveCss = $live?->cssFile;
        foreach ($this->store->history($site->siteId, 1000) as $build) {
            if ($build->status === BuildRecord::SUPERSEDED && $build->hasFiles() && ($liveCss === null || $build->cssFile !== $liveCss)) {
                return $build;
            }
        }

        return null;
    }

    private function published(BuildRecord $record): void
    {
        if ($this->onPublished !== null) {
            ($this->onPublished)($record);
        }
    }

    /** @param \Closure(): BuildResult $fn */
    private function locked(SiteConfig $site, \Closure $fn): BuildResult
    {
        if (! $this->lock->acquire($site->siteId)) {
            return BuildResult::problem($site->shortName, sprintf('Another build for site "%s" is running. Try again when it finishes.', $site->shortName));
        }
        try {
            return $fn();
        } finally {
            $this->lock->release($site->siteId);
        }
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
