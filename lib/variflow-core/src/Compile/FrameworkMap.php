<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

/**
 * A framework map: CSS rules that set a framework's own variables from tokens.
 *
 * {"name","version","rules":[{"selector","set":{"--bs-btn-bg":"{color.action.primary}"},"note","optional"}],"coverage":{}}
 *
 * A value refers to a token as {name}, or {name|rgb} for the colour as an "r, g, b" triplet
 * (Bootstrap's -rgb variables). An optional rule whose tokens are missing is skipped with a
 * warning instead of failing the build.
 *
 * "layer": false writes the map's rules after the cascade layers instead of in variflow.maps.
 * A framework whose own CSS isn't layered (Bootstrap) needs it: unlayered rules always beat
 * layered ones, so a layered rule could never override them.
 */
final class FrameworkMap
{
    public const FILTERS = ['rgb'];
    private const REFERENCE = '/\{([^{}|]+)(?:\|([^{}]*))?\}/';

    /**
     * @param list<array{selector: string, set: array<string, string>, note: ?string, optional: bool}> $rules
     * @param array<string, mixed>                                                                     $coverage
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly array $rules,
        public readonly array $coverage = [],
        public readonly bool $layered = true,
    ) {
    }

    /** @throws \InvalidArgumentException when the JSON isn't a valid map */
    public static function parse(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Map JSON is invalid: ' . $e->getMessage());
        }
        if (! is_array($data) || ! is_string($data['name'] ?? null) || ! is_array($data['rules'] ?? null)) {
            throw new \InvalidArgumentException('A map needs "name" and a "rules" list.');
        }

        $rules = [];
        foreach ($data['rules'] as $i => $rule) {
            if (! is_array($rule) || ! is_string($rule['selector'] ?? null) || trim($rule['selector']) === '' || ! is_array($rule['set'] ?? null)) {
                throw new \InvalidArgumentException(sprintf('Map rule %d needs a "selector" and a "set" object.', $i));
            }
            $set = [];
            foreach ($rule['set'] as $property => $value) {
                if (! is_string($property) || (! str_starts_with($property, '--') && preg_match('/^[a-z-]+$/', $property) !== 1) || ! is_scalar($value)) {
                    throw new \InvalidArgumentException(sprintf('Map rule %d sets an invalid property or value.', $i));
                }
                $set[$property] = (string) $value;
            }
            $rules[] = [
                'selector' => trim($rule['selector']),
                'set' => $set,
                'note' => is_string($rule['note'] ?? null) ? $rule['note'] : null,
                'optional' => ($rule['optional'] ?? false) === true,
            ];
        }

        if (array_key_exists('layer', $data) && ! is_bool($data['layer'])) {
            throw new \InvalidArgumentException('A map\'s "layer" must be true or false.');
        }

        return new self($data['name'], is_scalar($data['version'] ?? null) ? (string) $data['version'] : '', $rules, is_array($data['coverage'] ?? null) ? $data['coverage'] : [], ($data['layer'] ?? true) === true);
    }

    /** "Bootstrap 5.3 (v5.3.8)", or the name alone without a version. */
    public function title(): string
    {
        return $this->version === '' ? $this->name : sprintf('%s (%s)', $this->name, $this->version);
    }

    /** @return list<array{selector: string, property: string, target: string, filter: ?string}> every {token} reference */
    public function references(): array
    {
        $refs = [];
        foreach ($this->rules as $rule) {
            foreach (self::referencesIn($rule) as $ref) {
                $refs[] = $ref;
            }
        }

        return $refs;
    }

    /**
     * @param array{selector: string, set: array<string, string>} $rule
     * @return list<array{selector: string, property: string, target: string, filter: ?string}>
     */
    public static function referencesIn(array $rule): array
    {
        $refs = [];
        foreach ($rule['set'] as $property => $value) {
            preg_match_all(self::REFERENCE, $value, $m, PREG_SET_ORDER);
            foreach ($m as $match) {
                $refs[] = ['selector' => $rule['selector'], 'property' => $property, 'target' => trim($match[1]), 'filter' => isset($match[2]) ? trim($match[2]) : null];
            }
        }

        return $refs;
    }

    /** @return list<string> token names referred to, without filters */
    public static function tokensIn(string $value): array
    {
        preg_match_all(self::REFERENCE, $value, $m);

        return array_values(array_unique(array_map('trim', $m[1])));
    }

    /**
     * Replace each {token} with var(--css-name), and each {token|rgb} with $rgb's expression.
     *
     * @param callable(string): string      $var token name => var() expression
     * @param null|callable(string): string $rgb token name => its "r, g, b" expression
     */
    public static function compileValue(string $value, callable $var, ?callable $rgb = null): string
    {
        return (string) preg_replace_callback(self::REFERENCE, function ($m) use ($var, $rgb) {
            $target = trim($m[1]);
            $filter = isset($m[2]) ? trim($m[2]) : null;
            if ($filter === 'rgb' && $rgb !== null) {
                return $rgb($target);
            }

            return $var($target);
        }, $value);
    }
}
