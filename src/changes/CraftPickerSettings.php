<?php

namespace BisonDigital\Variflow\Craft\changes;

use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Platform\Changes\PickerSetting;
use BisonDigital\Variflow\Platform\Changes\PickerSettings;
use Craft;

/**
 * Variflow fields' explicit lists and defaults, read only (Jon, C4a). Craft keeps field settings
 * in project config, read-only in production, so a rename doesn't rewrite them as EE's does: an
 * old name there still resolves through the build's rename alias, and the impact report and the
 * done note list the fields that name it, to update in the field's settings.
 */
final class CraftPickerSettings implements PickerSettings
{
    public function all(int $siteId): array
    {
        $out = [];
        foreach (Craft::$app->getFields()->getFieldsByType(TokenField::class) as $field) {
            /** @var TokenField $field */
            $out[] = new PickerSetting(PickerSetting::FIELD, (int) $field->id, sprintf('Field "%s"', $field->name), $field->fieldSettings()->toArray());
        }

        return $out;
    }

    public function write(string $store, int $id, array $expect, array $new): bool
    {
        return false;
    }

    public function log(int $rewriteId, int $siteId, PickerSetting $picker, array $old, array $new): void
    {
    }

    public function logged(int $rewriteId): array
    {
        return [];
    }

    public function markUndone(int $logId): void
    {
    }

    public function openCounts(array $rewriteIds): array
    {
        return [];
    }

    /** "Field "Demo surface", Field "Accent"": the fields whose settings name $name, or ''. */
    public function naming(int $siteId, string $name): string
    {
        return implode(', ', array_map(fn (PickerSetting $p) => $p->label, array_values(array_filter($this->all($siteId), fn (PickerSetting $p) => $p->mentions($name)))));
    }
}
