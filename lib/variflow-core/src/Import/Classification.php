<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

use BisonDigital\Variflow\Core\Model\Tier;
use BisonDigital\Variflow\Core\Model\TokenType;

/**
 * A person's decisions about an import, keyed by the original custom property name
 * ("--bs-primary"). Each decision may set:
 *
 * - include: false leaves a token out; true promotes an unclassified :root property;
 * - name:    the token name to use instead of the suggestion;
 * - type:    the DTCG type (re-reads the CSS value as that type);
 * - tier:    primitive, semantic or component.
 *
 * Built from untrusted form data, so fromArray() drops anything it doesn't recognise.
 */
final class Classification
{
    /** Types a single CSS value can be imported as. */
    public const TYPES = ['color', 'dimension', 'number', 'duration', 'fontFamily', 'fontWeight', 'shadow', 'cubicBezier', 'transition'];

    /** @param array<string, array{include?: bool, name?: string, type?: string, tier?: string}> $decisions */
    public function __construct(public readonly array $decisions = [])
    {
    }

    /** @param mixed $raw e.g. ['--bs-primary' => ['include' => 'y', 'name' => 'color.brand', 'type' => 'color', 'tier' => 'primitive']] */
    public static function fromArray(mixed $raw): self
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $original => $d) {
            if (! is_string($original) || ! str_starts_with($original, '--') || ! is_array($d)) {
                continue;
            }
            $decision = [];
            if (array_key_exists('include', $d)) {
                $decision['include'] = in_array($d['include'], [true, 1, '1', 'y', 'yes', 'on', 'true'], true);
            }
            if (is_string($d['name'] ?? null) && trim($d['name']) !== '') {
                $decision['name'] = trim($d['name']);
            }
            if (is_string($d['type'] ?? null) && in_array($d['type'], self::TYPES, true)) {
                $decision['type'] = $d['type'];
            }
            if (is_string($d['tier'] ?? null) && Tier::tryFrom($d['tier']) !== null) {
                $decision['tier'] = $d['tier'];
            }
            if ($decision !== []) {
                $out[$original] = $decision;
            }
        }

        return new self($out);
    }

    /** @return array{include?: bool, name?: string, type?: string, tier?: string} */
    public function for(string $original): array
    {
        return $this->decisions[$original] ?? [];
    }

    public function type(string $original): ?TokenType
    {
        $type = $this->decisions[$original]['type'] ?? null;

        return $type === null ? null : TokenType::from($type);
    }
}
