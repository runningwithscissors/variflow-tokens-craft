<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

/**
 * Which kinds of inference run on a design-token import, and which single proposals the developer
 * unticked. Every kind is on by default.
 */
final class InferenceOptions
{
    public const LABEL = 'label';
    public const TIER = 'tier';
    public const PAIR = 'pair';
    public const DERIVE = 'derive';
    public const KINDS = [self::LABEL, self::TIER, self::PAIR, self::DERIVE];

    /** @var array<string, true> */
    private array $rejected;

    /**
     * @param list<string> $reject proposal ids not to apply ("pair:color.text.default|color.surface.default"),
     *                            or their key() (a form field name can't hold every character an id can)
     */
    public function __construct(
        public readonly bool $labels = true,
        public readonly bool $tiers = true,
        public readonly bool $pairs = true,
        public readonly bool $derive = true,
        array $reject = [],
    ) {
        $this->rejected = array_fill_keys(array_map('strval', $reject), true);
    }

    public static function none(): self
    {
        return new self(false, false, false, false);
    }

    public function enabled(string $kind): bool
    {
        return match ($kind) {
            self::LABEL => $this->labels,
            self::TIER => $this->tiers,
            self::PAIR => $this->pairs,
            self::DERIVE => $this->derive,
            default => false,
        };
    }

    public function any(): bool
    {
        return $this->labels || $this->tiers || $this->pairs || $this->derive;
    }

    public function accepts(string $id): bool
    {
        return ! isset($this->rejected[$id]) && ! isset($this->rejected[self::key($id)]);
    }

    /** A short, form-safe key for a proposal id. */
    public static function key(string $id): string
    {
        return 'k' . substr(sha1($id), 0, 12);
    }

    /** @return list<string> */
    public function rejected(): array
    {
        return array_keys($this->rejected);
    }
}
