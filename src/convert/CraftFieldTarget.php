<?php

namespace BisonDigital\Variflow\Craft\convert;

use BisonDigital\Variflow\Platform\Convert\ConversionRunner;
use BisonDigital\Variflow\Platform\Convert\ConvertTarget;

/**
 * A Craft field a conversion works on (Phase C4b): its handle, name and class, and the layout
 * element UIDs where layouts place it (each is a key in elements_sites.content). The type is the
 * field's class, or "variflow" once it's a Variflow Token field (ConversionRunner::TOKENS).
 */
final class CraftFieldTarget extends ConvertTarget
{
    /** Craft's single-value field types a conversion accepts (Jon, C4b decision 3). */
    public const TYPES = [
        'craft\fields\PlainText' => 'Plain Text',
        'craft\fields\Dropdown' => 'Dropdown',
        'craft\fields\RadioButtons' => 'Radio Buttons',
        'craft\fields\Color' => 'Color',
    ];

    /**
     * @param array<string, mixed> $settings the field's settings now
     * @param list<string>         $uids     the field's layout element UIDs
     */
    public function __construct(
        int $siteId,
        int $fieldId,
        public readonly string $handle,
        public readonly string $name,
        string $type,
        array $settings,
        public readonly array $uids,
    ) {
        parent::__construct($siteId, $fieldId, $type, $settings);
    }

    public function key(): string
    {
        return $this->handle;
    }

    public function label(): string
    {
        return $this->name;
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ($this->type === ConversionRunner::TOKENS ? 'Variflow Token' : (string) substr((string) strrchr('\\' . $this->type, '\\'), 1));
    }

    public function tag(): string
    {
        return '{{ entry.' . $this->handle . ' }}';
    }

    public function valueTag(): string
    {
        return '{{ entry.' . $this->handle . '.value }}';
    }
}
