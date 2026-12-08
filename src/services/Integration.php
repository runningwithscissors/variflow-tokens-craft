<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\sources\EntriesSource;
use BisonDigital\Variflow\Craft\web\assets\PickerAsset;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Integration\FieldOptions;
use BisonDigital\Variflow\Platform\Integration\IntegrationCore;
use BisonDigital\Variflow\Platform\Integration\PickerConfig;
use BisonDigital\Variflow\Platform\Integration\SourceCell;
use Craft;
use yii\base\Component;

/**
 * Variflow Tokens for other plugins: `Plugin::getInstance()->integration` (Craft C6). The same
 * contract, version and answers as the ExpressionEngine add-on's `ee('variflow:Integration')`
 * (both wrap the platform's IntegrationCore), in Craft's terms: sites are Craft site IDs, the
 * picker's script is an asset bundle, and problems go to Craft's log (category "variflow").
 *
 * Everything another plugin needs to offer a token, scheme, variant or asset picker in its own
 * editor, output a value exactly as a Variflow Token field would, check its own configuration
 * against the live build, and lay pages out on the token file's grid. It takes and returns plain
 * arrays, strings and the value objects in BisonDigital\Variflow\Platform\Integration only.
 *
 * It never throws: when Variflow can't serve a site (no tables, no live build) every query
 * answers empty and reason() says why. Licensing doesn't apply.
 *
 * Not here, from EE's class: settingsForm() (EE's shared-form rows; a Craft plugin builds its own
 * settings and passes them to options()). recordUsage() and forget() are here for the contract,
 * but Craft has no content-source registration yet, so they record nothing for another plugin's
 * source (see the C6 report).
 *
 * A yii\base\Component, not a craft\base\Component: Craft's is a Model, whose validate() would
 * clash with the contract's validate().
 *
 * Guide: docs/DEVELOPERS.md (Variflow Tokens › Docs › Developers in the CP).
 */
class Integration extends Component
{
    /**
     * Bumped when something is added; never decreases. The same numbers as the EE add-on's:
     * 1 = 1.2.0; 2 = grid(); 3 = component variants; 4 = hidden tokens; 5 = named assets
     * (namedAssets(), namedAsset()); 6 = schemes(), and pickers inserted after the page loads
     * work by themselves in the CP; 7 = motion presets (motion(), motion pickers and their
     * output, motion references in content sources). Craft's first release starts at 5.
     */
    public const API_VERSION = 7;

    private ?IntegrationCore $core = null;

    // -- readiness -----------------------------------------------------------------------------------

    /** Whether Variflow can serve this site: its tables are there, and it has a live build. */
    public function ready(int $siteId): bool
    {
        return $this->core()->ready($siteId);
    }

    /** Why ready() is false, for your plugin to show; null when it's ready. */
    public function reason(int $siteId): ?string
    {
        return $this->core()->reason($siteId);
    }

    // -- picker settings and the picker --------------------------------------------------------------

    /**
     * What a picker with these settings may offer, validated as a Variflow Token field's settings
     * are: mode, allowed_schemes, tiers, types, groups, explicit, default, display,
     * hide_deprecated and component (mode "variant"). Check `problems` before saving.
     *
     * @param array<string, mixed> $settings
     */
    public function options(array $settings, int $siteId): FieldOptions
    {
        return $this->core()->options($settings, $siteId);
    }

    /** Everything <vf-picker> needs to edit $value with these options. */
    public function picker(FieldOptions $options, string $value, string $inputName, string $label = '', bool $compact = false, bool $readOnly = false): PickerConfig
    {
        return $this->core()->picker($options, $value, $inputName, $label, $compact, $readOnly);
    }

    /**
     * The <vf-picker> markup, with its no-JavaScript fallback. On a CP request it also registers
     * the picker's asset bundle; elsewhere load assets() yourself. From API 6 the markup works
     * anywhere in the CP however it gets there (a fragment, a slideout, innerHTML): Variflow's
     * loader, on every CP page, loads the script the first time a picker appears. Picking fires a bubbling
     * `change` from the hidden input named $inputName; its value is the reference to store.
     */
    public function render(PickerConfig $config): string
    {
        return $this->core()->render($config);
    }

