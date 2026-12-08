<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * Everything <vf-picker> needs for one value: the choices with their labels and previews, the
 * current value and its state, the default, and the editor-facing messages. Get one from
 * Integration::picker(); draw it with Integration::render(). Public API (1.2.0), stable until 2.0.
 *
 * `payload` is the picker's own data contract, the JSON <vf-picker> reads. Its documented keys
 * (DEVELOPERS.md) are stable: mode, display, value, state, effective, default, choices (ref,
 * label, deprecated, preview) and messages. Read them if your editor draws its own summary of
 * the value; don't depend on anything else in it.
 */
final class PickerConfig
{
    /**
     * @internal Use Integration::picker().
     *
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly array $payload,
        public readonly string $inputName,
        public readonly string $label,
    ) {
    }

    /** The value as stored (trimmed); "" when nothing is stored. */
    public function value(): string
    {
        return (string) ($this->payload['value'] ?? '');
    }

    /** @return array{name: string, label: string, payload: array<string, mixed>} for JSON */
    public function toArray(): array
    {
        return ['name' => $this->inputName, 'label' => $this->label, 'payload' => $this->payload];
    }
}
