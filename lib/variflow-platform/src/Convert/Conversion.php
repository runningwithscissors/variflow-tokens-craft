<?php

namespace BisonDigital\Variflow\Platform\Convert;

/**
 * One row of variflow_conversions: a field (or Grid column) converted to Tokens.
 *
 *   running  recorded and backed up; the type switch or the rewrite hasn't finished
 *   done     every cell written (or skipped because an editor changed it meanwhile)
 *   failed   stopped by an error; Finish conversion carries on from where it stopped
 *   undoing  Undo started; running it again finishes it
 *   undone   the old type, settings and values are back
 */
final class Conversion
{
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const UNDOING = 'undoing';
    public const UNDONE = 'undone';

    /**
     * @param array<string, mixed>       $fromSettings the field's settings before, exactly as the CMS stored them
     * @param array<string, mixed>       $toSettings   the Tokens settings it was given
     * @param array<string, string|null> $mapping      stored value (trimmed) => new value; null keeps the raw value
     * @param array<string, mixed>       $counts       cells, entries, revisions, skipped, restored, … (see ConversionRunner)
     */
    public function __construct(
        public readonly ?int $id,
        public readonly int $siteId,
        public readonly int $fieldId,
        public readonly ?int $gridColId,
        public readonly string $target,
        public readonly string $targetLabel,
        public readonly string $fromType,
        public readonly array $fromSettings,
        public readonly array $toSettings,
        public readonly array $mapping,
        public readonly string $valueHash,
        public readonly string $status,
        public readonly array $counts,
        public readonly int $memberId,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $updatedAt,
        public readonly ?\DateTimeImmutable $finishedAt = null,
        public readonly ?\DateTimeImmutable $undoneAt = null,
        public readonly ?string $note = null,
    ) {
    }

    public function with(array $changes): self
    {
        $values = get_object_vars($this);
        foreach ($changes as $key => $value) {
            $values[$key] = $value;
        }

        return new self(...$values);
    }

    /** Running or failed: Finish conversion picks it up. */
    public function canResume(): bool
    {
        return $this->status === self::RUNNING || $this->status === self::FAILED;
    }

    public function canUndo(): bool
    {
        return $this->status === self::DONE || $this->status === self::UNDOING;
    }

    /** A running conversion that hasn't written anything for this long has stopped. */
    public function isStalled(\DateTimeImmutable $now, int $seconds = 120): bool
    {
        return $this->status === self::FAILED
            || (in_array($this->status, [self::RUNNING, self::UNDOING], true) && $now->getTimestamp() - $this->updatedAt->getTimestamp() > $seconds);
    }

    public function count(string $key): int
    {
        return (int) ($this->counts[$key] ?? 0);
    }
}
