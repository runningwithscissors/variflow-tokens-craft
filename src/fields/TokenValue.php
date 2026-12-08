<?php

namespace BisonDigital\Variflow\Craft\fields;

use Twig\Markup;

/**
 * A Variflow field's value in templates: TokenOutput, as Twig Markup so `{{ entry.theme }}`
 * prints data-vf-scheme="dark" without escaping it (the output is escaped where it needs to be,
 * as EE's tag). Labels, names and handles are plain strings, which Twig escapes as usual.
 *
 * @see TokenOutput for the properties templates use
 */
final class TokenValue extends Markup
{
    public readonly string $stored;

    public function __construct(private readonly TokenOutput $output)
    {
        parent::__construct('', 'UTF-8');
        $this->stored = $output->stored;
    }

    public function __toString(): string
    {
        return $this->output->render();
    }

    /** @param array<string, mixed> $params */
    public function render(array $params = []): Markup
    {
        return new Markup($this->output->render($params), 'UTF-8');
    }

    /** @param array<string, mixed> $params */
    public function getValue(array $params = []): Markup
    {
        return new Markup($this->output->getValue($params), 'UTF-8');
    }

    public function getClass(): string
    {
        return $this->output->getClass();
    }

    public function getHandle(): string
    {
        return $this->output->getHandle();
    }

    public function getName(): string
    {
        return $this->output->getName();
    }

    /** A motion field's attribute (1.5.0): data-vf-enter="rise" or data-vf-interact="lift". */
    public function getAttribute(): Markup
    {
        return new Markup($this->output->getAttribute(), 'UTF-8');
    }

    public function getKind(): string
    {
        return $this->output->getKind();
    }

    public function getLabel(): string
    {
        return $this->output->getLabel();
    }

    public function getState(): string
    {
        return $this->output->getState();
    }

    public function isEmpty(): bool
    {
        return $this->output->isEmpty();
    }

    public function count(): int
    {
        return $this->isEmpty() ? 0 : 1;
    }

    public function jsonSerialize(): mixed
    {
        return $this->stored === '' ? null : $this->stored;
    }
}
