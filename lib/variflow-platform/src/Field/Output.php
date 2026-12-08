<?php

namespace BisonDigital\Variflow\Platform\Field;

use BisonDigital\Variflow\Core\Model\Naming;

/**
 * Template output for a stored value. Reads the live manifest, so it follows new builds without
 * re-saving entries. An unresolved or empty value outputs the field default; with no default,
 * nothing (never a broken var()).
 *
 * Token field:   {f} var(--vf-…)  {f part="font-size"}  {f:value}  {f:name}  {f:label}
 * Scheme field:  {f} data-vf-scheme="dark"  {f:class}  {f:handle}  {f:name}  {f:label}
 * Variant field: {f} button:outline (the data-vf-variant value)  {f:handle}  {f:name}  {f:label}
 * Motion field (1.5.0): {f} rise (the data-vf-enter or data-vf-interact value)
 *                {f:attribute} data-vf-enter="rise"  {f:kind} entrance  {f:handle}  {f:name}  {f:label}
 */
final class Output
{
    /** @var list<string> template-debugger notes from the last call */
    public array $notes = [];

    public function render(string $stored, FieldSettings $settings, ?ManifestView $manifest, string $modifier = '', array $params = []): string
    {
        $this->notes = [];
        if ($manifest === null) {
            $this->notes[] = 'no live build yet, so this field outputs nothing.';

            return '';
        }
        $value = FieldValue::of($stored, $settings, $manifest);
        if ($value->state === FieldValue::UNRESOLVED) {
            $this->notes[] = sprintf('"%s" isn\'t in the live build; outputting the field default.', $stored);
        }
        $ref = $value->effective;
        if ($ref === '') {
            return '';
        }

        if ($modifier === 'name') {
            return $ref;
        }
        if ($modifier === 'label') {
            return (string) ($value->choice['label'] ?? '');
        }

        if ($settings->isMotion()) {
            $preset = $manifest->motionPreset($ref);
            $name = (string) substr($ref, 7);

            return match ($modifier) {
                '', 'handle' => htmlspecialchars($name, ENT_QUOTES),
                'attribute' => sprintf('%s="%s"', ($preset['kind'] ?? '') === 'interaction' ? 'data-vf-interact' : 'data-vf-enter', htmlspecialchars($name, ENT_QUOTES)),
                'kind' => (string) ($preset['kind'] ?? ''),
                default => $this->unknown($modifier),
            };
        }

        if ($settings->isVariant()) {
            // The attribute's value, so a template can put several on one element:
            // data-vf-variant="{button_style} {card_style}".
            return match ($modifier) {
                '' => htmlspecialchars($ref, ENT_QUOTES),
                'handle' => htmlspecialchars((string) substr($ref, (int) strrpos($ref, ':') + 1), ENT_QUOTES),
                default => $this->unknown($modifier),
            };
        }

        if ($settings->isScheme()) {
            $scheme = substr($ref, 7);

            return match ($modifier) {
                '' => sprintf('data-vf-scheme="%s"', htmlspecialchars($scheme, ENT_QUOTES)),
                'class' => $manifest->prefix() . '-scheme-' . $scheme,
                'handle' => $scheme,
                default => $this->unknown($modifier),
            };
        }

        $token = (array) $manifest->token($ref);
        $part = isset($params['part']) ? lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', (string) $params['part'])))) : null;

        if ($modifier === 'value') {
            $raw = $manifest->value($ref);
            if (is_array($raw)) {
                if ($part === null || ! isset($raw[$part])) {
                    $this->notes[] = 'a typography token needs part="font-size" (or another part) for :value.';

                    return '';
                }

                return $raw[$part];
            }

            return (string) $raw;
        }
        if ($modifier !== '') {
            return $this->unknown($modifier);
        }

        if (($token['type'] ?? null) === 'typography') {
            if ($part === null || ! isset(Naming::TYPOGRAPHY_SUFFIXES[$part])) {
                $this->notes[] = 'a typography token needs part="font-size" (or font-family, font-weight, line-height, letter-spacing).';

                return '';
            }

            return 'var(' . Naming::typographyVar((string) $token['cssName'], $part) . ')';
        }

        return 'var(' . $token['cssName'] . ')';
    }

    private function unknown(string $modifier): string
    {
        $this->notes[] = sprintf('":%s" isn\'t a modifier for this field.', $modifier);

        return '';
    }
}
