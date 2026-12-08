<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Platform\Changes\ChangeRefused;
use BisonDigital\Variflow\Platform\Changes\RewriteItem;
use BisonDigital\Variflow\Platform\Changes\RewriteStore;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Support\Clock;

/**
 * Records renames, deprecations and remaps, and settles them against the live build.
 *
 *   rename, alias only      pending → done when the live build has the rename
 *   rename with rewrite     queued  → rewritten (done) when the new name is live; see runnable()
 *   deprecate, keep values  pending → done when the live token is deprecated
 *   deprecate and swap      swapped now (the replacement is live), then pending as above
 *   remap                   rewritten now, done
 *
 * Stored data never points at a name the live build can't resolve: a rename's rewrite waits for
 * the build, and swaps and remaps only target tokens that are live already. Every run that
 * rewrites content also updates the pickers' explicit lists and defaults (RewriteRunner), and
 * undo() puts those back with the Bloqs values.
 */
final class ChangeService
{
    public function __construct(
        private readonly RewriteStore $store,
        private readonly RewriteRunner $runner,
        private readonly Clock $clock,
        // What Undo's note calls the values it restores from other sources, singular and plural.
        private readonly array $otherValues = ['Bloqs value', 'Bloqs values'],
    ) {
    }

    public function requestRename(int $siteId, string $from, string $to, bool $rewrite, ?string $patchJson, int $memberId, int $entries = 0, int $references = 0): RewriteItem
    {
        $this->checkOpen($siteId, $from, $to);
        $item = $this->item($siteId, RewriteItem::RENAME, $from, $to, $rewrite ? RewriteItem::QUEUED : RewriteItem::PENDING, $rewrite, $patchJson, $memberId)
            ->with(['entriesAffected' => $entries, 'referencesAffected' => $references]);

        return $item->with(['id' => $this->store->insert($item)]);
    }

    /**
     * With $swap, stored values change now: the replacement must be a live token (the caller
     * checks). $live lets the swap warn about filter-only pickers.
     */
    public function requestDeprecate(int $siteId, string $name, ?string $replacement, bool $swap, ?string $patchJson, int $memberId, ?ManifestView $live = null): RewriteItem
    {
        $this->checkOpen($siteId, $name, null);
        if ($swap && ($replacement === null || $replacement === $name)) {
            throw new ChangeRefused('Pick a replacement token to swap stored values to.');
        }
        $item = $this->item($siteId, RewriteItem::DEPRECATE, $name, (string) $replacement, RewriteItem::PENDING, $swap, $patchJson, $memberId);
        $item = $item->with(['id' => $this->store->insert($item)]);
        if ($swap) {
            try {
                $run = $this->runner->rewrite($siteId, $name, (string) $replacement, false, $item->id, $live);
                $item = $item->with(['entriesAffected' => $run['entries'], 'referencesAffected' => $run['references'], 'runAt' => $this->clock->now(), 'note' => self::summary($run)]);
            } catch (\Throwable $e) {
                $item = $item->with(['status' => RewriteItem::FAILED, 'runAt' => $this->clock->now(), 'note' => $e->getMessage()]);
            }
            $this->store->save($item);
        }

        return $item;
    }

    /** Point every stored use of a removed token at a token in both builds. Runs now. */
    public function remap(int $siteId, string $from, string $to, int $memberId, ?ManifestView $live = null): RewriteItem
    {
        if ($from === $to) {
            throw new ChangeRefused(sprintf('Pick a different token to replace %s.', $from));
        }
        $item = $this->item($siteId, RewriteItem::REMAP, $from, $to, RewriteItem::QUEUED, true, null, $memberId);
        $item = $item->with(['id' => $this->store->insert($item)]);

        return $this->run($item, $live);
    }

