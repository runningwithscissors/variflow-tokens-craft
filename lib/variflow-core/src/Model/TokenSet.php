<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

use BisonDigital\Variflow\Core\Validate\Issue;

/**
 * An immutable, loaded token set: one file, or a base file merged with a site file.
 */
final class TokenSet
{
    public const FORMAT_DTCG = 'dtcg';
    public const FORMAT_TOKENS_STUDIO = 'tokens_studio';

    /**
     * @param array<string, Token>  $tokens
     * @param array<string, Scheme> $schemes
     * @param list<ContrastPair>    $contrastPairs
     * @param array<string, Rename> $renames old name => rename
     * @param list<Issue>           $parseIssues issues found while loading; every validate() includes them
     * @param LayoutPresets|null    $presets     the grid group's layout presets, when the file has any (1.3.0)
     * @param array<string, VariantGroup> $variantGroups component groups with variants, by group path (1.3.0)
     * @param array<string, array{label: ?string, description: ?string}> $groups groups with a label or a
     *        $description, by path, in file order (1.3.0: pickers head their groups with them)
     * @param array<string, Asset> $assets named files (a logo…), by name, in file order (1.4.0)
     * @param MotionPresets|null   $motion the motion group's presets and reduced-motion settings, when the file has any (1.5.0)
     */
    public function __construct(
        public readonly array $tokens,
        public readonly array $schemes = [],
        public readonly ?string $defaultScheme = null,
        public readonly ?MetaLocation $defaultSchemeLocation = null,
        public readonly array $contrastPairs = [],
        public readonly array $renames = [],
        public readonly string $sourceFormat = self::FORMAT_DTCG,
        public readonly array $parseIssues = [],
        public readonly ?LayoutPresets $presets = null,
        public readonly array $variantGroups = [],
        public readonly array $groups = [],
        public readonly array $assets = [],
        public readonly ?MotionPresets $motion = null,
    ) {
    }

    /**
     * Whether the file has a motion preset (1.5.0) by this name: an entrance or an interaction,
     * as written. Usage checks read it; Motion\MotionReader says whether it's valid.
     */
    public function hasMotionPreset(string $name): bool
    {
        return isset(($this->motion?->names() ?? [])[$name]);
    }

    public function asset(string $name): ?Asset
    {
        return $this->assets[$name] ?? null;
    }

    /**
     * The asset's value under a scheme: the scheme's file when it swaps one, else the asset's own.
     * A null or unknown scheme gives the asset's own value. Null for an unknown asset.
     */
    public function assetFor(string $name, ?string $scheme = null): mixed
    {
        $asset = $this->assets[$name] ?? null;
        if ($asset === null) {
            return null;
        }
        $override = $scheme === null ? null : $this->scheme($scheme)?->asset($name);

        return $override !== null ? $override->value : $asset->value;
    }

    /**
     * Assets some scheme swaps, in file order. Every scheme block redeclares these, so a Light
     * section inside a Dark one gets the Light file back.
     *
     * @return list<string>
     */
    public function varyingAssets(): array
    {
        $out = [];
        foreach (array_keys($this->assets) as $name) {
            foreach ($this->schemes as $scheme) {
                if ($scheme->asset($name) !== null) {
                    $out[] = $name;
                    break;
                }
            }
        }

        return $out;
    }

    /** The variant group with this path ("component.button") or key ("button"). */
    public function variantGroup(string $groupOrKey): ?VariantGroup
    {
        return $this->variantGroups[$groupOrKey] ?? $this->variantGroups[VariantGroup::groupOf($groupOrKey)] ?? null;
    }

    /**
     * The group and variant a variant reference ("button:outline") names, or null.
     *
     * @return array{0: VariantGroup, 1: Variant}|null
     */
    public function variant(string $reference): ?array
    {
        $parts = explode(Reference::VARIANT_SEPARATOR, trim($reference));
        if (count($parts) !== 2) {
            return null;
        }
        $group = $this->variantGroups[VariantGroup::groupOf($parts[0])] ?? null;
        $variant = $group?->variant($parts[1]);

        return $group === null || $variant === null ? null : [$group, $variant];
    }

    public function has(string $name): bool
    {
        return isset($this->tokens[$name]);
    }

    public function get(string $name): ?Token
    {
        return $this->tokens[$name] ?? null;
    }

    public function scheme(string $name): ?Scheme
    {
        return $this->schemes[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->tokens);
    }

    /**
     * Follow renames from $name to the final name. Returns null for a rename loop.
     * Returns $name itself when it isn't renamed.
     */
    public function followRenames(string $name): ?string
    {
        $seen = [];
        while (! isset($this->tokens[$name]) && isset($this->renames[$name])) {
            if (isset($seen[$name])) {
                return null;
            }
            $seen[$name] = true;
            $name = $this->renames[$name]->to;
        }

        return $name;
    }

    /** True when $name is a token, or resolves to one through renames. */
    public function resolvesToToken(string $name): bool
    {
        $final = $this->followRenames($name);

        return $final !== null && isset($this->tokens[$final]);
    }
}
