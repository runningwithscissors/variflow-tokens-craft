<?php

namespace BisonDigital\Variflow\Platform\Build;

use BisonDigital\Variflow\Core\Compile\MapPlan;
use BisonDigital\Variflow\Core\Validate\Issue;
use BisonDigital\Variflow\Platform\Site\SiteConfig;

/** Plain-text output for the CLI (and the CP's failure alert). */
final class ReportFormatter
{
    /** @param bool $verbose list each skipped map rule */
    public function __construct(private readonly int $maxWarnings = 20, private readonly bool $verbose = false)
    {
    }

    /** @return list<string> */
    public function lines(BuildResult $result, ?SiteConfig $site = null): array
    {
        $lines = [sprintf('[%s] %s', $result->site, implode(' ', $result->messages))];

        $report = $result->report;
        if ($report !== null) {
            foreach ($this->grouped($report->errors()) as $code => $issues) {
                $lines[] = sprintf('  Error · %s (%d)', $code, count($issues));
                foreach ($issues as $issue) {
                    $lines[] = '    ' . $issue->message . $this->where($issue, $site);
                }
            }
            // Skipped map rules are summed up in the coverage lines below, not listed one by one.
            $warnings = array_values(array_filter($report->warnings(), fn (Issue $i) => $i->code !== 'map_rule_skipped'));
            if ($warnings !== []) {
                $lines[] = sprintf('  %d warning%s', count($warnings), count($warnings) === 1 ? '' : 's');
                foreach (array_slice($warnings, 0, $this->maxWarnings) as $issue) {
                    $lines[] = '    ' . $issue->code . ': ' . $issue->message . $this->where($issue, $site);
                }
                if (count($warnings) > $this->maxWarnings) {
                    $lines[] = sprintf('    … and %d more (use --json for all)', count($warnings) - $this->maxWarnings);
                }
            }
        }

        foreach ($result->maps as $map) {
            $lines[] = '  Map: ' . MapPlan::line($map);
            if ($this->verbose) {
                foreach ($map['skipped'] as $skipped) {
                    $lines[] = sprintf('    skipped %s: %s', $skipped['selector'], $skipped['missing'] !== [] ? implode(', ', $skipped['missing']) . ' missing' : $skipped['reason']);
                }
            }
        }

        $diff = $result->diff;
        if ($diff !== null) {
            $summary = array_filter($diff->toArray()['summary'], fn ($n, $k) => $n > 0 && $k !== 'blocking', ARRAY_FILTER_USE_BOTH);
            $lines[] = '  Changes since live: ' . ($summary === [] ? 'none' : implode(', ', array_map(fn ($k, $n) => self::change((string) $k, (int) $n), array_keys($summary), $summary)));
            foreach ($diff->blocking as $blocking) {
                $lines[] = sprintf('    Blocking: %s is removed but used %d time%s', $blocking['reference'], $blocking['count'], $blocking['count'] === 1 ? '' : 's');
            }
        }
        foreach ($result->notes as $note) {
            $lines[] = '  Note: ' . $note;
        }
        if ($result->cssUrl !== null) {
            $lines[] = '  CSS: ' . $result->cssUrl;
        }

        return $lines;
    }

    /**
     * Builds as rollback --list shows them: the same build number, file hash and CSS file the
     * control panel shows.
     *
     * @param list<BuildRecord> $history @return array{0: list<string>, 1: list<list<string>>} headers and rows
     */
    public function historyTable(array $history): array
    {
        return [
            ['Build', 'Status', 'File', 'CSS', 'Trigger', 'Created (UTC)', 'Files'],
            array_map(fn (BuildRecord $b) => ['#' . $b->id, $b->status, $b->shortFileHash(), $b->cssFile ?? '-', $b->triggeredBy, $b->createdAt->format('Y-m-d H:i:s'), $b->hasFiles() ? 'kept' : '-'], $history),
        ];
    }

    /** One count of the diff summary in words: "2 removed", "1 variant removed". */
    private static function change(string $kind, int $n): string
    {
        $s = $n === 1 ? '' : 's';

        return match ($kind) {
            'aliasTarget' => "{$n} alias target{$s} changed",
            'schemeAdded' => "{$n} scheme{$s} added",
            'schemeRemoved' => "{$n} scheme{$s} removed",
            'schemeChanged' => "{$n} scheme{$s} changed",
            'variantAdded' => "{$n} variant{$s} added",
            'variantRemoved' => "{$n} variant{$s} removed",
            default => "{$n} {$kind}",
        };
    }

    /** @param list<Issue> $issues @return array<string, list<Issue>> */
    private function grouped(array $issues): array
    {
        $out = [];
        foreach ($issues as $issue) {
            $out[$issue->code][] = $issue;
        }

        return $out;
    }

    private function where(Issue $issue, ?SiteConfig $site): string
    {
        if ($issue->line === null) {
            return '';
        }
        $file = match ($issue->file?->value) {
            'base' => $site?->baseTokensFile !== null ? basename($site->baseTokensFile) : 'base',
            'site' => $site !== null ? basename($site->tokensFile) : 'site',
            'assets' => $site !== null ? basename($site->assetsFile()) : 'assets',
            default => null,
        };

        return $file === null ? " (line {$issue->line})" : " ({$file}:{$issue->line})";
    }
}
