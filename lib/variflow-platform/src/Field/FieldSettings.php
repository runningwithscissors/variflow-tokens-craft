<?php

namespace BisonDigital\Variflow\Platform\Field;

/** A Tokens field's settings, normalised. */
final class FieldSettings
{
    public const MODES = ['scheme', 'token', 'variant', 'motion'];
    /** Motion mode (1.5.0): which presets a field offers ("" = entrances and interactions). */
    public const MOTION_KINDS = ['entrance', 'interaction'];
    public const DISPLAYS = ['cards', 'swatches', 'dropdown'];
    public const TIERS = ['primitive', 'semantic', 'component'];
    public const TYPES = ['color', 'dimension', 'fontFamily', 'fontWeight', 'number', 'duration', 'shadow', 'typography', 'cubicBezier', 'transition'];

    /** Settings-form quick picks that fill in the Groups filter. */
    public const QUICK_GROUPS = ['Spacing' => 'space', 'Radius' => 'radius'];

    /**
     * @param list<string>|null $allowedSchemes null = all
     * @param list<string>      $tiers
     * @param list<string>      $types
     * @param list<string>      $groups token-name prefixes ("color.surface")
     * @param list<string>      $explicit overrides the other filters when not empty
     * @param string            $component variant mode (1.3.0): the component group ("component.button")
     * @param string            $motionKind motion mode (1.5.0): "entrance", "interaction" or "" (both)
     */
    public function __construct(
        public readonly string $mode = 'scheme',
        public readonly ?array $allowedSchemes = null,
        public readonly array $tiers = [],
        public readonly array $types = [],
        public readonly array $groups = [],
        public readonly array $explicit = [],
        public readonly string $default = '',
        public readonly string $display = 'cards',
        public readonly bool $hideDeprecated = true,
        public readonly string $component = '',
        public readonly string $motionKind = '',
    ) {
    }

    /** From saved settings or a posted form (keys prefixed "variflow_" or not). */
    public static function fromArray(array $data): self
    {
        $get = fn (string $key, mixed $fallback = null) => $data['variflow_' . $key] ?? $data[$key] ?? $fallback;
        $list = function (mixed $value): array {
            if (is_string($value)) {
                $value = preg_split('/[\s,]+/', $value) ?: [];
            }

            return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), is_array($value) ? $value : []), fn ($v) => $v !== '')));
        };

        $mode = in_array($get('mode'), self::MODES, true) ? $get('mode') : 'scheme';
        $schemes = $get('allowed_schemes');
        // Variants show as cards or a dropdown; swatches have nothing to draw.
        $display = in_array($get('display'), self::DISPLAYS, true) ? $get('display') : ($mode === 'token' ? 'swatches' : 'cards');
        if (($mode === 'variant' || $mode === 'motion') && $display === 'swatches') {
            $display = 'cards';
        }
        $component = trim((string) $get('component', ''));
        $component = $component !== '' && ! str_starts_with($component, 'component.') ? 'component.' . $component : $component;
        $hide = $get('hide_deprecated', 'y');
        $kind = in_array($get('motion_kind'), self::MOTION_KINDS, true) ? (string) $get('motion_kind') : '';

        return new self(
            $mode,
            $schemes === null || $schemes === '' || $schemes === [] ? null : $list($schemes),
            array_values(array_intersect($list($get('tiers', [])), self::TIERS)),
            array_values(array_intersect($list($get('types', [])), self::TYPES)),
            $list($get('groups', [])),
            $list($get('explicit', [])),
            trim((string) $get('default', '')),
            $display,
            ! in_array($hide, [false, 'n', 'no', '0', 0], true),
            $mode === 'variant' ? $component : '',
            $mode === 'motion' ? $kind : '',
        );
    }

    /** @return array<string, mixed> what EE stores */
    public function toArray(): array
    {
        return [
            'variflow_mode' => $this->mode,
            'variflow_allowed_schemes' => $this->allowedSchemes ?? [],
            'variflow_tiers' => $this->tiers,
            'variflow_types' => $this->types,
            'variflow_groups' => $this->groups,
            'variflow_explicit' => $this->explicit,
            'variflow_default' => $this->default,
            'variflow_display' => $this->display,
            'variflow_hide_deprecated' => $this->hideDeprecated ? 'y' : 'n',
            'variflow_component' => $this->component,
            'variflow_motion_kind' => $this->motionKind,
        ];
    }

    /**
     * As stored: every scheme of the live build ticked means "all" (null), so a scheme added to
     * the token file later is allowed too.
     */
    public function forStorage(?ManifestView $manifest): self
    {
        if ($manifest === null || $this->allowedSchemes === null) {
            return $this;
        }
        $all = array_keys($manifest->schemes());
        $chosen = $this->allowedSchemes;
        sort($all);
        sort($chosen);

        return $chosen !== $all ? $this : new self($this->mode, null, $this->tiers, $this->types, $this->groups, $this->explicit, $this->default, $this->display, $this->hideDeprecated, $this->component, $this->motionKind);
    }

    public function isScheme(): bool
    {
        return $this->mode === 'scheme';
    }

    /** Variant mode (1.3.0): the editor picks one of a component group's variants. */
    public function isVariant(): bool
    {
        return $this->mode === 'variant';
    }

    /** Motion mode (1.5.0): the editor picks an entrance or an interaction from the token file's presets. */
    public function isMotion(): bool
    {
        return $this->mode === 'motion';
    }

    /**
     * Problems with these settings against the live build (empty when fine, or when there's no
     * build yet: settings can be saved before the first build).
     *
     * @return list<string>
     */
    public function problems(?ManifestView $manifest): array
    {
        if ($manifest === null) {
            return [];
        }
        $problems = [];
        if ($this->isScheme()) {
            foreach ($this->allowedSchemes ?? [] as $scheme) {
                if ($manifest->scheme($scheme) === null) {
                    $problems[] = sprintf('There is no scheme "%s" in the live build.', $scheme);
                }
            }
        } elseif ($this->isMotion()) {
            $presets = array_filter($manifest->motionPresets(), fn ($p) => $this->motionKind === '' || $p['kind'] === $this->motionKind);
            if ($presets === []) {
                $problems[] = match ($this->motionKind) {
                    'entrance' => 'The live build has no entrance presets (motion › entrances in the token file).',
                    'interaction' => 'The live build has no interaction presets (motion › interactions in the token file).',
                    default => 'The live build has no motion presets (motion › entrances and interactions in the token file).',
                };
            }
        } elseif ($this->isVariant()) {
            if ($this->component === '') {
                $problems[] = 'Choose the component whose variants this field offers.';
            } elseif ($manifest->variantGroup($this->component) === null) {
                $problems[] = sprintf('"%s" has no variants in the live build.', $this->component);
            }
        } else {
            foreach ($this->explicit as $name) {
                if ($manifest->token($name) === null) {
                    $problems[] = sprintf('"%s" isn\'t a token in the live build.', $name);
                }
            }
        }
        if ($this->default !== '' && ! ChoiceSet::for($this, $manifest, false)->has($this->default)) {
            $problems[] = sprintf('The default "%s" isn\'t one of this field\'s choices.', $this->default);
        }

        return $problems;
    }
}
