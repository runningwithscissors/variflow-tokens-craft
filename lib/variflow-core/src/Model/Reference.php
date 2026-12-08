<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * A reference to a token ("color.action.primary"), a scheme ("scheme:dark"), a component
 * variant ("button:outline", 1.3.0) or a motion preset ("motion:rise", 1.5.0). The only place
 * reference strings are parsed or built.
 *
 * A variant reference is the value of the data-vf-variant attribute: the component key (the
 * group's path under component.*), a colon, the variant's name. Token names can't contain a
 * colon, so any other string with one is a variant; the component key "scheme" is reserved.
 */
final class Reference
{
    public const SCHEME_PREFIX = 'scheme:';
    /** A motion preset (1.5.0): an entrance or an interaction, by name. The component key "motion" is reserved too. */
    public const MOTION_PREFIX = 'motion:';
    public const VARIANT_SEPARATOR = ':';
    public const VARIANT_NAME_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    private function __construct(
        public readonly bool $isScheme,
        public readonly string $name,
        public readonly bool $isVariant = false,
        public readonly bool $isMotion = false,
    ) {
    }

    public static function token(string $name): self
    {
        if (! Naming::isValidName($name)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid token name.', $name));
        }

        return new self(false, $name);
    }

    public static function scheme(string $name): self
    {
        if (! Naming::isValidSegment($name)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid scheme name.', $name));
        }

        return new self(true, $name);
    }

    /**
     * A motion preset (1.5.0): "rise" → "motion:rise". Names are slugs, as variant names.
     *
     * @throws \InvalidArgumentException
     */
    public static function motion(string $name): self
    {
        if (preg_match(self::VARIANT_NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid motion preset name.', $name));
        }

        return new self(false, $name, false, true);
    }

    /**
     * A component variant: "button" + "outline" → "button:outline".
     *
     * @throws \InvalidArgumentException
     */
    public static function variant(string $component, string $variant): self
    {
        if (! Naming::isValidName($component) || $component === 'scheme' || $component === 'motion') {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid component key.', $component));
        }
        if (preg_match(self::VARIANT_NAME_PATTERN, $variant) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid variant name.', $variant));
        }

        return new self(false, $component . self::VARIANT_SEPARATOR . $variant, true);
    }

    /**
     * Parse a canonical reference string.
     *
     * @throws \InvalidArgumentException
     */
    public static function parse(string $reference): self
    {
        if (str_starts_with($reference, self::SCHEME_PREFIX)) {
            return self::scheme(substr($reference, strlen(self::SCHEME_PREFIX)));
        }
        if (str_starts_with($reference, self::MOTION_PREFIX)) {
            return self::motion(substr($reference, strlen(self::MOTION_PREFIX)));
        }
        if (str_contains($reference, self::VARIANT_SEPARATOR)) {
            $parts = explode(self::VARIANT_SEPARATOR, $reference);
            if (count($parts) !== 2) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a valid variant reference.', $reference));
            }

            return self::variant($parts[0], $parts[1]);
        }

        return self::token($reference);
    }

    /** Whether a string looks like a variant reference ("button:outline"), valid or not. */
    public static function looksLikeVariant(string $reference): bool
    {
        $reference = trim($reference);

        return str_contains($reference, self::VARIANT_SEPARATOR) && ! str_starts_with($reference, self::SCHEME_PREFIX) && ! str_starts_with($reference, self::MOTION_PREFIX);
    }

    /** For a variant: the component key ("button"). */
    public function component(): ?string
    {
        return $this->isVariant ? explode(self::VARIANT_SEPARATOR, $this->name)[0] : null;
    }

    /** For a variant: the variant's name ("outline"). */
    public function variantName(): ?string
    {
        return $this->isVariant ? explode(self::VARIANT_SEPARATOR, $this->name)[1] : null;
    }

    /**
     * Parse DTCG alias syntax: "{color.action.primary}".
     *
     * @throws \InvalidArgumentException
     */
    public static function fromAlias(string $alias): self
    {
        $name = self::aliasTarget($alias);
        if ($name === null) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an alias.', $alias));
        }

        return self::token($name);
    }

    /**
     * The target name of an alias string, or null if the string isn't an alias.
     * The name itself isn't validated here; a bad name simply won't resolve.
     */
    public static function aliasTarget(string $value): ?string
    {
        if (preg_match('/^\{([^{}]+)\}$/', trim($value), $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }

    public function isToken(): bool
    {
        return ! $this->isScheme && ! $this->isVariant && ! $this->isMotion;
    }

    public function toString(): string
    {
        return match (true) {
            $this->isScheme => self::SCHEME_PREFIX . $this->name,
            $this->isMotion => self::MOTION_PREFIX . $this->name,
            default => $this->name,
        };
    }

    public function toAlias(): string
    {
        if (! $this->isToken()) {
            throw new \LogicException('Only tokens have an alias form.');
        }

        return '{' . $this->name . '}';
    }

    public function equals(self $other): bool
    {
        return $this->isScheme === $other->isScheme && $this->isVariant === $other->isVariant && $this->isMotion === $other->isMotion && $this->name === $other->name;
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
