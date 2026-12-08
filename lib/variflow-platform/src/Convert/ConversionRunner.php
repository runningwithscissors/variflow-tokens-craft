<?php

namespace BisonDigital\Variflow\Platform\Convert;

use BisonDigital\Variflow\Platform\Support\Clock;
use BisonDigital\Variflow\Platform\Usage\Location;
use BisonDigital\Variflow\Platform\Usage\UsageWriter;

/**
 * Runs a conversion in an order that can stop anywhere and be finished later (decision 5):
 *
 *   1. record the plan and back up every cell it changes, in one transaction
 *   2. switch the field (or column) to Tokens
 *   3. rewrite cells a batch of entries at a time (all of an entry's cells together): each write only happens if the cell still holds the value
 *      the review saw; usage rows and the backup's progress are written in the same transaction;
 *      a revision is saved for each changed entry after its batch commits, where versioning is on
 *   4. index the field's unchanged cells, clear caches, mark the conversion done
 *
 * Running it again after a stop touches nothing twice: only cells still pending are written, and
 * a cell that no longer holds its old value is skipped and counted. Undo runs the same way in
 * reverse, writing the old value back only where the cell still holds what the conversion wrote.
 */
final class ConversionRunner
{
    public const BATCH = 50;
    public const TOKENS = 'variflow';

    public function __construct(
        private readonly ConvertWriter $writer,
        private readonly ConversionStore $store,
        private readonly TypeSwitcher $switcher,
        private readonly UsageWriter $usage,
        private readonly Clock $clock,
        private readonly int $batch = self::BATCH,
    ) {
    }

    /** The same runner with another batch size (testing resume on a small field). */
    public function withBatch(int $entries): self
    {
        return new self($this->writer, $this->store, $this->switcher, $this->usage, $this->clock, max(1, $entries));
    }

    /**
     * @param int|null $stopAfter stop after this many batches, leaving it running (testing resume)
     */
    public function run(ConversionPlan $plan, int $memberId, ?int $stopAfter = null): Conversion
    {
        $target = $plan->target;
        $writes = $plan->writes();
        $now = $this->clock->now();
        $conversion = new Conversion(
            null,
            $target->siteId,
            $target->fieldId,
            $target->gridColId,
            $target->key(),
            $target->label(),
            $target->type,
            $target->settings,
            $plan->toSettings(),
            $plan->mapping(),
            $plan->hash(),
            Conversion::RUNNING,
            ['planned' => count($writes), 'written' => 0, 'skipped' => 0, 'entries' => 0, 'revisions' => 0, 'revision_errors' => 0, 'unversioned' => []],
            $memberId,
            $now,
            $now,
        );

        $id = 0;
        $this->writer->transaction(function () use ($conversion, $writes, &$id): void {
            $id = $this->store->insert($conversion, $writes);
        });

        return $this->resume($conversion->with(['id' => $id]), $target, $stopAfter);
    }

    /** Carry a running or failed conversion on from where it stopped. */
    public function resume(Conversion $conversion, ConvertTarget $target, ?int $stopAfter = null): Conversion
    {
        if (! $conversion->canResume()) {
            throw new ConvertRefused(sprintf('Conversion #%d is %s, so there\'s nothing to finish.', $conversion->id, $conversion->status));
        }
        $conversion = $conversion->with(['status' => Conversion::RUNNING, 'note' => null]);
        try {
            if ($this->switcher->currentType($target) !== self::TOKENS) {
                $this->switcher->switchTo($target, self::TOKENS, $conversion->toSettings);
            }
            $batches = 0;
            while (($cells = $this->store->cells((int) $conversion->id, ConversionCell::PENDING, $this->batch)) !== []) {
                $conversion = $this->batch($conversion, $cells, forward: true);
                if ($stopAfter !== null && ++$batches >= $stopAfter) {
                    return $conversion;
                }
            }
            $this->indexAll($target);
            $this->writer->clearCaches();

            return $this->finish($conversion, Conversion::DONE, 'finishedAt');
        } catch (ConvertRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            $failed = $conversion->with(['status' => Conversion::FAILED, 'note' => $e->getMessage(), 'updatedAt' => $this->clock->now()]);
            $this->store->save($failed);

            return $failed;
        }
    }

    /**
     * Put the old type, settings and values back. Cells an editor has changed since are left
     * alone and counted.
     */
    public function undo(Conversion $conversion, ConvertTarget $target): Conversion
    {
        $this->checkUndo($conversion, $target);
        $conversion = $conversion->with(['status' => Conversion::UNDOING, 'note' => null, 'updatedAt' => $this->clock->now()]);
        $this->store->save($conversion);
        try {
            while (($cells = $this->store->cells((int) $conversion->id, ConversionCell::WRITTEN, $this->batch)) !== []) {
                $conversion = $this->batch($conversion, $cells, forward: false);
            }
            $this->switcher->switchTo($target, $conversion->fromType, $conversion->fromSettings);
            $this->indexAll($target, remove: true);
            $this->writer->clearCaches();

            return $this->finish($conversion, Conversion::UNDONE, 'undoneAt');
        } catch (\Throwable $e) {
            $this->store->save($conversion->with(['note' => $e->getMessage(), 'updatedAt' => $this->clock->now()]));

            throw $e;
        }
    }

