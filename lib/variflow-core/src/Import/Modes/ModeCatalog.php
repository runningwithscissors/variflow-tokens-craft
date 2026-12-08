<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

/**
 * What a reader found in a design-token export: token layers (Tokens Studio sets, DTCG files,
 * resolver sets and contexts) and the mode groups that pick between them.
 *
 * A mode's tokens are every common layer plus the layers of one mode per group, merged in layer
 * order, later layers winning. Layers are DTCG trees (Tokens Studio sets already converted).
 */
final class ModeCatalog
{
    public const FORMAT_TOKENS_STUDIO = 'tokens-studio';
    public const FORMAT_DTCG = 'dtcg';
    public const FORMAT_RESOLVER = 'dtcg-resolver';

    /**
     * @param array<string, \stdClass>                  $layers layer name => DTCG tree, in merge order
     * @param list<string>                               $common layers every mode includes
     * @param array<string, array<string, list<string>>> $groups group => mode => layer names
     * @param list<string>                               $files  the files read
     * @param list<string>                               $notes  warnings from reading the files
     * @param array<string, string>                      $defaults group => the mode the export marks as its default
     */
    public function __construct(
        public readonly string $format,
        public readonly array $layers,
        public readonly array $common,
        public readonly array $groups,
        public readonly array $files = [],
        public readonly array $notes = [],
        public readonly array $defaults = [],
    ) {
    }

    /** Groups with two or more modes: the ones that could become schemes. @return list<string> */
    public function modeGroups(): array
    {
        return array_values(array_filter(array_keys($this->groups), fn ($g) => count($this->groups[$g]) > 1));
    }

    /** A group's name as given, matched without regard to case, spaces or punctuation. */
    public function findGroup(string $name): ?string
    {
        return self::match($name, array_keys($this->groups));
    }

    public function findMode(string $group, string $mode): ?string
    {
        return self::match($mode, array_keys($this->groups[$group] ?? []));
    }

    /**
     * The merged tree for one choice of mode per group (missing groups use their first mode).
     *
     * @param array<string, string> $choice group => mode
     */
    public function tree(array $choice): \stdClass
    {
        $wanted = array_fill_keys($this->common, true);
        foreach ($this->groups as $group => $modes) {
            $mode = $choice[$group] ?? array_key_first($modes);
            foreach ($modes[$mode] ?? [] as $layer) {
                $wanted[$layer] = true;
            }
        }
        $out = new \stdClass();
        foreach ($this->layers as $name => $layer) {
            if (isset($wanted[$name])) {
                TokenTree::merge($out, TokenTree::copy($layer));
            }
        }

        return $out;
    }

    /** @param list<string> $names */
    private static function match(string $wanted, array $names): ?string
    {
        foreach ($names as $name) {
            if ((string) $name === $wanted) {
                return (string) $name;
            }
        }
        $key = TokenTree::slug($wanted);
        foreach ($names as $name) {
            if (TokenTree::slug((string) $name) === $key) {
                return (string) $name;
            }
        }

        return null;
    }
}
