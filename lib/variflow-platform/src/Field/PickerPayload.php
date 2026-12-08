<?php

namespace BisonDigital\Variflow\Platform\Field;

/**
 * The JSON contract between the fieldtype and <vf-picker> (Phase 4b draws it). Editor-facing
 * only: labels and previews, never token names.
 */
final class PickerPayload
{
    /** @return array<string, mixed> */
    public static function build(FieldSettings $settings, ?ManifestView $manifest, string $stored, bool $compact = false, bool $readOnly = false): array
    {
        $value = FieldValue::of($stored, $settings, $manifest);
        $choices = $manifest === null ? [] : ChoiceSet::for($settings, $manifest)->choices;

        // An existing value is always shown, even when new selections hide it: a retiring token,
        // or (1.3.0) a hidden one, which the picker shows only as the current value.
        if ($value->choice !== null && ($value->state === FieldValue::DEPRECATED || ! empty($value->choice['hidden'])) && ! self::contains($choices, $value->choice['ref'])) {
            $choices[] = $value->choice;
        }
        $default = $manifest === null || $settings->default === '' ? null : FieldValue::of('', $settings, $manifest)->choice;

        return [
            'mode' => $settings->mode,
            'display' => $compact ? 'compact' : $settings->display,
            'compact' => $compact,
            'readOnly' => $readOnly,
            'built' => $manifest !== null,
            'value' => $value->stored,
            'state' => $readOnly ? 'readonly' : $value->state,
            'effective' => $value->effective,
            'default' => $default === null ? null : ['ref' => $default['ref'], 'label' => $default['label']],
            'replacement' => $value->replacement,
            'choices' => $choices,
            'messages' => self::messages($settings, $manifest, $value, $default, $readOnly, $choices),
        ] + self::groups($manifest, $choices);
    }

    /**
     * The headings (1.3.0) the token file gives the choices' groups: `groups` = path => {label,
     * description}, for a picker that groups a long list. Left out when there are none.
     *
     * @param list<array<string, mixed>> $choices
     * @return array<string, mixed>
     */
    private static function groups(?ManifestView $manifest, array $choices): array
    {
        $out = [];
        foreach ($manifest?->groups() ?? [] as $path => $meta) {
            foreach ($choices as $choice) {
                if (str_starts_with((string) $choice['ref'], $path . '.')) {
                    $out[$path] = ['label' => $meta['label'] ?? null, 'description' => $meta['description'] ?? null];
                    break;
                }
            }
        }

        return $out === [] ? [] : ['groups' => $out];
    }

    /**
     * The editor-facing copy, as in the "Picker states" artboard (7b). `state` describes the saved
     * value; `default` is the line shown once the editor clears their choice; `fix` labels the
     * state's one-click fix, if it has one; `reset` labels the "back to the default" button.
     *
     * @param array<string, mixed>|null       $default
     * @param list<array<string, mixed>>      $choices
     * @return array<string, string|null>
     */
    private static function messages(FieldSettings $settings, ?ManifestView $manifest, FieldValue $value, ?array $default, bool $readOnly, array $choices): array
    {
        $scheme = $settings->isScheme();
        $thing = match (true) {
            $scheme => 'look',
            $settings->isVariant() => 'style',
            $settings->isMotion() => 'motion',
            $settings->types === ['color'] || self::all($choices, 'color') => 'colour',
            $settings->types === ['dimension'] || self::all($choices, 'dimension') => 'size',
            default => 'option',
        };
        $defaultLabel = $default['label'] ?? null;
        $usingDefault = $defaultLabel === null ? null : sprintf('Using the default: %s.', $defaultLabel);
        $replacement = null;
        if ($value->state === FieldValue::DEPRECATED && $value->replacement !== null) {
            foreach ($choices as $choice) {
                if ($choice['ref'] === $value->replacement) {
                    $replacement = (string) $choice['label'];
                }
            }
        }
        $label = (string) ($value->choice['label'] ?? '');
        $state = match (true) {
            $manifest === null => 'Tokens aren\'t built yet, so there\'s nothing to choose from. Any saved choice is kept.',
            $readOnly => 'Locked. Ask your site admin to change this.',
            $value->state === FieldValue::DEFAULT => $usingDefault,
            $value->state === FieldValue::DEPRECATED && $scheme => sprintf('"%s" is being retired. This section still looks the same; choose another look when you can.', $label),
            $value->state === FieldValue::DEPRECATED && $replacement !== null && $thing !== 'colour' => sprintf('"%s" is being retired. %s is the closest.', $label, $replacement),
            $value->state === FieldValue::DEPRECATED => sprintf('"%s" is being retired. It still shows on the site.', $label),
            $value->state === FieldValue::UNRESOLVED && $scheme => $defaultLabel === null
                ? 'The saved look was removed. Nothing is shown until you pick one.'
                : sprintf('The saved look was removed. Showing %s until you pick one.', $defaultLabel),
            $value->state === FieldValue::UNRESOLVED => $defaultLabel === null
                ? sprintf('We couldn’t find the saved %s. Nothing is shown until you choose.', $thing)
                : sprintf('We couldn’t find the saved %s. Showing %s (the default) until you choose.', $thing, $defaultLabel),
            default => null,
        };
        $fix = null;
        if (! $readOnly && $manifest !== null && $replacement !== null) {
            $fix = sprintf('Switch to %s', $replacement);
        } elseif (! $readOnly && $manifest !== null && $value->state === FieldValue::UNRESOLVED) {
            $fix = sprintf('Choose a %s', $thing);
        }

        // Going back to the field default (or to nothing) once a choice is made.
        $reset = $readOnly || $manifest === null ? null : ($defaultLabel === null ? 'Clear' : sprintf('Use the default (%s)', $defaultLabel));

        return ['state' => $state, 'fix' => $fix, 'default' => $usingDefault, 'reset' => $reset];
    }

    /** @param list<array<string, mixed>> $choices */
    private static function all(array $choices, string $kind): bool
    {
        foreach ($choices as $choice) {
            if (($choice['preview']['kind'] ?? null) !== $kind) {
                return false;
            }
        }

        return $choices !== [];
    }

    /** @param list<array<string, mixed>> $choices */
    private static function contains(array $choices, string $ref): bool
    {
        foreach ($choices as $choice) {
            if ($choice['ref'] === $ref) {
                return true;
            }
        }

        return false;
    }
}