    /**
     * What Undo would do, without doing it.
     *
     * @return array{restore: int, kept: int, entries: int}
     */
    public function undoPreview(Conversion $conversion, ConvertTarget $target): array
    {
        $this->checkUndo($conversion, $target);
        $now = [];
        foreach ($this->writer->cells($target) as [$key, $raw]) {
            $now[self::keyId($key)] = trim((string) $raw);
        }
        $restore = 0;
        $kept = 0;
        $entries = [];
        foreach ($this->store->cells((int) $conversion->id, ConversionCell::WRITTEN, PHP_INT_MAX) as $cell) {
            // A value that isn't stored at all reads as empty, as undo's write matches it: Craft
            // drops empty values from its content JSON. (EE lists NULL cells, so it's unchanged.)
            if (($now[self::keyId($cell->key)] ?? '') === trim((string) $cell->new)) {
                $restore++;
                $entries[$cell->key->entryId] = true;
            } else {
                $kept++;
            }
        }

        return ['restore' => $restore, 'kept' => $kept, 'entries' => count($entries)];
    }

    private function checkUndo(Conversion $conversion, ConvertTarget $target): void
    {
        if (! $conversion->canUndo()) {
            throw new ConvertRefused(sprintf('Conversion #%d is %s; only a finished conversion can be undone.', $conversion->id, $conversion->status));
        }
        $type = $this->switcher->currentType($target);
        if ($type !== self::TOKENS) {
            throw new ConvertRefused(sprintf('"%s" is a %s field now, not Tokens. Its type has changed since the conversion, so Undo would overwrite that change.', $conversion->target, $type ?? 'deleted'));
        }
    }

    /** @param list<ConversionCell> $cells */
    private function batch(Conversion $conversion, array $cells, bool $forward): Conversion
    {
        $states = [];
        $changed = [];
        $this->writer->transaction(function () use ($cells, $forward, &$states, &$changed): void {
            foreach ($cells as $cell) {
                if ($forward) {
                    $ok = $this->writer->replace($cell->key, $cell->oldTrimmed(), $cell->new);
                    if ($ok) {
                        $this->usage->record($cell->key, (string) $cell->new);
                    }
                    $states[(int) $cell->id] = $ok ? ConversionCell::WRITTEN : ConversionCell::SKIPPED;
                } else {
                    $ok = $this->writer->replace($cell->key, trim((string) $cell->new), $cell->old);
                    if ($ok) {
                        $this->usage->record($cell->key, '');
                    }
                    $states[(int) $cell->id] = $ok ? ConversionCell::RESTORED : ConversionCell::KEPT;
                }
                if ($ok) {
                    $changed[$cell->key->entryId] = true;
                }
            }
            $this->store->mark($states);
        });

        $counts = $conversion->counts;
        foreach (array_keys($changed) as $entryId) {
            // The data change is committed; a revision that can't be saved is counted, not fatal.
            try {
                if ($this->writer->versioned((int) $entryId)) {
                    $this->writer->saveRevision((int) $entryId);
                    $counts['revisions'] = (int) ($counts['revisions'] ?? 0) + 1;
                }
            } catch (\Throwable) {
                $counts['revision_errors'] = (int) ($counts['revision_errors'] ?? 0) + 1;
            }
        }
        $conversion = $conversion->with(['counts' => $counts, 'updatedAt' => $this->clock->now()]);
        $this->store->save($conversion);

        return $conversion;
    }

    /**
     * Index every cell of the field as the usage scanner would (each non-empty value), or remove
     * them all after an undo. A batch at a time, each in one transaction.
     */
    private function indexAll(ConvertTarget $target, bool $remove = false): void
    {
        foreach (array_chunk($this->writer->cells($target), 500) as $chunk) {
            $this->writer->transaction(function () use ($chunk, $remove): void {
                foreach ($chunk as [$key, $raw]) {
                    $this->usage->record($key, $remove ? '' : (string) $raw);
                }
            });
        }
    }

    private function finish(Conversion $conversion, string $status, string $stamp): Conversion
    {
        $tally = $this->store->tally((int) $conversion->id);
        $counts = $conversion->counts;
        $states = $status === Conversion::DONE ? [ConversionCell::WRITTEN] : [ConversionCell::RESTORED];
        $entries = $this->store->entryIds((int) $conversion->id, $states);
        if ($status === Conversion::DONE) {
            $counts['written'] = $tally[ConversionCell::WRITTEN] ?? 0;
            $counts['skipped'] = $tally[ConversionCell::SKIPPED] ?? 0;
            $counts['entries'] = count($entries);
            $counts['unversioned'] = array_values($this->writer->unversionedChannels($entries));
        } else {
            $counts['restored'] = $tally[ConversionCell::RESTORED] ?? 0;
            $counts['kept'] = $tally[ConversionCell::KEPT] ?? 0;
            $counts['restored_entries'] = count($entries);
        }
        $now = $this->clock->now();
        $done = $conversion->with(['status' => $status, 'counts' => $counts, 'updatedAt' => $now, $stamp => $now]);
        $this->store->save($done);

        return $done;
    }

    /** One location as a string, to match the writer's cells to the stored ones. */
    private static function keyId(Location $key): string
    {
        return implode('|', [$key->source, $key->siteId, $key->entryId, $key->fieldId, implode(':', $key->path)]);
    }
}
