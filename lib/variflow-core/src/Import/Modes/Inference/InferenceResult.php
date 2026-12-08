<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

/**
 * What inference proposed for a draft, what it applied, and what it left alone and why.
 */
final class InferenceResult
{
    /**
     * @param array<string, bool>                                        $enabled kind => on
     * @param list<Proposal>                                             $proposals every proposal, ticked or not
     * @param list<array{kind: string, target: string, reason: string}> $notInferred the edge cases, listed instead of guessed
     * @param array<string, int>                                         $tiers tokens per inferred tier (accepted)
     * @param array<string, int>                                         $tierReasons tokens per tier reason (accepted)
     * @param ?string                                                    $mixTarget the per-scheme mix target token the derive rules use, when they use one
     * @param bool                                                       $mixTargetCreated true when inference added that token
     * @param array<string, string>                                      $supplied kind => the file that supplied it instead (an extras file's contrast pairs)
     */
    public function __construct(
        public readonly array $enabled,
        public readonly array $proposals = [],
        public readonly array $notInferred = [],
        public readonly array $tiers = [],
        public readonly array $tierReasons = [],
        public readonly ?string $mixTarget = null,
        public readonly bool $mixTargetCreated = false,
        public readonly array $supplied = [],
    ) {
    }

    /** The same result, with a kind supplied by a file instead: off, and nothing of it proposed. */
    public function withSupplied(string $kind, string $file): self
    {
        return new self(
            [$kind => false] + $this->enabled,
            array_values(array_filter($this->proposals, fn (Proposal $p) => $p->kind !== $kind)),
            array_values(array_filter($this->notInferred, fn ($n) => $n['kind'] !== $kind)),
            $this->tiers,
            $this->tierReasons,
            $this->mixTarget,
            $this->mixTargetCreated,
            [$kind => $file] + $this->supplied,
        );
    }

    /** @return list<Proposal> */
    public function of(string $kind): array
    {
        return array_values(array_filter($this->proposals, fn (Proposal $p) => $p->kind === $kind));
    }

    /** @return list<array{kind: string, target: string, reason: string}> */
    public function notInferredOf(string $kind): array
    {
        return array_values(array_filter($this->notInferred, fn ($n) => $n['kind'] === $kind));
    }

    /** Proposals of a kind that are written to the draft. */
    public function applied(string $kind): int
    {
        if (! ($this->enabled[$kind] ?? false)) {
            return 0;
        }

        return count(array_filter($this->of($kind), fn (Proposal $p) => $p->accepted));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $kinds = [];
        foreach (InferenceOptions::KINDS as $kind) {
            $kinds[$kind] = [
                'enabled' => $this->enabled[$kind] ?? false,
                'proposed' => count($this->of($kind)),
                'applied' => $this->applied($kind),
                'notInferred' => count($this->notInferredOf($kind)),
            ];
        }

        return [
            'kinds' => $kinds,
            'tiers' => $this->tiers === [] ? new \stdClass() : $this->tiers,
            'tierReasons' => $this->tierReasons === [] ? new \stdClass() : $this->tierReasons,
            'mixTarget' => $this->mixTarget,
            'mixTargetCreated' => $this->mixTargetCreated,
            'proposals' => array_map(fn (Proposal $p) => $p->toArray(), $this->proposals),
            'notInferred' => $this->notInferred,
            'supplied' => $this->supplied === [] ? new \stdClass() : $this->supplied,
        ];
    }
}
