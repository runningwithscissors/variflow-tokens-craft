<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Platform\Changes\CellLog;
use BisonDigital\Variflow\Platform\Changes\ContentWriter;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Usage\Location;
use BisonDigital\Variflow\Platform\Usage\UsageWriter;

/**
 * Rewrites stored references from one name to another, everywhere on a site.
 *
 * Locations are found from the field data at run time, never from counts taken when the change
 * was requested. Only values exactly equal to $from change. Entries are written a batch at a time,
 * each batch in its own transaction with its usage rows, and each entry gets a revision after
 * its batch commits (where versioning is on). Every write checks the cell still holds $from, so
 * running again after an interruption finishes the job and touches nothing twice.
 *
 * Values in other sources (Bloqs atoms) are rewritten the same way, but EE revisions don't hold
 * them: each one changed is written to the CellLog under the rewrite's ID, and undo() restores
 * them. Only entries whose channel fields changed get a revision.
 *
 * The same run updates the pickers' own settings (PickerSetting: explicit lists and defaults that
 * name $from), in one transaction after the content, each change logged for undo(). Filter-only
 * pickers that would stop offering the token are returned as warnings, never changed.
 */
final class RewriteRunner
{
    public const BATCH = 50;

    public function __construct(
        private readonly ContentWriter $writer,
        private readonly UsageWriter $usage,
        private readonly int $batch = self::BATCH,
        private readonly ?CellLog $log = null,
        private readonly ?PickerSettings $pickers = null,
    ) {
    }

    /**
     * $live (the live build) lets the run see tokens' tiers and types for the filter warnings;
     * without it settings still follow, with no warnings.
     *
     * `skipped` counts, per source, values another source declined to write (its replace()
     * returned false: read-only, gone, or changed since it was found). Channel cells that changed
     * since are simply left, as before.
     *
     * @return array{references: int, entries: int, revisions: int, entryIds: list<int>, revisionErrors: array<int, string>, settings: array{field: int, grid: int, bloqs: int}, warnings: list<string>, skipped: array<string, int>}
     */
    public function rewrite(int $siteId, string $from, string $to, bool $dryRun = false, ?int $rewriteId = null, ?ManifestView $live = null): array
    {
        $byEntry = [];
        foreach ($this->writer->find($siteId, $from) as $key) {
            $byEntry[$key->entryId][] = $key;
        }
        $plan = $this->pickers === null ? ['changes' => [], 'warnings' => []] : PickerSetting::plan($this->pickers->all($siteId), $from, $to, $live);
        if ($dryRun) {
            return ['references' => array_sum(array_map('count', $byEntry)), 'entries' => count($byEntry), 'revisions' => 0, 'entryIds' => array_keys($byEntry), 'revisionErrors' => [],
                'settings' => PickerSetting::counts(array_column($plan['changes'], 0)), 'warnings' => $plan['warnings'], 'skipped' => []];
        }

        $references = 0;
        $skipped = [];
        $revisions = 0;
        $revisionErrors = [];
        $touched = [];
        foreach (array_chunk($byEntry, $this->batch, true) as $chunk) {
            $changed = [];
            $this->writer->transaction(function () use ($chunk, $from, $to, $rewriteId, &$changed, &$references, &$skipped): void {
                foreach ($chunk as $entryId => $keys) {
                    /** @var Location $key */
                    foreach ($keys as $key) {
                        $written = $this->writer->replace($key, $from, $to);
                        if (! $written && ! $key->isNative()) {
                            // The source declined: read-only, gone, or changed since it was found.
                            $skipped[$key->source] = ($skipped[$key->source] ?? 0) + 1;
                        }
                        if ($written) {
                            $this->usage->record($key, $to);
                            $references++;
                            $changed[$entryId] = ($changed[$entryId] ?? false) || $key->isNative();
                            if (! $key->isNative() && $rewriteId !== null) {
                                $this->log?->record($rewriteId, $key, $from, $to);
                            }
                        }
                    }
                }
            });
            foreach ($changed as $entryId => $channelChanged) {
                $touched[] = (int) $entryId;
                if (! $channelChanged) {
                    continue;
                }
                // The data change is committed; a revision that can't be saved is reported, not fatal.
                try {
                    if ($this->writer->versioned((int) $entryId)) {
                        $this->writer->saveRevision((int) $entryId);
                        $revisions++;
                    }
                } catch (\Throwable $e) {
                    $revisionErrors[(int) $entryId] = $e->getMessage();
                }
            }
        }
        if ($touched !== []) {
            $this->writer->clearCaches();
        }

        return ['references' => $references, 'entries' => count($touched), 'revisions' => $revisions, 'entryIds' => $touched, 'revisionErrors' => $revisionErrors,
            'settings' => $this->settings($siteId, $plan['changes'], $rewriteId), 'warnings' => $plan['warnings'], 'skipped' => $skipped];
    }

    /**
     * Write the planned settings, each only where it still holds what was read, in one
     * transaction, logging each for undo().
     *
     * @param list<array{0: PickerSetting, 1: array<string, mixed>}> $changes
     * @return array{field: int, grid: int, bloqs: int}
     */
    private function settings(int $siteId, array $changes, ?int $rewriteId): array
    {
        $written = [];
        if ($this->pickers === null || $changes === []) {
            return PickerSetting::counts([]);
        }
        $this->writer->transaction(function () use ($siteId, $changes, $rewriteId, &$written): void {
            foreach ($changes as [$picker, $settings]) {
                if ($this->pickers->write($picker->store, $picker->id, $picker->settings, $settings)) {
                    $written[] = $picker;
                    if ($rewriteId !== null) {
                        $this->pickers->log($rewriteId, $siteId, $picker, $picker->settings, $settings);
                    }
                }
            }
        });

        return PickerSetting::counts($written);
    }

    /**
     * Put back what a rewrite changed outside EE's revisions: the non-channel cells (Bloqs atoms)
     * and the picker settings, each where it still holds what the rewrite wrote. A cell or setting
     * edited since is kept and counted.
     *
     * @return array{restored: int, kept: int, settings: int, settingsKept: int}
     */
    public function undo(int $rewriteId): array
    {
        $restored = 0;
        $kept = 0;
        foreach (array_chunk($this->log?->open($rewriteId) ?? [], $this->batch) as $chunk) {
            $this->writer->transaction(function () use ($chunk, &$restored, &$kept): void {
                foreach ($chunk as $cell) {
                    if ($this->writer->replace($cell['key'], $cell['to'], $cell['from'])) {
                        $this->usage->record($cell['key'], $cell['from']);
                        $restored++;
                    } else {
                        $kept++;
                    }
                    $this->log->markUndone($cell['cellId']);
                }
            });
        }
        if ($restored > 0) {
            $this->writer->clearCaches();
        }

        $settings = 0;
        $settingsKept = 0;
        $logged = $this->pickers?->logged($rewriteId) ?? [];
        if ($logged !== []) {
            $this->writer->transaction(function () use ($logged, &$settings, &$settingsKept): void {
                foreach ($logged as $row) {
                    if ($this->pickers->write($row['store'], $row['id'], $row['new'], $row['old'])) {
                        $settings++;
                    } else {
                        $settingsKept++;
                    }
                    $this->pickers->markUndone($row['logId']);
                }
            });
        }

        return ['restored' => $restored, 'kept' => $kept, 'settings' => $settings, 'settingsKept' => $settingsKept];
    }
}
