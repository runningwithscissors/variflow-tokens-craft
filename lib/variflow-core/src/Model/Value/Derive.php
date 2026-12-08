<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model\Value;

use BisonDigital\Variflow\Core\Model\Reference;

/**
 * $extensions.variflow.derive: {from, mix, amount, space?}, compiled to
 * color-mix(in <space>, var(--from), <mix> <amount × 100>%). Kept as written; problems() says
 * what's wrong with its shape, and the validator reports them as derive_invalid.
 */
final class Derive
{
    public const KEYWORDS = ['black', 'white', 'transparent'];
    public const SPACES = ['oklch', 'oklab', 'srgb'];

    public function __construct(
        public readonly mixed $from,
        public readonly mixed $mix,
        public readonly mixed $amount,
        public readonly mixed $space = 'oklch',
    ) {
    }

    public static function fromRaw(mixed $raw): self
    {
        if (! $raw instanceof \stdClass) {
            return new self(null, null, null, null);
        }

        return new self($raw->from ?? null, $raw->mix ?? null, $raw->amount ?? null, $raw->space ?? 'oklch');
    }

    public function fromName(): ?string
    {
        return is_string($this->from) && trim($this->from) !== '' ? (Reference::aliasTarget($this->from) ?? trim($this->from)) : null;
    }

    public function mixKeyword(): ?string
    {
        return is_string($this->mix) && in_array(strtolower(trim($this->mix)), self::KEYWORDS, true) ? strtolower(trim($this->mix)) : null;
    }

    public function mixHex(): ?string
    {
        return is_string($this->mix) && preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', trim($this->mix)) === 1 ? strtolower(trim($this->mix)) : null;
    }

    /** The token a mix refers to: "{name}" or a bare name that isn't a keyword or hex. */
    public function mixToken(): ?string
    {
        if (! is_string($this->mix) || $this->mixKeyword() !== null || $this->mixHex() !== null || trim($this->mix) === '') {
            return null;
        }

        return Reference::aliasTarget($this->mix) ?? trim($this->mix);
    }

    /** @return list<string> token names this derivation depends on */
    public function references(): array
    {
        return array_values(array_unique(array_filter([$this->fromName(), $this->mixToken()])));
    }

    public function amountValue(): float
    {
        return (float) $this->amount;
    }

    public function spaceValue(): string
    {
        return is_string($this->space) ? $this->space : 'oklch';
    }

    /** @return list<string> shape problems, empty when well formed */
    public function problems(): array
    {
        $problems = [];
        if ($this->fromName() === null) {
            $problems[] = '"from" must name a colour token';
        }
        if ($this->mixKeyword() === null && $this->mixHex() === null && $this->mixToken() === null) {
            $problems[] = '"mix" must be black, white, transparent, a hex colour or a token reference';
        }
        if (! (is_int($this->amount) || is_float($this->amount)) || $this->amount < 0 || $this->amount > 1) {
            $problems[] = '"amount" must be a number from 0 to 1';
        }
        if (! is_string($this->space) || ! in_array($this->space, self::SPACES, true)) {
            $problems[] = sprintf('"space" must be one of %s', implode(', ', self::SPACES));
        }

        return $problems;
    }

    public function toArray(): array
    {
        return ['from' => $this->from, 'mix' => $this->mix, 'amount' => $this->amount, 'space' => $this->space];
    }
}