    /**
     * Undo what the CMS's revisions don't hold of a finished rewrite, swap or remap: each value in
     * another source (EE: Bloqs atoms) and each picker setting it changed goes back to the old name
     * where it still holds the new one. The CMS's own content is restored from its revisions.
     *
     * @return array{restored: int, kept: int, settings: int, settingsKept: int}
     */
    public function undo(int $siteId, int $id): array
    {
        $item = $this->owned($siteId, $id);
        if ($item->status !== RewriteItem::DONE && ! ($item->kind === RewriteItem::DEPRECATE && $item->rewriteData)) {
            throw new ChangeRefused(sprintf('Change #%d hasn\'t rewritten anything, so there\'s nothing to undo.', $id));
        }
        $result = $this->runner->undo($id);
        $kept = $result['kept'] + $result['settingsKept'];
        $note = sprintf('Undo restored %d %s and %d picker setting%s%s.', $result['restored'], $this->otherValues[$result['restored'] === 1 ? 0 : 1], $result['settings'], $result['settings'] === 1 ? '' : 's', $kept > 0 ? sprintf('; %d edited since kept', $kept) : '');
        $this->store->save($item->with(['note' => trim(((string) $item->note) . ' ' . $note)]));

        return $result;
    }

    /** Why a change of $from (to $to) can't be recorded now, or null when it can. */
    public function refusal(int $siteId, string $from, ?string $to): ?string
    {
        try {
            $this->checkOpen($siteId, $from, $to);
        } catch (ChangeRefused $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function cancel(int $siteId, int $id): RewriteItem
    {
        $item = $this->owned($siteId, $id);
        if (! $item->isOpen()) {
            throw new ChangeRefused(sprintf('Change #%d is %s, so it can\'t be cancelled.', $id, $item->status));
        }
        $item = $item->with(['status' => RewriteItem::CANCELLED, 'note' => 'Cancelled.']);
        $this->store->save($item);

        return $item;
    }

    /** A failed item runs again: a remap or swap now, a rename when the live build allows. */
    public function retry(int $siteId, int $id, ?ManifestView $live): RewriteItem
    {
        $item = $this->owned($siteId, $id);
        if ($item->status !== RewriteItem::FAILED) {
            throw new ChangeRefused(sprintf('Change #%d hasn\'t failed, so there\'s nothing to retry.', $id));
        }
        if ($item->kind === RewriteItem::REMAP) {
            return $this->run($item->with(['status' => RewriteItem::QUEUED]), $live);
        }
        if ($item->kind === RewriteItem::DEPRECATE) {
            $this->checkOpen($siteId, $item->fromRef, null, $item->id);
            try {
                $run = $this->runner->rewrite($siteId, $item->fromRef, $item->toRef, false, $item->id, $live);
                $item = $item->with(['status' => RewriteItem::PENDING, 'entriesAffected' => $run['entries'], 'referencesAffected' => $run['references'], 'runAt' => $this->clock->now(), 'note' => self::summary($run)]);
            } catch (\Throwable $e) {
                $item = $item->with(['runAt' => $this->clock->now(), 'note' => $e->getMessage()]);
            }
            $this->store->save($item);

            return $item;
        }
        $this->checkOpen($siteId, $item->fromRef, $item->toRef, $item->id);
        $item = $item->with(['status' => RewriteItem::QUEUED, 'note' => null]);
        $this->store->save($item);

        return $live !== null && self::runnable($item, $live) ? $this->run($item, $live) : $item;
    }

    /**
     * Settle every open item against the live build (the publish hook and rewrite:run).
     *
     * @return list<array{item: RewriteItem, action: string}> action: done | ran | failed | waiting
     */
    public function settle(int $siteId, ManifestView $live, bool $dryRun = false, ?int $buildId = null): array
    {
        $out = [];
        foreach ($this->store->open($siteId) as $item) {
            $settled = self::settled($item, $live);
            if ($item->status === RewriteItem::PENDING) {
                if ($settled) {
                    $done = $item->with(['status' => RewriteItem::DONE, 'note' => $item->note ?? ($buildId === null ? 'The live build has the change.' : sprintf('Build #%d has the change.', $buildId))]);
                    $dryRun || $this->store->save($done);
                    $out[] = ['item' => $done, 'action' => 'done'];
                } else {
                    $out[] = ['item' => $item, 'action' => 'waiting'];
                }
                continue;
            }
            // Queued: a rename's rewrite, or a remap that was interrupted.
            if (! self::runnable($item, $live)) {
                $out[] = ['item' => $item, 'action' => 'waiting'];
                continue;
            }
            if ($dryRun) {
                $count = $this->runner->rewrite($siteId, $item->fromRef, $item->toRef, true, null, $live);
                $out[] = ['item' => $item->with(['entriesAffected' => $count['entries'], 'referencesAffected' => $count['references']]), 'action' => 'ran'];
                continue;
            }
            $ran = $this->run($item, $live);
            $out[] = ['item' => $ran, 'action' => $ran->status === RewriteItem::DONE ? 'ran' : 'failed'];
        }

        return $out;
    }

    /**
     * Spec decision 7: a queued rename rewrites only when the live build has $to as a real token
     * and resolves $from to it through its renames. A remap only targets a live token.
     */
    public static function runnable(RewriteItem $item, ManifestView $live): bool
    {
        if (! array_key_exists($item->toRef, $live->tokens())
            && ! (str_starts_with($item->toRef, 'scheme:') && $live->scheme(substr($item->toRef, 7)) !== null)
            && ! ($item->kind === RewriteItem::REMAP && $live->variant($item->toRef) !== null)
            && ! ($item->kind === RewriteItem::REMAP && str_starts_with($item->toRef, 'motion:') && $live->motionPreset($item->toRef) !== null)) {
            return false;
        }

        return $item->kind === RewriteItem::REMAP || $live->follow($item->fromRef) === $item->toRef;
    }

    /** Why a queued or pending item is still waiting, or null when it isn't. */
    public static function waiting(RewriteItem $item, ManifestView $live): ?string
    {
        if ($item->status === RewriteItem::PENDING) {
            if (self::settled($item, $live)) {
                return null;
            }

            return $item->kind === RewriteItem::DEPRECATE
                ? sprintf('%s isn\'t deprecated in the live build yet.', $item->fromRef)
                : sprintf('The live build doesn\'t rename %s to %s yet.', $item->fromRef, $item->toRef);
        }
        if ($item->status !== RewriteItem::QUEUED || self::runnable($item, $live)) {
            return null;
        }
        if (! array_key_exists($item->toRef, $live->tokens()) && $live->variant($item->toRef) === null) {
            return sprintf('%s isn\'t in the live build yet.', $item->toRef);
        }

        return sprintf('The live build doesn\'t rename %s to %s.', $item->fromRef, $item->toRef);
    }

    /** True when the live build already has what a pending item waits for. */
    private static function settled(RewriteItem $item, ManifestView $live): bool
    {
        if ($item->kind === RewriteItem::DEPRECATE) {
            $token = $live->tokens()[$item->fromRef] ?? null;

            return $token !== null && (bool) ($token['deprecated'] ?? false);
        }

        return array_key_exists($item->toRef, $live->tokens()) && $live->follow($item->fromRef) === $item->toRef;
    }

    /** Rewrite now and record the result. */
    private function run(RewriteItem $item, ?ManifestView $live = null): RewriteItem
    {
        try {
            $run = $this->runner->rewrite($item->siteId, $item->fromRef, $item->toRef, false, $item->id, $live);
            $item = $item->with([
                'status' => RewriteItem::DONE,
                'entriesAffected' => $run['entries'],
                'referencesAffected' => $run['references'],
                'runAt' => $this->clock->now(),
                'note' => self::summary($run),
            ]);
        } catch (\Throwable $e) {
            $item = $item->with(['status' => RewriteItem::FAILED, 'runAt' => $this->clock->now(), 'note' => $e->getMessage()]);
        }
        $this->store->save($item);

        return $item;
    }

    /**
     * One open item per token; no chains (A→B while B→C is open) and so no cycles.
     */
    private function checkOpen(int $siteId, string $from, ?string $to, ?int $except = null): void
    {
        foreach ($this->store->open($siteId) as $open) {
            if ($open->id === $except || $open->kind === RewriteItem::REMAP) {
                continue;
            }
            if ($open->fromRef === $from) {
                throw new ChangeRefused(sprintf('%s already has a pending %s (#%d). Cancel it first, or wait for it to finish.', $from, $open->kind === RewriteItem::DEPRECATE ? 'deprecation' : 'rename', $open->id), $open->id);
            }
            if ($open->kind === RewriteItem::RENAME && $open->toRef === $from) {
                throw new ChangeRefused(sprintf('%s is the new name in a pending rename (#%d, from %s). Let that finish before changing it again.', $from, $open->id, $open->fromRef), $open->id);
            }
            if ($to !== null && $open->kind === RewriteItem::RENAME && ($open->fromRef === $to || $open->toRef === $to)) {
                throw new ChangeRefused(sprintf('%s is part of a pending rename (#%d, %s → %s). Renames can\'t be chained.', $to, $open->id, $open->fromRef, $open->toRef), $open->id);
            }
        }
    }

    private function owned(int $siteId, int $id): RewriteItem
    {
        $item = $this->store->find($id);
        if ($item === null || $item->siteId !== $siteId) {
            throw new ChangeRefused(sprintf('Change #%d doesn\'t exist on this site.', $id));
        }

        return $item;
    }

    private function item(int $siteId, string $kind, string $from, string $to, string $status, bool $rewrite, ?string $patchJson, int $memberId): RewriteItem
    {
        return new RewriteItem(null, $siteId, $kind, $from, $to, $status, $rewrite, $patchJson, $memberId, 0, 0, null, $this->clock->now());
    }

    /**
     * "Rewrote 3 references in 2 entries; 1 revision saved. Picker settings updated: 1 field
     * setting, 2 Bloqs atoms." plus any revision errors and filter warnings.
     *
     * @param array{references: int, entries: int, revisions: int, revisionErrors?: array<int, string>, settings?: array<string, int>, warnings?: list<string>, skipped?: array<string, int>} $run
     */
    public static function summary(array $run): string
    {
        $out = self::counts($run);
        $settings = PickerSetting::phrase($run['settings'] ?? []);
        if ($settings !== '') {
            $out .= ' Picker settings updated: ' . $settings . '.';
        }
        foreach ($run['skipped'] ?? [] as $source => $n) {
            $out .= sprintf(' Skipped %d reference%s in %s: that add-on didn\'t write %s (it may be read-only, or the value changed since).', $n, $n === 1 ? '' : 's', $source, $n === 1 ? 'it' : 'them');
        }
        $errors = $run['revisionErrors'] ?? [];
        if ($errors !== []) {
            $out .= sprintf(' No revision for entr%s %s: %s', count($errors) === 1 ? 'y' : 'ies', implode(', ', array_keys($errors)), reset($errors));
        }
        foreach ($run['warnings'] ?? [] as $warning) {
            $out .= ' ' . $warning;
        }

        return $out;
    }

    /** @param array{references: int, entries: int, revisions: int} $run */
    private static function counts(array $run): string
    {
        return sprintf(
            'Rewrote %d reference%s in %d entr%s; %d revision%s saved.',
            $run['references'],
            $run['references'] === 1 ? '' : 's',
            $run['entries'],
            $run['entries'] === 1 ? 'y' : 'ies',
            $run['revisions'],
            $run['revisions'] === 1 ? '' : 's',
        );
    }
}
