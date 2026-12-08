<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Build\ReportFormatter;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use craft\console\Controller;
use craft\helpers\Console;

/**
 * Shared --site handling and output for Variflow's commands, as the EE add-on's SiteCommand: the
 * same messages and exit codes (0 ok, 1 errors in the token file, 2 configuration or file
 * problems).
 */
abstract class SiteController extends Controller
{
    /** @var string|null Site handle or ID, or "all" where the command allows it (default: the primary site). */
    public $site;

    /** @var bool Print the result as JSON. */
    public $json = false;

    /** @var bool List each framework map rule that was skipped. */
    public $verbose = false;

    public $defaultAction = 'index';

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['s' => 'site', 'j' => 'json', 'v' => 'verbose']);
    }

    protected function plugin(): Plugin
    {
        return Plugin::getInstance();
    }

    /** @return list<SiteConfig> */
    protected function selectedSites(bool $allowAll): array
    {
        $configs = $this->plugin()->siteConfigs;
        $site = $this->site;
        try {
            if ($site === null || $site === '' || $site === true) {
                return [$configs->primary()];
            }
            if ($site === 'all') {
                if (! $allowAll) {
                    $this->fail('--site=all isn\'t available for this command; name one site.');
                }

                return array_values(array_map(fn ($id) => $configs->forSite($id), array_keys($configs->sites())));
            }

            return [$configs->forSite((string) $site)];
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            exit(BuildResult::EXIT_PROBLEM);
        }
    }

    /**
     * @param list<array{0: BuildResult, 1: SiteConfig}> $results
     * @param list<string> $notes printed after each site's report (not in JSON)
     */
    protected function finish(array $results, bool $json, array $notes = []): int
    {
        $code = 0;
        $out = [];
        foreach ($results as [$result, $site]) {
            $code = max($code, $result->exitCode);
            if ($json) {
                $out[] = $result->toArray();
                continue;
            }
            foreach ((new ReportFormatter(20, (bool) $this->verbose))->lines($result, $site) as $i => $line) {
                $i === 0 && ! $result->ok() ? $this->error($line) : $this->write($line);
            }
            foreach ($notes as $note) {
                $this->write($note);
            }
        }
        if ($json) {
            $this->stdout(json_encode(count($out) === 1 ? $out[0] : $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }

        return $code;
    }

    protected function write(string $line = ''): void
    {
        $this->stdout($line . "\n");
    }

    protected function info(string $line): void
    {
        $this->stdout($line . "\n", Console::FG_GREEN);
    }

    protected function error(string $line): void
    {
        $this->stdout($line . "\n", Console::FG_RED);
    }

    /** Print to stderr and stop with exit code 1, as EE's Cli::fail(). */
    protected function fail(string $message): never
    {
        $this->stderr($message . "\n", Console::FG_RED);
        exit(1);
    }
}
