<?php

namespace BisonDigital\Variflow\Platform\Changes;

/**
 * One row of variflow_rewrites: a rename, deprecation or remap the CP recorded.
 *
 *   pending    waiting for the token file to contain the change (alias-only rename, deprecation)
 *   queued     a rename whose stored data is rewritten once the new name is live
 *   done       settled: the file has the change, or the rewrite ran
 *   cancelled  stopped before it ran
 *   failed     the rewrite threw; $note says why, and Retry queues it again
 */
final class RewriteItem
{
    public const RENAME = 'rename';
    public const DEPRECATE = 'deprecate';
    public const REMAP = 'remap';

    public const PENDING = 'pending';
    public const QUEUED = 'queued';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';

    public function __construct(
        public readonly ?int $id,
        public readonly int $siteId,
        public readonly string $kind,
        public readonly string $fromRef,
        public readonly string $toRef,
        public readonly string $status,
        public readonly bool $rewriteData,
        public readonly ?string $patchJson,
        public readonly int $requestedBy,
        public readonly int $entriesAffected,
        public readonly int $referencesAffected,
        public readonly ?string $note,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $runAt = null,
    ) {
    }

    /** Pending or queued: shown as pending, and blocks another change of the same token. */
    public function isOpen(): bool
    {
        return $this->status === self::PENDING || $this->status === self::QUEUED;
    }

    public function with(array $changes): self
    {
        $values = get_object_vars($this);
        foreach ($changes as $key => $value) {
            $values[$key] = $value;
        }

        return new self(...$values);
    }
}
