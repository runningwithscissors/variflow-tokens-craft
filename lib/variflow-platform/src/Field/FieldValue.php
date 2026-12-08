<?php

namespace BisonDigital\Variflow\Platform\Field;

/**
 * What a stored value means right now, against the live build.
 *
 *   default     nothing stored; the field default applies
 *   selected    a valid choice
 *   deprecated  resolves, but the token is being retired (still renders as before)
 *   unresolved  can't be found; the field default is shown and flagged
 */
final class FieldValue
{
    public const DEFAULT = 'default';
    public const SELECTED = 'selected';
    public const DEPRECATED = 'deprecated';
    public const UNRESOLVED = 'unresolved';

    /**
     * @param string                    $stored    exactly what's saved
     * @param string                    $effective what outputs: the resolved ref (renames followed), or the field default
     * @param array<string, mixed>|null $choice    the choice for $effective, if any
     */
    public function __construct(
        public readonly string $state,
        public readonly string $stored,
        public readonly string $effective,
        public readonly ?array $choice,
        public readonly ?string $replacement = null,
    ) {
    }

    public static function of(string $stored, FieldSettings $settings, ?ManifestView $manifest): self
    {
        $stored = trim($stored);
        $default = fn () => $manifest === null || $settings->default === '' ? null : self::resolve($settings->default, $settings, $manifest);
        if ($stored === '') {
            $choice = $default();

            return new self(self::DEFAULT, '', $choice['ref'] ?? '', $choice);
        }
        if ($manifest === null) {
            return new self(self::UNRESOLVED, $stored, '', null);
        }
        $choice = self::resolve($stored, $settings, $manifest);
        if ($choice === null) {
            $fallback = $default();

            return new self(self::UNRESOLVED, $stored, $fallback['ref'] ?? '', $fallback);
        }
        if ($choice['deprecated']) {
            return new self(self::DEPRECATED, $stored, $choice['ref'], $choice, $choice['replacement']);
        }

        return new self(self::SELECTED, $stored, $choice['ref'], $choice);
    }

    /**
     * Resolve a reference for this field, ignoring hide-deprecated: an existing value always
     * resolves if the live build still has it.
     *
     * @return array<string, mixed>|null
     */
    private static function resolve(string $ref, FieldSettings $settings, ManifestView $manifest): ?array
    {
        if (str_starts_with($ref, 'scheme:')) {
            $name = substr($ref, 7);

            return $settings->isScheme() && $manifest->scheme($name) !== null ? ChoiceSet::schemeChoice($manifest, $name) : null;
        }
        if (str_starts_with($ref, 'motion:')) {
            // A motion preset (1.5.0) of the field's kind; with no kind, either.
            $preset = $settings->isMotion() ? $manifest->motionPreset($ref) : null;
            if ($preset === null || ($settings->motionKind !== '' && $preset['kind'] !== $settings->motionKind)) {
                return null;
            }

            return ChoiceSet::motionChoice($preset);
        }
        if ($settings->isMotion()) {
            return null;
        }
        if ($settings->isVariant()) {
            // A variant of the field's group; with no group (Integration::output() without
            // options), any group's.
            $found = $manifest->variant($ref);
            if ($found === null || ($settings->component !== '' && $found[0]['group'] !== $settings->component)) {
                return null;
            }

            return ChoiceSet::variantChoice($manifest, $found[0], $found[1]);
        }
        if ($settings->isScheme()) {
            return null;
        }
        $token = $manifest->token($ref);

        return $token === null ? null : ChoiceSet::tokenChoice($manifest, $token);
    }
}
