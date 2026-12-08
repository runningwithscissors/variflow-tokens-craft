<?php

namespace BisonDigital\Variflow\Craft\convert;

use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Convert\ConversionRunner;
use BisonDigital\Variflow\Platform\Convert\ConvertTarget;
use BisonDigital\Variflow\Platform\Convert\FieldCatalog;
use Craft;
use craft\base\FieldInterface;
use craft\fieldlayoutelements\CustomField;

/** Craft's fields as conversion targets (Phase C4b): Plain Text, Dropdown, Radio Buttons and Color. */
final class CraftFieldCatalog implements FieldCatalog
{
    public function convertible(int $siteId): array
    {
        $out = [];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (isset(CraftFieldTarget::TYPES[get_class($field)])) {
                $target = $this->target($siteId, $field);
                $entries = [];
                foreach ((new CraftConvertWriter())->cells($target) as [$key, $raw]) {
                    if (trim((string) $raw) !== '') {
                        $entries[$key->entryId] = true;
                    }
                }
                $out[] = ['target' => $target, 'entries' => count($entries)];
            }
        }

        return $out;
    }

    public function find(int $siteId, string $key): ?ConvertTarget
    {
        $field = Craft::$app->getFields()->getFieldByHandle(trim($key));

        return $field === null ? null : $this->target($siteId, $field);
    }

    public function byIds(int $siteId, int $fieldId, ?int $gridColId): ?ConvertTarget
    {
        $field = Craft::$app->getFields()->getFieldById($fieldId);

        return $field === null ? null : $this->target($siteId, $field);
    }

    public function refusal(ConvertTarget $target): ?string
    {
        return isset(CraftFieldTarget::TYPES[$target->type]) ? null : sprintf('%s fields can\'t be converted; Plain Text, Dropdown, Radio Buttons and Color can', $target->typeLabel());
    }

    public function notFound(string $key): string
    {
        return sprintf('There\'s no field "%s". Use the field\'s handle.', $key);
    }

    public function target(int $siteId, FieldInterface $field): CraftFieldTarget
    {
        $uids = [];
        foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
            foreach ($layout->getCustomFieldElements() as $element) {
                if ($element instanceof CustomField && $element->uid !== null && $element->getField()->id === $field->id) {
                    $uids[] = $element->uid;
                }
            }
        }

        return new CraftFieldTarget(
            $siteId,
            (int) $field->id,
            (string) $field->handle,
            (string) $field->name,
            $field instanceof TokenField ? ConversionRunner::TOKENS : get_class($field),
            $field instanceof TokenField ? $field->fieldSettings()->toArray() : $field->getSettings(),
            $uids,
        );
    }
}
