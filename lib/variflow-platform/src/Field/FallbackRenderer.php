<?php

namespace BisonDigital\Variflow\Platform\Field;

/**
 * The plain, accessible picker: radios (or a select), labelled, with simple previews. It works
 * without JavaScript: the radios themselves post the value. <vf-picker> takes over the posting
 * when it loads (Phase 0 convention: a hidden input in light DOM), and Phase 4b draws its own UI.
 */
final class FallbackRenderer
{
    /** @param array<string, mixed> $payload from PickerPayload::build() */
    public function render(array $payload, string $name, string $fieldLabel): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $readOnly = (bool) $payload['readOnly'];
        $state = (string) $payload['state'];
        $out = '<vf-picker class="vf-picker vf-picker--' . $e($payload['display']) . ' vf-picker--' . $e($state) . '" data-name="' . $e($name) . '" data-label="' . $e($fieldLabel) . '">';
        $out .= '<script type="application/json" class="vf-picker__payload">' . $json . '</script>';

        $current = (string) $payload['value'];
        $choices = $payload['choices'];
        // Keep an unresolved saved value postable: unchanged values always save.
        $unresolved = $state === FieldValue::UNRESOLVED || ($state === 'readonly' && $current !== '' && ! self::has($choices, $current));

        if ($readOnly) {
            $out .= '<input type="hidden" data-vf-hidden name="' . $e($name) . '" value="' . $e($current) . '">';
        }
        $disabled = $readOnly ? ' disabled' : '';

        if (! $payload['built']) {
            $out .= '<input type="hidden" data-vf-hidden name="' . $e($name) . '" value="' . $e($current) . '">';
        } elseif ($payload['display'] === 'dropdown') {
            $out .= '<select class="vf-picker__select" name="' . $e($readOnly ? '' : $name) . '" aria-label="' . $e($fieldLabel) . '"' . $disabled . '>';
            $out .= '<option value=""' . ($current === '' ? ' selected' : '') . '>' . $e(self::defaultLabel($payload)) . '</option>';
            if ($unresolved) {
                $out .= '<option value="' . $e($current) . '" selected>' . $e('Saved choice not found') . '</option>';
            }
            foreach ($choices as $choice) {
                $label = $choice['label'] . ($choice['deprecated'] ? ' (being retired)' : '');
                $out .= '<option value="' . $e($choice['ref']) . '"' . ($choice['ref'] === $payload['effective'] && $current !== '' && ! $unresolved ? ' selected' : '') . '>' . $e($label) . '</option>';
            }
            $out .= '</select>';
        } else {
            $out .= '<fieldset class="vf-picker__choices"' . $disabled . '><legend class="vf-picker__legend">' . $e($fieldLabel) . '</legend>';
            $out .= $this->radio($name, '', self::defaultLabel($payload), null, $current === '', $readOnly);
            if ($unresolved) {
                $out .= $this->radio($name, $current, 'Saved choice not found', null, true, $readOnly);
            }
            foreach ($choices as $choice) {
                $label = $choice['label'] . ($choice['deprecated'] ? ' (being retired)' : '');
                $out .= $this->radio($name, $choice['ref'], $label, $choice['preview'], $current !== '' && ! $unresolved && $choice['ref'] === $payload['effective'], $readOnly);
            }
            $out .= '</fieldset>';
        }

        $message = $payload['messages']['state'] ?? null;
        if ($message !== null) {
            $out .= '<p class="vf-picker__message" role="status">' . $e($message) . '</p>';
        }

        return $out . '</vf-picker>';
    }

    /** @param array<string, mixed>|null $preview */
    private function radio(string $name, string $value, string $label, ?array $preview, bool $checked, bool $readOnly): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);

        return '<label class="vf-picker__choice">'
            . '<input type="radio" name="' . $e($readOnly ? '' : $name) . '" value="' . $e($value) . '"' . ($checked ? ' checked' : '') . '>'
            . $this->swatch($preview)
            . '<span class="vf-picker__label">' . $e($label) . '</span></label>';
    }

    /** @param array<string, mixed>|null $preview */
    private function swatch(?array $preview): string
    {
        $color = match ($preview['kind'] ?? null) {
            'color' => $preview['value'] ?? null,
            'scheme' => $preview['surface'] ?? null,
            'variant' => $preview['fill'] ?? null,
            default => null,
        };
        if (! self::isColour($color)) {
            return '';
        }
        $accent = match ($preview['kind'] ?? '') {
            'scheme' => self::isColour($preview['action'] ?? null) ? $preview['action'] : null,
            'variant' => self::isColour($preview['border'] ?? null) ? $preview['border'] : null,
            default => null,
        };

        return '<span class="vf-picker__swatch" aria-hidden="true" style="display:inline-block;width:1.25em;height:1.25em;border-radius:4px;vertical-align:middle;margin:0 .4em;box-shadow:inset 0 0 0 1px rgba(0,0,0,.2);background:'
            . htmlspecialchars($color, ENT_QUOTES)
            . ($accent === null ? '' : ';border-right:.45em solid ' . htmlspecialchars($accent, ENT_QUOTES))
            . '"></span>';
    }

    /**
     * A colour that's safe in a style attribute: a hex, or one colour function whose arguments
     * can't end the declaration or load anything (no ; { } < > \ quotes, url() or nested calls).
     */
    public static function isColour(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) <= 120
            && preg_match('/^(#[0-9a-f]{3,8}|(rgba?|hsla?|oklch|oklab|color)\([0-9a-z.,%\s\/+-]*\))$/i', trim($value)) === 1;
    }

    /** @param array<string, mixed> $payload */
    private static function defaultLabel(array $payload): string
    {
        return $payload['default'] === null ? 'None' : 'Default (' . $payload['default']['label'] . ')';
    }

    /** @param list<array<string, mixed>> $choices */
    private static function has(array $choices, string $ref): bool
    {
        foreach ($choices as $c) {
            if ($c['ref'] === $ref) {
                return true;
            }
        }

        return false;
    }
}
