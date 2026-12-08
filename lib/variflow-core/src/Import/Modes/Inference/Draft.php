<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

use BisonDigital\Variflow\Core\Import\Modes\TokenTree;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Model\Value\Value;
use BisonDigital\Variflow\Core\Variflow;

/**
 * A read-only view of an import draft for the inference rules: each token's raw value in each
 * scheme, its resolved value, what the export said about it (its collection or set, its original
 * name) and which modes lacked it.
 */
final class Draft
{
    /** @var list<?string> scheme names, the default first; [null] when the draft has no schemes */
    public readonly array $schemes;
    /** @var array<string, array<string, ?Value>> */
    private array $resolved = [];
    /** @var array<string, \stdClass> name => token node */
    private array $nodes = [];

    /**
     * @param array<string, string>        $labels    scheme name => label (the mode's name)
     * @param array<string, array<string, true>> $missing scheme name => tokens that mode didn't have
     * @param array<string, list<string>>  $layers    token => the export's collections, files or sets it came from
     * @param array<string, list<string>>  $originals token => its name's segments as exported, when they changed
     * @param string                       $format    the export's format (ModeCatalog::FORMAT_*)
     */
    public function __construct(
        public readonly \stdClass $doc,
        public readonly TokenSet $set,
        private readonly Variflow $core,
        public readonly array $labels = [],
        public readonly array $missing = [],
        public readonly array $layers = [],
        public readonly array $originals = [],
        public readonly string $format = 'dtcg',
    ) {
        $schemes = array_keys($set->schemes);
        if ($set->defaultScheme !== null && in_array($set->defaultScheme, $schemes, true)) {
            $schemes = [$set->defaultScheme, ...array_values(array_filter($schemes, fn ($s) => $s !== $set->defaultScheme))];
        }
        $this->schemes = $schemes === [] ? [null] : array_map('strval', $schemes);
        foreach (TokenTree::flatten($doc) as $name => $entry) {
            $this->nodes[$name] = $entry['node'];
        }
    }

    /** @return list<string> token names in document order */
    public function names(): array
    {
        return array_values(array_filter(array_keys($this->nodes), fn ($n) => $this->set->has($n)));
    }

    public function node(string $name): ?\stdClass
    {
        return $this->nodes[$name] ?? null;
    }

    /** $extensions.variflow.<key> as exported, or null. */
    public function meta(string $name, string $key): mixed
    {
        $node = $this->nodes[$name] ?? null;
        $variflow = $node?->{'$extensions'}->variflow ?? null;

        return $variflow instanceof \stdClass && property_exists($variflow, $key) ? $variflow->$key : null;
    }

    /** The value as written in a scheme: its override, else the base value. */
    public function raw(string $name, ?string $scheme): mixed
    {
        if ($scheme !== null) {
            $overrides = $this->doc->{'$extensions'}->variflow->schemes->$scheme->overrides ?? null;
            if ($overrides instanceof \stdClass && property_exists($overrides, $name)) {
                return $overrides->$name;
            }
        }

        return ($this->nodes[$name] ?? null)?->{'$value'};
    }

    public static function isReference(mixed $raw): bool
    {
        return is_string($raw) && Reference::aliasTarget($raw) !== null;
    }

    /** Whether the raw value is a reference in every scheme ("all"), in some ("some") or in none ("none"). */
    public function referenceIn(string $name): string
    {
        $refs = 0;
        foreach ($this->schemes as $scheme) {
            $refs += self::isReference($this->raw($name, $scheme)) ? 1 : 0;
        }

        return $refs === 0 ? 'none' : ($refs === count($this->schemes) ? 'all' : 'some');
    }

    /** True when the raw value is the same in every scheme. */
    public function sameEverywhere(string $name): bool
    {
        $first = null;
        foreach ($this->schemes as $scheme) {
            $c = TokenTree::canonical($this->raw($name, $scheme));
            if ($first !== null && $c !== $first) {
                return false;
            }
            $first = $c;
        }

        return true;
    }

    public function resolved(string $name, ?string $scheme): ?Value
    {
        $key = $scheme ?? '';
        if (! isset($this->resolved[$name]) || ! array_key_exists($key, $this->resolved[$name])) {
            $r = $this->core->resolve($this->set, $name, $scheme);
            $this->resolved[$name][$key] = $r->resolved ? $r->value : null;
        }

        return $this->resolved[$name][$key];
    }

    /** @return ?array<string, Color> scheme => colour, or null when it isn't a colour in every scheme */
    public function colors(string $name): ?array
    {
        $token = $this->set->get($name);
        if ($token === null || ($token->type !== null && $token->type !== TokenType::Color)) {
            return null;
        }
        $out = [];
        foreach ($this->schemes as $scheme) {
            $v = $this->resolved($name, $scheme);
            if (! $v instanceof Color) {
                return null;
            }
            $out[$scheme ?? ''] = $v;
        }

        return $out;
    }

    public function isColor(string $name): bool
    {
        return $this->colors($name) !== null;
    }

    /** @return list<string> the schemes (labels) whose mode lacked the token */
    public function missingIn(string $name): array
    {
        $out = [];
        foreach ($this->missing as $scheme => $names) {
            if (isset($names[$name])) {
                $out[] = $this->label($scheme);
            }
        }

        return $out;
    }

    public function label(?string $scheme): string
    {
        return $scheme === null ? 'the file' : ($this->labels[$scheme] ?? $scheme);
    }
}
