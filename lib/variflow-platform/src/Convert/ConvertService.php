<?php

namespace BisonDigital\Variflow\Platform\Convert;

use BisonDigital\Variflow\Platform\Field\ChoiceSet;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * Field conversion for the CP page and the variflow:convert commands: pick a target, review it,
 * dry run, convert, finish an interrupted run, undo.
 *
 * Gates (decision 8): reviewing and dry runs are free; converting needs a licence; finishing and
 * undoing never do. Who may use any of it (super admins) is the caller's check.
 */
final class ConvertService
{
    /** Above this many cells to write, the CP shows the command instead of running inline. */
    public const CP_LIMIT = 20000;

    public function __construct(
        private readonly FieldCatalog $fields,
        private readonly ConvertWriter $writer,
        private readonly ConversionStore $store,
        private readonly ConversionRunner $runner,
        // The convert command, for messages: EE variflow:convert, Craft variflow/convert.
        private readonly string $command = 'variflow:convert',
        // Above this many cells the CP shows the command instead (Craft writes through its
        // element API, about 30 ms a cell, so its limit is lower than EE's).
        private readonly int $cpLimit = self::CP_LIMIT,
    ) {
    }

    public function cpLimit(): int
    {
        return $this->cpLimit;
    }

    /** @return list<array{target: ConvertTarget, entries: int}> */
    public function targets(int $siteId): array
    {
        return $this->fields->convertible($siteId);
    }

    /** A target that can be converted now, or a refusal that says why not. */
    public function target(int $siteId, string $key): ConvertTarget
    {
        $target = $this->fields->find($siteId, $key);
        if ($target === null) {
            throw new ConvertRefused($this->fields->notFound($key), ConvertRefused::NOT_CONVERTIBLE);
        }
        if ($target->type === ConversionRunner::TOKENS) {
            throw new ConvertRefused(sprintf('"%s" is already a Tokens field.', $key), ConvertRefused::NOT_CONVERTIBLE);
        }
        $why = $this->fields->refusal($target);
        if ($why !== null) {
            throw new ConvertRefused(sprintf('"%s" can\'t be converted: %s.', $key, $why), ConvertRefused::NOT_CONVERTIBLE);
        }

        return $target;
    }

    /** Step 1's pre-fill. */
    public function suggest(ConvertTarget $target, ManifestView $manifest): FieldSettings
    {
        return ConversionPlan::suggest($this->writer->cells($target), $manifest);
    }

    /** @param array<string, string> $decisions row key => map to */
    public function plan(ConvertTarget $target, FieldSettings $settings, ManifestView $manifest, array $decisions = [], bool $keepRaw = false, bool $acceptMedium = true, bool $hatchToggled = false): ConversionPlan
    {
        return new ConversionPlan($target, $settings, $manifest, $this->writer->cells($target), $decisions, $keepRaw, $acceptMedium, $hatchToggled);
    }

    /**
     * Settings that can't be converted to: problems against the live build, or no choices at all.
     *
     * @return list<string>
     */
    public function settingsProblems(FieldSettings $settings, ManifestView $manifest): array
    {
        $problems = $settings->problems($manifest);
        if (ChoiceSet::for($settings, $manifest)->count() === 0) {
            $problems[] = $settings->isScheme() ? 'No schemes match these settings.' : 'No tokens match these settings.';
        }

        return $problems;
    }

    /**
     * What Convert would write, without writing anything.
     *
     * @return array<string, mixed>
     */
    public function dryRun(ConversionPlan $plan): array
    {
        $summary = $plan->summary();
        $ids = $summary['write_entry_ids'];

        return $summary + [
            'revisions' => count($this->writer->versionedEntries($ids)),
            'unversioned' => $this->writer->unversionedChannels($ids),
            'too_big_for_cp' => $summary['writes'] > $this->cpLimit,
        ];
    }

