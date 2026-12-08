<?php

namespace BisonDigital\Variflow\Craft\fields;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\usage\ContentCells;
use BisonDigital\Variflow\Craft\web\assets\PickerAsset;
use BisonDigital\Variflow\Platform\Field\ChoiceSet;
use BisonDigital\Variflow\Platform\Field\FallbackRenderer;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Field\PickerPayload;
use BisonDigital\Variflow\Platform\Field\SaveRule;
use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Html;
use yii\db\Schema;

/**
 * Variflow Token: the editor picks a scheme, a token or a component variant from the live build.
 * The same field as EE's Tokens field, with the same settings, picker, save rule and template
 * output (see TokenValue). The stored value is the reference ("color.action.primary",
 * "scheme:dark", "button:outline", "motion:rise"); nothing stored means the field default.
 */
class TokenField extends Field
{
    /** scheme, token, variant or (1.5.0) motion */
    public string $mode = 'scheme';

    /** @var list<string>|string|null scheme mode: null (or nothing ticked) = every scheme, including ones added later */
    public array|string|null $allowedSchemes = null;

    /** @var list<string>|string token mode ('' when the form posts nothing ticked) */
    public array|string $tiers = [];

    /** @var list<string>|string token mode */
    public array|string $types = [];

    /** @var list<string>|string token mode: token-name prefixes, one per line */
    public array|string $groups = [];

    /** @var list<string>|string token mode: one token per line; overrides the other filters */
    public array|string $explicit = [];

    /** variant mode: the component group, e.g. component.button */
    public string $component = '';

    /** motion mode (1.5.0): entrance, interaction, or '' for both */
    public string $motionKind = '';

    /** The default choice, also output when the stored value can't be resolved. */
    public string $default = '';

    /** cards, swatches or dropdown ('' = by mode: swatches for tokens, cards otherwise, as in EE) */
    public string $display = '';

    public bool $hideDeprecated = true;

    public static function displayName(): string
    {
        return 'Variflow Token';
    }

    public static function icon(): string
    {
        return 'palette';
    }

    public static function phpType(): string
    {
        return TokenValue::class;
    }

    public static function dbType(): string
    {
        return Schema::TYPE_STRING;
    }

    public function init(): void
    {
        parent::init();
        $this->apply($this->fieldSettings());
    }

    /** The settings as the platform reads them (FieldSettings normalises them as EE's do). */
    public function fieldSettings(): FieldSettings
    {
        return FieldSettings::fromArray([
            'mode' => $this->mode,
            'allowed_schemes' => $this->allowedSchemes,
            'tiers' => $this->tiers,
            'types' => $this->types,
            'groups' => $this->groups,
            'explicit' => $this->explicit,
            'component' => $this->component,
            'motion_kind' => $this->motionKind,
            'default' => $this->default,
            'display' => $this->display,
            'hide_deprecated' => $this->hideDeprecated,
        ]);
    }

    public function getSettingsHtml(): ?string
    {
        $manifest = $this->manifest(null);
        $settings = $this->fieldSettings();

        return Craft::$app->getView()->renderTemplate('variflow/_field/settings', [
            // The current filters' choices: the preview and the Default list (the form refreshes both).
            'choices' => $manifest === null ? [] : ChoiceSet::for($settings, $manifest, false)->choices,
            'field' => $this,
            'settings' => $this->fieldSettings(),
            'manifest' => $manifest,
            'schemes' => $manifest === null ? [] : array_keys($manifest->schemes()),
            'components' => $manifest === null ? [] : array_keys($manifest->variantGroups()),
            'motionPresets' => $manifest === null ? [] : array_values($manifest->motionPresets()),
            'tiers' => FieldSettings::TIERS,
            'types' => FieldSettings::TYPES,
        ]);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['mode'], 'in', 'range' => FieldSettings::MODES];
        $rules[] = [['display'], 'in', 'range' => FieldSettings::DISPLAYS];
        $rules[] = [['mode'], 'validateAgainstBuild'];