    /** @return array{scripts: list<string>, styles: list<string>} the picker's ES module URLs */
    public function assets(): array
    {
        return $this->core()->assets();
    }

    /**
     * The save rule a Variflow Token field applies: a new value must be one of the choices in the
     * live build; an unchanged or empty value always saves. Null when $value may be saved, else
     * an editor-facing message.
     */
    public function validate(string $value, FieldOptions $options, string $previous = ''): ?string
    {
        return $this->core()->validate($value, $options, $previous);
    }

    // -- template output ------------------------------------------------------------------------------

    /**
     * Exactly what a Variflow Token field outputs for a stored value: `modifier` '' (var(--…),
     * data-vf-scheme="…" or "button:outline"), 'value', 'class', 'handle', 'name' or 'label';
     * `part` for typography. Renames are followed. Never throws.
     *
     * @param array<string, string> $params
     */
    public function output(string $reference, array $params, int $siteId, ?FieldOptions $options = null): string
    {
        return $this->core()->output($reference, $params, $siteId, $options);
    }

    // -- the live build ------------------------------------------------------------------------------

    /** @return list<array{path: string, label: string, count: int, types: list<string>, tier: ?string}> */
    public function groups(int $siteId, ?string $type = null): array
    {
        return $this->core()->groups($siteId, $type);
    }

    /** @return list<array{path: string, type: string, label: string, tier: string, value: string|array<string, string>|null, deprecated: bool, hidden: bool}> */
    public function tokens(int $siteId, string $group, ?string $type = null): array
    {
        return $this->core()->tokens($siteId, $group, $type);
    }

    /** Whether the live build has a token or group, a scheme ("scheme:dark") or a variant ("button:outline"). */
    public function has(int $siteId, string $path, ?string $type = null): bool
    {
        return $this->core()->has($siteId, $path, $type);
    }

    /**
     * The live build's schemes (API 6), in the order a scheme picker lists them: name ("dark"),
     * ref ("scheme:dark", what to store), label, description (or null), default (the root
     * scheme), hidden (kept out of editors' pickers, as tokens()' `hidden`) and preview
     * ({surface, text, muted, action}, the colours the picker's cards draw). [] when not ready.
     *
     * @return list<array{name: string, ref: string, label: string, description: ?string, default: bool, hidden: bool, preview: array{surface: ?string, text: ?string, muted: ?string, action: ?string}}>
     */
    public function schemes(int $siteId): array
    {
        return $this->core()->schemes($siteId);
    }

    /**
     * The live build's motion presets (API 7): entrances then interactions, in file order, as a
     * motion picker offers them. Each has name ("rise", the attribute value), ref ("motion:rise",
     * what to store), kind ("entrance" or "interaction"), attribute ("data-vf-enter" or
     * "data-vf-interact"), label, description (or null), moves (it moves or scales) and preview
     * (what a motion card plays, resolved at the root). [] when not ready. Templates need
     * variflowMotionCss() for the attributes to do anything.
     *
     * @return list<array{name: string, ref: string, kind: string, attribute: string, label: string, description: ?string, moves: bool, preview: array<string, mixed>}>
     */
    public function motion(int $siteId): array
    {
        return $this->core()->motion($siteId);
    }

    /**
     * The live build's assets (API 5): logos and other files the token file and Tokens › Assets
     * name, in build order. Store "asset:<name>" and resolve it with namedAsset() when you output,
     * so a file replaced on the Assets page follows. Each: name, label, url (as :root has it),
     * value (as the file gives it), alt ("" decorative, null none), description, cssName and
     * schemes (scheme => URL, for schemes that swap the file).
     *
     * @return list<array{name: string, label: string, url: string, value: string, alt: ?string, description: ?string, cssName: string, schemes: array<string, string>}>
     */
    public function namedAssets(int $siteId): array
    {
        return $this->core()->namedAssets($siteId);
    }