    /**
     * @param string   $reviewedHash the value-set hash the review was shown with
     * @param int|null $stopAfter    stop after this many batches (testing resume)
     */
    public function convert(ConversionPlan $plan, string $reviewedHash, int $memberId, bool $entitled, ?int $stopAfter = null, ?int $batch = null): Conversion
    {
        if (! $entitled) {
            throw new ConvertRefused('Converting a field needs a Variflow Tokens licence. The review and dry run work without one.', ConvertRefused::UNLICENSED);
        }
        $target = $plan->target;
        $open = $this->store->latestFor($target->fieldId, $target->gridColId);
        if ($open !== null && in_array($open->status, [Conversion::RUNNING, Conversion::FAILED, Conversion::UNDOING], true)) {
            throw new ConvertRefused(sprintf('Conversion #%d of "%s" hasn\'t finished. Finish it (%s --resume=%d) before converting again.', $open->id, $target->key(), $this->command, $open->id), ConvertRefused::BUSY);
        }
        // The field as it is now, not as the review saw it: its type may have changed since. (After
        // the busy check: an unfinished conversion has already switched it.)
        $now = $this->fields->byIds($target->siteId, $target->fieldId, $target->gridColId);
        if ($now === null) {
            throw new ConvertRefused($this->fields->notFound($target->key()), ConvertRefused::NOT_CONVERTIBLE);
        }
        if ($now->type !== $target->type || $this->fields->refusal($now) !== null) {
            throw new ConvertRefused(sprintf('"%s" is a %s field now, so it can\'t be converted.', $now->key(), $now->typeLabel()), ConvertRefused::NOT_CONVERTIBLE);
        }
        if (! $plan->valid()) {
            throw new ConvertRefused('Some rows map to tokens this field doesn\'t allow. Fix them and review again.', ConvertRefused::INVALID);
        }
        if ($plan->undecidedMediums() !== []) {
            throw new ConvertRefused(sprintf('%d value(s) match only with medium confidence. Check them, then convert with --accept-medium, or map them with --map.', count($plan->undecidedMediums())), ConvertRefused::MEDIUM);
        }
        if (! hash_equals($plan->hash(), $reviewedHash)) {
            throw new ConvertRefused(sprintf('The values in "%s" have changed since this review (an entry was saved or added). Review again before converting.', $target->key()), ConvertRefused::STALE);
        }

        return ($batch === null ? $this->runner : $this->runner->withBatch($batch))->run($plan, $memberId, $stopAfter);
    }

    public function find(int $id): ?Conversion
    {
        return $this->store->find($id);
    }

    /** @return list<Conversion> */
    public function recent(int $siteId, int $limit = 50): array
    {
        return $this->store->recent($siteId, $limit);
    }

    /** Finish a running or failed conversion. Never licence-gated. */
    public function resume(int $id, ?int $stopAfter = null, ?int $batch = null): Conversion
    {
        $conversion = $this->load($id);

        return ($batch === null ? $this->runner : $this->runner->withBatch($batch))->resume($conversion, $this->targetOf($conversion), $stopAfter);
    }

    /** Never licence-gated. */
    public function undo(int $id): Conversion
    {
        $conversion = $this->load($id);

        return $this->runner->undo($conversion, $this->targetOf($conversion));
    }

    /** @return array{restore: int, kept: int, entries: int} */
    public function undoPreview(int $id): array
    {
        $conversion = $this->load($id);

        return $this->runner->undoPreview($conversion, $this->targetOf($conversion));
    }

    private function load(int $id): Conversion
    {
        return $this->store->find($id) ?? throw new ConvertRefused(sprintf('There\'s no conversion #%d.', $id), ConvertRefused::OTHER);
    }

    private function targetOf(Conversion $conversion): ConvertTarget
    {
        return $this->fields->byIds($conversion->siteId, $conversion->fieldId, $conversion->gridColId)
            ?? throw new ConvertRefused(sprintf('The field "%s" no longer exists.', $conversion->target), ConvertRefused::OTHER);
    }
}
