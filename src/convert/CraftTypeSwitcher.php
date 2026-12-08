<?php

namespace BisonDigital\Variflow\Craft\convert;

use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Platform\Convert\ConversionRunner;
use BisonDigital\Variflow\Platform\Convert\ConvertRefused;
use BisonDigital\Variflow\Platform\Convert\ConvertTarget;
use BisonDigital\Variflow\Platform\Convert\TypeSwitcher;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use Craft;

/**
 * Switches a field's type for a conversion (and back for Undo), keeping its ID, UID, handle and
 * name, so its layout elements and stored content stay where they are. A field type is project
 * config, so it's refused when admin changes are off (Jon, C4b decision 4).
 */
final class CraftTypeSwitcher implements TypeSwitcher
{
    public const REFUSED = 'Admin changes are off here (allowAdminChanges), and converting a field changes its type in project config. Convert in development, then deploy the project config like any field change.';

    public function currentType(ConvertTarget $target): ?string
    {
        $field = Craft::$app->getFields()->getFieldById($target->fieldId);

        return $field === null ? null : ($field instanceof TokenField ? ConversionRunner::TOKENS : get_class($field));
    }

    public function switchTo(ConvertTarget $target, string $type, array $settings): void
    {
        if (! self::allowed()) {
            throw new ConvertRefused(self::REFUSED, ConvertRefused::NOT_CONVERTIBLE);
        }
        $fields = Craft::$app->getFields();
        $old = $fields->getFieldById($target->fieldId);
        if ($old === null) {
            throw new \RuntimeException(sprintf('Field #%d is gone.', $target->fieldId));
        }
        $class = $type === ConversionRunner::TOKENS ? TokenField::class : $type;
        if ($class === TokenField::class) {
            // The plan's settings use EE's variflow_* keys; FieldSettings reads them.
            $s = FieldSettings::fromArray($settings);
            $settings = ['mode' => $s->mode, 'allowedSchemes' => $s->allowedSchemes, 'tiers' => $s->tiers, 'types' => $s->types, 'groups' => $s->groups, 'explicit' => $s->explicit, 'component' => $s->component, 'default' => $s->default, 'display' => $s->display, 'hideDeprecated' => $s->hideDeprecated];
        }
        $field = $fields->createField([
            'type' => $class,
            'id' => $old->id,
            'uid' => $old->uid,
            'name' => $old->name,
            'handle' => $old->handle,
            'context' => $old->context,
            'instructions' => $old->instructions,
            'searchable' => $old->searchable,
            'translationMethod' => $old->translationMethod,
            'translationKeyFormat' => $old->translationKeyFormat,
            'settings' => $settings,
        ]);
        if (! $fields->saveField($field, false)) {
            throw new \RuntimeException(sprintf('Saving field "%s" as %s failed: %s', $old->handle, $class, implode(' ', $field->getFirstErrors())));
        }
    }

    public static function allowed(): bool
    {
        return (bool) Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }
}
