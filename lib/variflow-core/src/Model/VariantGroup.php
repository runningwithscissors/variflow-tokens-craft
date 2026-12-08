<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * A component group with variants (1.3.0): `$extensions.variflow.variants` and
 * `defaultVariant` on a group under `component` ("component.button"). Its key, the group's path
 * without "component.", names it in markup: data-vf-variant="button:outline".
 *
 * The default variant is the group's own values: what an element shows without the attribute.
 */
final class VariantGroup
{
    public const ROOT = 'component';

    /**
     * @param array<string, Variant> $variants name => variant, in file order
     */
    public function __construct(
        public readonly string $group,
        public readonly string $label,
        public readonly ?string $defaultVariant,
        public readonly array $variants,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
        public readonly ?int $defaultLine = null,
    ) {
    }

    /** The key data-vf-variant uses: "component.nav.link" → "nav.link". */
    public function key(): string
    {
        return self::keyOf($this->group);
    }

    public static function keyOf(string $group): string
    {
        return str_starts_with($group, self::ROOT . '.') ? substr($group, strlen(self::ROOT) + 1) : $group;
    }

    public static function groupOf(string $key): string
    {
        return self::ROOT . '.' . $key;
    }

    public function variant(string $name): ?Variant
    {
        return $this->variants[$name] ?? null;
    }

    /** "button:outline" */
    public function ref(string $variant): string
    {
        return $this->key() . Reference::VARIANT_SEPARATOR . $variant;
    }

    /** Whether a token sits inside this group (at any depth). */
    public function owns(string $token): bool
    {
        return str_starts_with($token, $this->group . '.');
    }

    /** @return list<string> every token any variant overrides, sorted */
    public function overridden(): array
    {
        $out = [];
        foreach ($this->variants as $variant) {
            foreach (array_keys($variant->overrides) as $token) {
                $out[(string) $token] = true;
            }
        }
        $names = array_keys($out);
        sort($names);

        return $names;
    }
}