    /**
     * One asset as namedAssets() lists it, by name ("logo" or "asset:logo"); null when the live
     * build has none.
     *
     * @return array{name: string, label: string, url: string, value: string, alt: ?string, description: ?string, cssName: string, schemes: array<string, string>}|null
     */
    public function namedAsset(int $siteId, string $name): ?array
    {
        return $this->core()->namedAsset($siteId, $name);
    }

    /** The grid and layout presets (API 2), or null when the token file has no grid. @return array<string, mixed>|null */
    public function grid(int $siteId): ?array
    {
        return $this->core()->grid($siteId);
    }

    /** Component variants (API 3), every group or one ("component.button" or "button"). @return list<array<string, mixed>> */
    public function variants(int $siteId, ?string $group = null): array
    {
        return $this->core()->variants($siteId, $group);
    }

    // -- usage for content sources --------------------------------------------------------------------

    /**
     * Record the token references a content source holds for one entry. Craft has no way to
     * register a content source yet, so for now this records nothing and logs why (the same
     * answer EE gives for an unregistered source). Returns the rows written.
     *
     * @param list<SourceCell> $cells
     */
    public function recordUsage(string $source, int $siteId, int $entryId, array $cells): int
    {
        return $this->core()->recordUsage($source, $siteId, $entryId, $cells);
    }

    /** Drop every usage row of $source for $itemId. Returns the rows removed. */
    public function forget(string $source, string $itemId): int
    {
        return $this->core()->forget($source, $itemId);
    }

    // -- internals ------------------------------------------------------------------------------------

    /** Forget what this request read (after a build). @internal */
    public function reset(): void
    {
        $this->core = null;
    }

    private function core(): IntegrationCore
    {
        return $this->core ??= new IntegrationCore(
            static function (int $siteId): ?ManifestView {
                $plugin = Plugin::getInstance();
                $manifest = $plugin?->builds->live($plugin->siteConfigs->forSite($siteId))->manifest();

                return $manifest === null ? null : new ManifestView($manifest);
            },
            static function (int $siteId): ?string {
                $plugin = Plugin::getInstance();
                if ($plugin === null) {
                    return 'Variflow Tokens isn\'t installed.';
                }
                $db = Craft::$app->getDb();
                foreach (['{{%variflow_builds}}', '{{%variflow_usage}}'] as $table) {
                    if (! $db->tableExists($table)) {
                        return 'Variflow\'s tables are missing. Run php craft up.';
                    }
                }
                if (Craft::$app->getSites()->getSiteById($siteId) === null) {
                    return sprintf('There is no site %d.', $siteId);
                }

                return null;
            },
            static fn () => Plugin::getInstance()?->usage->sources(),
            // recordUsage() and forget() for registered content sources (Builder 1.0 for Craft).
            static function (): ?\BisonDigital\Variflow\Platform\Usage\UsageWriter {
                $usage = Plugin::getInstance()?->usage;

                return $usage === null ? null : new \BisonDigital\Variflow\Platform\Usage\UsageWriter($usage->store(), new \BisonDigital\Variflow\Platform\Support\SystemClock(), $usage->sources());
            },
            static function (string $message): void {
                Craft::warning($message, 'variflow');
            },
            static function (): ?string {
                $entry = PickerAsset::entry(dirname(__DIR__, 2) . '/resources/build');
                if ($entry === null) {
                    return null;
                }

                return Craft::$app->getAssetManager()->getPublishedUrl(dirname(__DIR__, 2) . '/resources/build', true, $entry) ?: null;
            },
            static function (string $note): void {
                Craft::info('Variflow integration: ' . $note, 'variflow');
            },
            static function (): void {
                $request = Craft::$app->getRequest();
                if (! $request->getIsConsoleRequest() && $request->getIsCpRequest()) {
                    PickerAsset::registerOn(Craft::$app->getView());
                }
            },
            static function (int $siteId): array {
                $plugin = Plugin::getInstance();

                return $plugin === null ? [] : IntegrationCore::assetsOf($plugin->builds->live($plugin->siteConfigs->forSite($siteId)));
            },
            static fn (int $siteId): string => sprintf('Variflow has no live build for site %d yet. Build the tokens first (Variflow Tokens › Builds, or php craft variflow/build).', $siteId),
            EntriesSource::NAME,
        );
    }
}
