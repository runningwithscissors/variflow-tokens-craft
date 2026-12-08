<?php

namespace BisonDigital\Variflow\Craft\fields;

use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\FieldValue;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Field\Output;

/**
 * A Variflow field's value, as text (TokenValue wraps it for Twig). It reads the live build each time it renders, so it
 * follows new builds without re-saving entries, and an unresolved or empty value outputs the
 * field default (or nothing). The same output as EE's tag and modifiers:
 *
 *   {{ entry.brandColor }}                         var(--vf-color-action-primary)
 *   {{ entry.heading.render({part: 'font-size'}) }} a typography token's part
 *   {{ entry.brandColor.value }}                   the resolved value (#1d4ed8)
 *   {{ entry.theme }}                              data-vf-scheme="dark"
 *   {{ entry.theme.class }} / .handle               vf-scheme-dark / dark
 *   {{ entry.buttonStyle }}                        button:outline (a data-vf-variant value)
 *   {{ entry.entrance }}                           rise (a data-vf-enter or data-vf-interact value, 1.5.0)
 *   {{ entry.entrance.attribute }} / .kind          data-vf-enter="rise" / entrance
 *   .name / .label                                 the reference / its label
 *   .stored / .isEmpty()                           what's saved / whether nothing is
 *
 * Never throws: problems go to $log (Craft's log, category "variflow").
 */
final class TokenOutput implements \Stringable
{
    /**
     * @param \Closure(): ?ManifestView      $manifest the live build's manifest for the element's site
     * @param (\Closure(string): void)|null $log
     */
    public function __construct(
        public readonly string $stored,
        private readonly FieldSettings $settings,
        private readonly \Closure $manifest,
        private readonly ?\Closure $log = null,
    ) {
    }

    public function __toString(): string
    {
        return $this->render();
    }

    /** The default output, with EE's parameters: render({part: 'font-size'}). @param array<string, mixed> $params */
    public function render(array $params = []): string
    {
        return $this->output('', $params);
    }

    /** The resolved value (EE's :value). @param array<string, mixed> $params part, for typography */
    public function getValue(array $params = []): string
    {
        return $this->output('value', $params);
    }

    public function getClass(): string
    {
        return $this->output('class');
    }

    public function getHandle(): string
    {
        return $this->output('handle');
    }

    public function getName(): string
    {
        return $this->output('name');
    }

    /** A motion field's attribute (1.5.0): data-vf-enter="rise" or data-vf-interact="lift". */
    public function getAttribute(): string
    {
        return $this->output('attribute');
    }

    /** A motion field's kind (1.5.0): entrance or interaction. */
    public function getKind(): string
    {
        return $this->output('kind');
    }

    public function getLabel(): string
    {
        return $this->output('label');
    }

    /** default, selected, deprecated or unresolved. */
    public function getState(): string
    {
        try {
            return FieldValue::of($this->stored, $this->settings, ($this->manifest)())->state;
        } catch (\Throwable) {
            return FieldValue::UNRESOLVED;
        }
    }

    public function isEmpty(): bool
    {
        return $this->stored === '';
    }

    /** @param array<string, mixed> $params */
    private function output(string $modifier, array $params = []): string
    {
        try {
            $output = new Output();
            $html = $output->render($this->stored, $this->settings, ($this->manifest)(), $modifier, $params);
            foreach ($output->notes as $note) {
                $this->log('Variflow field: ' . $note);
            }

            return $html;
        } catch (\Throwable $e) {
            $this->log('Variflow field: ' . $e->getMessage());

            return '';
        }
    }

    private function log(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
