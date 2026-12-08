<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceResult;

/**
 * The result of a mode import: either a question (which group, which default) with the choices,
 * or the draft token file and what happened on the way.
 */
final class ModeReview
{
    public const OK = 'ok';
    public const CHOOSE = 'choose';

    /**
     * @param list<array{name: string, modes: list<string>, role: string, using: ?string}> $groups role: schemes, fixed or undecided
     * @param list<array{name: string, label: string, mode: string, overrides: int, default: bool}> $schemes
     * @param array<string, int> $byType
     * @param list<array{code: string, message: string, token: ?string}> $warnings
     * @param list<array{code: string, message: string, token: string}> $skipped
     * @param list<array{group: string, using: string, mode: string, differing: int}> $leftOut
     * @param list<string> $problems validation errors left in the draft (never expected)
     * @param list<string> $files
     * @param ?InferenceResult $inference labels, tiers, pairs and derive rules inferred for the draft (Phase 8g)
     * @param ?array{file: string, lines: list<array<string, mixed>>} $extras what the extras file added, line by line (status added or conflict)
     */
    public function __construct(
        public readonly string $status,
        public readonly string $format,
        public readonly array $files,
        public readonly array $groups,
        public readonly ?string $question = null,
        public readonly ?string $default = null,
        public readonly ?string $schemesFrom = null,
        public readonly array $schemes = [],
        public readonly int $tokens = 0,
        public readonly array $byType = [],
        public readonly array $warnings = [],
        public readonly array $skipped = [],
        public readonly array $leftOut = [],
        public readonly ?string $json = null,
        public readonly array $problems = [],
        public readonly ?InferenceResult $inference = null,
        public readonly ?array $extras = null,
    ) {
    }

    /** @return list<array<string, mixed>> the extras file's lines of a kind (file, scheme, group, token, pair) */
    public function extrasOf(string $kind): array
    {
        return array_values(array_filter($this->extras['lines'] ?? [], fn ($l) => $l['kind'] === $kind));
    }

    /** @return list<array<string, mixed>> the extras file's entries that were left out */
    public function extrasConflicts(): array
    {
        return array_values(array_filter($this->extras['lines'] ?? [], fn ($l) => $l['status'] !== 'added'));
    }

    public function ok(): bool
    {
        return $this->status === self::OK;
    }

    public function valid(): bool
    {
        return $this->ok() && $this->json !== null && $this->problems === [];
    }

    public function overrides(): int
    {
        return array_sum(array_column($this->schemes, 'overrides'));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'question' => $this->question,
            'format' => $this->format,
            'files' => $this->files,
            'groups' => $this->groups,
            'default' => $this->default,
            'schemesFrom' => $this->schemesFrom,
            'schemes' => $this->schemes,
            'tokens' => $this->tokens,
            'byType' => $this->byType === [] ? new \stdClass() : $this->byType,
            'warnings' => $this->warnings,
            'skipped' => $this->skipped,
            'leftOut' => $this->leftOut,
            'valid' => $this->valid(),
            'problems' => $this->problems,
            'inference' => $this->inference?->toArray(),
            'extras' => $this->extras,
        ];
    }
}