        return $rules;
    }

    /** The settings against the live build (no build yet: anything goes, as in EE). */
    public function validateAgainstBuild(): void
    {
        $settings = $this->fieldSettings();
        $attribute = match (true) {
            $settings->isVariant() => 'component',
            $settings->isMotion() => 'motionKind',
            $settings->isScheme() => 'allowedSchemes',
            default => 'explicit',
        };
        foreach ($settings->problems($this->manifest(null)) as $problem) {
            $this->addError(str_starts_with($problem, 'The default ') ? 'default' : $attribute, $problem);
        }
    }

    public function beforeSave(bool $isNew): bool
    {
        // Every scheme ticked is stored as "all", so schemes added later are allowed too.
        $this->apply($this->fieldSettings()->forStorage($this->manifest(null)));

        return parent::beforeSave($isNew);
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof TokenValue) {
            return $value;
        }
        $stored = is_string($value) ? trim($value) : '';
        $siteId = $element?->siteId;

        return new TokenValue(new TokenOutput(
            $stored,
            $this->fieldSettings(),
            fn (): ?ManifestView => $this->manifest($siteId),
            static fn (string $message) => Craft::info($message, 'variflow'),
        ));
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        $stored = $value instanceof TokenValue ? $value->stored : (is_string($value) ? trim($value) : '');

        return $stored === '' ? null : $stored;
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return ! $value instanceof TokenValue || $value->isEmpty();
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        return $this->picker($value, $element, $inline, false);
    }

    public function getStaticHtml(mixed $value, ElementInterface $element): string
    {
        return $this->picker($value, $element, false, true);
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        return $value instanceof TokenValue && ! $value->isEmpty() ? Html::encode($value->getLabel() ?: $value->stored) : '';
    }

    /** GraphQL (Phase C5): a VariflowToken object with the same output as Twig. */
    public function getContentGqlType(): \GraphQL\Type\Definition\Type|array
    {
        return \BisonDigital\Variflow\Craft\gql\VariflowTokenType::get();
    }

    public function getElementValidationRules(): array
    {
        return [['validateChoice', 'skipOnEmpty' => true]];
    }

    /**
     * EE's save rule: a new value must be one of this field's choices in the live build; an
     * unchanged value always saves, even if it's now deprecated or gone.
     */
    public function validateChoice(ElementInterface $element): void
    {
        $value = $element->getFieldValue($this->handle);
        $posted = $value instanceof TokenValue ? $value->stored : '';
        $result = SaveRule::check($posted, $this->previous($element), $this->fieldSettings(), $this->manifest($element->siteId));
        if ($result !== true) {
            $element->addError("field:{$this->handle}", $result);
        }
    }

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        if (! $value instanceof TokenValue || $value->isEmpty()) {
            return '';
        }

        return trim($value->stored . ' ' . $value->getLabel());
    }

    /** The live build's manifest for a site (the current site when null); null with no build. */
    public function manifest(?int $siteId): ?ManifestView
    {
        try {
            $configs = Plugin::getInstance()->siteConfigs;
            $site = $siteId === null ? $configs->current() : $configs->forSite($siteId);
            $manifest = Plugin::getInstance()->builds->live($site)->manifest();

            return $manifest === null ? null : new ManifestView($manifest);
        } catch (\Throwable $e) {
            Craft::warning('Variflow field: ' . $e->getMessage(), 'variflow');

            return null;
        }
    }

    private function picker(mixed $value, ?ElementInterface $element, bool $inline, bool $readOnly): string
    {
        $stored = $value instanceof TokenValue ? $value->stored : (is_string($value) ? trim($value) : '');
        // Inside a Matrix field (a nested entry) or an inline edit, the picker is compact, as in Grid.
        $compact = $inline || ($element instanceof NestedElementInterface && $element->getOwnerId() !== null);
        try {
            PickerAsset::registerOn(Craft::$app->getView());
        } catch (\Throwable $e) {
            // The no-JS fallback still saves.
            Craft::warning('Variflow picker script: ' . $e->getMessage(), 'variflow');
        }
        $payload = PickerPayload::build($this->fieldSettings(), $this->manifest($element?->siteId), $stored, $compact, $readOnly);

        return (new FallbackRenderer())->render($payload, $this->handle, (string) $this->name);
    }

    /** What the canonical element stores for this field on this site now ('' for a new element). */
    private function previous(ElementInterface $element): string
    {
        $id = $element->getCanonicalId();
        $uid = isset($this->layoutElement) ? $this->layoutElement->uid : null;
        if ($id === null || $uid === null) {
            return '';
        }
        $content = (new Query())->select(['content'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => $element->siteId])->scalar();
        $cells = ContentCells::decode(is_string($content) ? $content : null, [$uid => (int) $this->id]);

        return $cells[0]['value'] ?? '';
    }

    private function apply(FieldSettings $s): void
    {
        $this->mode = $s->mode;
        $this->allowedSchemes = $s->allowedSchemes;
        $this->tiers = $s->tiers;
        $this->types = $s->types;
        $this->groups = $s->groups;
        $this->explicit = $s->explicit;
        $this->component = $s->component;
        $this->motionKind = $s->motionKind;
        $this->default = $s->default;
        $this->display = $s->display;
        $this->hideDeprecated = $s->hideDeprecated;
    }
}
