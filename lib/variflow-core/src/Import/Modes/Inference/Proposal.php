<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

/**
 * One thing inference would add to the draft: a label, a tier, a contrast pair or a derive rule,
 * with the reason a developer can read. $accepted is false when the developer unticked it.
 */
final class Proposal
{
    /**
     * @param string               $target a token or group name; "fg|bg" for a pair
     * @param mixed                $value  what is written: a label, a tier, {fg, bg, rule}, a derive rule
     * @param array<string, mixed> $detail per kind: a pair's ratio, scheme and pass; a rule's formula and ΔE; a tier's token count
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $target,
        public readonly mixed $value,
        public readonly string $reason,
        public readonly array $detail = [],
        public readonly bool $accepted = true,
    ) {
    }

    public static function idOf(string $kind, string $target): string
    {
        return $kind . ':' . $target;
    }

    public function id(): string
    {
        return self::idOf($this->kind, $this->target);
    }

    public function withAccepted(bool $accepted): self
    {
        return new self($this->kind, $this->target, $this->value, $this->reason, $this->detail, $accepted);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'kind' => $this->kind,
            'target' => $this->target,
            'value' => $this->value,
            'reason' => $this->reason,
            'accepted' => $this->accepted,
        ] + $this->detail;
    }
}
