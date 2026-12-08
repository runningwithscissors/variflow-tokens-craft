<?php

namespace BisonDigital\Variflow\Platform\Integration;

use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Platform\Build\LiveBuild;
use BisonDigital\Variflow\Platform\Field\ChoiceSet;
use BisonDigital\Variflow\Platform\Field\FallbackRenderer;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Field\Output;
use BisonDigital\Variflow\Platform\Field\PickerPayload;
use BisonDigital\Variflow\Platform\Field\SaveRule;
use BisonDigital\Variflow\Platform\Sources\SourceRegistry;
use BisonDigital\Variflow\Platform\Usage\UsageWriter;

/**
 * The CMS-neutral body of the Integration API (Craft C6): what EE's `ee('variflow:Integration')`
 * and Craft's `Plugin::getInstance()->integration` both answer with. Each CMS wraps it in its own
 * public class, documents the contract there, and adds what only it has (EE's settingsForm()).
 * Moved here from EE's Integration class unchanged, so both CMSs give the same answers for the
 * same live build.
 *
 * Never throws: when a site isn't ready every query answers empty, and reason() says why.
 *
 * @internal Use the CMS's Integration class; this one may change between releases.
 */
final class IntegrationCore
{
    /**
     * The API level this body serves. EE's Integration and Craft's Integration service each
     * declare the same number as their own public API_VERSION (a test keeps the three equal).
     * 5 = 1.4.0 (named assets); 6 = 1.5.0 (schemes(), and the picker loader each CMS puts on its
     * CP pages); 7 = 1.5.0 (motion(), and the picker's "motion" mode).
     */
    public const API_VERSION = 7;

    /** @var array<int, ManifestView|null> */
    private array $views = [];

    /**
     * @param \Closure(int): ?ManifestView        $manifest    the live build of a site
     * @param (\Closure(int): ?string)|null       $problem     why Variflow can't serve a site before its build is read
     * @param (\Closure(): SourceRegistry)|null   $sources
     * @param (\Closure(): UsageWriter)|null      $usage
     * @param (\Closure(string): void)|null       $log         developer log
     * @param (\Closure(): ?string)|null          $script      the components bundle's URL
     * @param (\Closure(string): void)|null       $note        template notes from output()
     * @param (\Closure(): void)|null             $prepare     before the picker renders (load strings, register the bundle)
     * @param (\Closure(int): list<array<string, mixed>>)|null $namedAssets a site's live assets, URLs resolved
     * @param (\Closure(int): string)|null        $noBuild     reason() when a site has no live build (the CMS's wording)
     * @param string                              $builtIn     the CMS's own content source, which recordUsage() and forget() leave alone
     */
    public function __construct(
        private readonly \Closure $manifest,
        private readonly ?\Closure $problem = null,
        private readonly ?\Closure $sources = null,
        private readonly ?\Closure $usage = null,
        private readonly ?\Closure $log = null,
        private readonly ?\Closure $script = null,
        private readonly ?\Closure $note = null,
        private readonly ?\Closure $prepare = null,
        private readonly ?\Closure $namedAssets = null,
        private readonly ?\Closure $noBuild = null,
        private readonly string $builtIn = 'channel',
    ) {
    }

    // -- readiness -----------------------------------------------------------------------------------

    public function ready(int $siteId): bool
    {
        return $this->reason($siteId) === null;
    }

    public function reason(int $siteId): ?string
    {
        try {
            $problem = $this->problem === null ? null : ($this->problem)($siteId);
        } catch (\Throwable $e) {
            $problem = 'Variflow couldn\'t check this site: ' . $e->getMessage();
        }
        if ($problem !== null) {
            return $problem;
        }
        if ($this->view($siteId) !== null) {
            return null;
        }

        return $this->noBuild !== null ? ($this->noBuild)($siteId) : sprintf('Variflow has no live build for site %d yet. Build the tokens first.', $siteId);
    }

    // -- picker settings and the picker --------------------------------------------------------------

    /** @param array<string, mixed> $settings */
    public function options(array $settings, int $siteId): FieldOptions
    {
        $view = $this->view($siteId);
        $s = FieldSettings::fromArray($settings)->forStorage($view);

        return new FieldOptions($siteId, $s->mode, $s->allowedSchemes, $s->tiers, $s->types, $s->groups, $s->explicit, $s->default, $s->display, $s->hideDeprecated, $s->problems($view), $s->component, $s->motionKind);
    }

    public function picker(FieldOptions $options, string $value, string $inputName, string $label = '', bool $compact = false, bool $readOnly = false): PickerConfig
    {
        $payload = PickerPayload::build(self::settings($options), $this->view($options->siteId), $value, $compact, $readOnly);

        return new PickerConfig($payload, $inputName, $label);
    }

    public function render(PickerConfig $config): string
    {
        try {
            if ($this->prepare !== null) {
                ($this->prepare)();
            }
        } catch (\Throwable) {
        }

        return (new FallbackRenderer())->render($config->payload, $config->inputName, $config->label !== '' ? $config->label : 'Tokens');
    }

    /** @return array{scripts: list<string>, styles: list<string>} */
    public function assets(): array
    {
        try {
            $url = $this->script === null ? null : ($this->script)();
        } catch (\Throwable) {
            $url = null;
        }

        return ['scripts' => $url === null ? [] : [$url], 'styles' => []];
    }

    public function validate(string $value, FieldOptions $options, string $previous = ''): ?string
    {
        $result = SaveRule::check($value, $previous, self::settings($options), $this->view($options->siteId));

        return $result === true ? null : (string) $result;
    }

    // -- template output ------------------------------------------------------------------------------

    /** @param array<string, string> $params */
    public function output(string $reference, array $params, int $siteId, ?FieldOptions $options = null): string
    {
        try {
            $modifier = (string) ($params['modifier'] ?? '');
            unset($params['modifier']);
            $settings = $options !== null
                ? self::settings($options)
                : FieldSettings::fromArray(['mode' => match (true) {
                    str_starts_with(trim($reference), 'scheme:') => 'scheme',
                    str_starts_with(trim($reference), Reference::MOTION_PREFIX) => 'motion',
                    Reference::looksLikeVariant($reference) => 'variant',
                    default => 'token',
                }]);
            $out = new Output();
            $html = $out->render($reference, $settings, $this->view($siteId), $modifier, $params);
            foreach ($out->notes as $note) {
                if ($this->note !== null) {
                    ($this->note)($note);
                }
            }

            return $html;
        } catch (\Throwable $e) {
            $this->log('output() failed: ' . $e->getMessage());

            return '';
        }
    }

    // -- the live build: groups, tokens, existence ----------------------------------------------------

    /** @return list<array{path: string, label: string, count: int, types: list<string>, tier: ?string}> */
    public function groups(int $siteId, ?string $type = null): array
    {
        $view = $this->view($siteId);
        if ($view === null) {
            return [];
        }
        $groups = [];
        foreach ($view->tokens() as $name => $token) {
            if ($type !== null && $token['type'] !== $type) {
                continue;
            }
            $segments = explode('.', (string) $name);
            for ($i = 1; $i < count($segments); $i++) {
                $path = implode('.', array_slice($segments, 0, $i));
                $g = $groups[$path] ?? ['count' => 0, 'types' => [], 'tiers' => []];
                $g['count']++;
                $g['types'][(string) $token['type']] = true;
                $g['tiers'][(string) $token['tier']] = true;
                $groups[$path] = $g;
            }
        }
        ksort($groups, SORT_STRING);
        $out = [];
        foreach ($groups as $path => $g) {
            $types = array_keys($g['types']);
            sort($types);
            $out[] = [
                'path' => (string) $path,
                'label' => Naming::label((string) $path),
                'count' => $g['count'],
                'types' => $types,
                'tier' => count($g['tiers']) === 1 ? (string) array_key_first($g['tiers']) : null,
            ];
        }

        return $out;
    }

    /** @return list<array{path: string, type: string, label: string, tier: string, value: string|array<string, string>|null, deprecated: bool, hidden: bool}> */
    public function tokens(int $siteId, string $group, ?string $type = null): array
    {
        $view = $this->view($siteId);
        if ($view === null) {
            return [];
        }
        $prefix = rtrim($group, '.');
        $out = [];
        foreach ($view->tokens() as $name => $token) {
            if (($prefix !== '' && ! str_starts_with((string) $name, $prefix . '.')) || ($type !== null && $token['type'] !== $type)) {
                continue;
            }
            $out[] = [
                'path' => (string) $name,
                'type' => (string) $token['type'],
                'label' => (string) $token['label'],
                'tier' => (string) $token['tier'],
                'value' => $token['values']['root'] ?? null,
                'deprecated' => (bool) $token['deprecated'],
                'hidden' => ! empty($token['hidden']),
            ];
        }

        return $out;
    }

    public function has(int $siteId, string $path, ?string $type = null): bool
    {
        $view = $this->view($siteId);
        if ($view === null || $path === '') {
            return false;
        }
        if (str_starts_with($path, 'scheme:')) {
            return $type === null && $view->scheme(substr($path, 7)) !== null;
        }
        if (str_starts_with($path, Reference::MOTION_PREFIX)) {
            return $type === null && $view->motionPreset($path) !== null;
        }
        if (Reference::looksLikeVariant($path)) {
            return $type === null && $view->variant($path) !== null;
        }
        $token = $view->token($path);
        if ($token !== null) {
            return $type === null || $token['type'] === $type;
        }
        $prefix = rtrim($path, '.') . '.';
        foreach ($view->tokens() as $name => $t) {
            if (str_starts_with((string) $name, $prefix) && ($type === null || $t['type'] === $type)) {
                return true;
            }
        }

        return false;
    }

    // -- schemes (API 6) -------------------------------------------------------------------------------

    /**
     * The live build's schemes, in the order a scheme picker lists them (the build's), each with
     * what the picker's cards draw: the same label, description and colours as picker().
     *
     * @return list<array{name: string, ref: string, label: string, description: ?string, default: bool, hidden: bool, preview: array{surface: ?string, text: ?string, muted: ?string, action: ?string}}>
     */
    public function schemes(int $siteId): array
    {
        try {
            $view = $this->view($siteId);
            if ($view === null) {
                return [];
            }
            $default = $view->defaultScheme();
            $out = [];
            foreach ($view->schemes() as $name => $scheme) {
                $name = (string) $name;
                $choice = ChoiceSet::schemeChoice($view, $name);
                $preview = $choice['preview'];
                unset($preview['kind']);
                $out[] = [
                    'name' => $name,
                    'ref' => (string) $choice['ref'],
                    'label' => (string) $choice['label'],
                    'description' => $choice['hint'],
                    'default' => $name === $default,
                    // As tokens() (API 4): shown to editors unless the build says otherwise.
                    'hidden' => ! empty($scheme['hidden']),
                    'preview' => $preview,
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            $this->log('schemes() failed: ' . $e->getMessage());

            return [];
        }
    }

    // -- named assets (API 5) --------------------------------------------------------------------------

    /** @return list<array{name: string, label: string, url: string, value: string, alt: ?string, description: ?string, cssName: string, schemes: array<string, string>}> */
    public function namedAssets(int $siteId): array
    {
        if ($this->namedAssets === null) {
            return [];
        }
        try {
            return array_values(($this->namedAssets)($siteId));
        } catch (\Throwable $e) {
            $this->log('namedAssets() failed: ' . $e->getMessage());

            return [];
        }
    }

    /** @return array{name: string, label: string, url: string, value: string, alt: ?string, description: ?string, cssName: string, schemes: array<string, string>}|null */
    public function namedAsset(int $siteId, string $name): ?array
    {
        $name = str_starts_with($name, 'asset:') ? substr($name, 6) : $name;
        foreach ($this->namedAssets($siteId) as $asset) {
            if ($asset['name'] === $name) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * A live build's assets as namedAssets() lists them, URLs resolved for the build's site (what
     * each CMS passes as $namedAssets).
     *
     * @return list<array{name: string, label: string, url: string, value: string, alt: ?string, description: ?string, cssName: string, schemes: array<string, string>}>
     */
    public static function assetsOf(LiveBuild $build): array
    {
        $out = [];
        foreach (array_keys((array) ($build->manifest()['assets'] ?? [])) as $name) {
            $asset = $build->asset((string) $name);
            if ($asset === null) {
                continue;
            }
            $schemes = [];
            foreach ((array) ($build->manifest()['assets'][$name]['schemes'] ?? []) as $scheme => $value) {
                if (is_string($value) && $value !== $asset['value']) {
                    $schemes[(string) $scheme] = $build->asset((string) $name, (string) $scheme)['url'] ?? $value;
                }
            }
            $out[] = [
                'name' => $asset['name'],
                'label' => $asset['label'],
                'url' => $asset['url'],
                'value' => $asset['value'],
                'alt' => $asset['alt'],
                'description' => $asset['description'],
                'cssName' => $asset['cssName'],
                'schemes' => $schemes,
            ];
        }

        return $out;
    }

    // -- the grid and layout presets (API 2) ----------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function grid(int $siteId): ?array
    {
        try {
            $grid = $this->view($siteId)?->grid();
            if ($grid === null) {
                return null;
            }
            $length = fn ($e) => ['token' => (string) ($e['token'] ?? ''), 'cssName' => (string) ($e['cssName'] ?? ''), 'value' => (string) ($e['value'] ?? '')];
            $map = fn ($items) => is_array($items) ? array_map($length, $items) : [];

            return [
                'columns' => (int) $grid['columns'],
                'minSpan' => (int) ($grid['minSpan'] ?? 1),
                'gutter' => $length($grid['gutter'] ?? []),
                'containers' => $map($grid['containers'] ?? []),
                'breakpoints' => $map($grid['breakpoints'] ?? []),
                'presets' => array_values(array_map(fn (array $p) => [
                    'name' => (string) $p['name'],
                    'label' => (string) $p['label'],
                    'spans' => array_map('intval', (array) $p['spans']),
                    'stackBelow' => (string) $p['stackBelow'],
                    'tablet' => is_array($p['tablet'] ?? null) ? array_map('intval', $p['tablet']) : null,
                    'minSlot' => (int) $p['minSlot'],
                ], (array) ($grid['presets'] ?? []))),
                'presetsDefault' => (bool) ($grid['presetsDefault'] ?? false),
            ];
        } catch (\Throwable $e) {
            $this->log('grid() failed: ' . $e->getMessage());

            return null;
        }
    }

    // -- motion presets (API 7) ------------------------------------------------------------------------

    /**
     * The live build's motion presets (1.5.0): entrances then interactions, in file order, as a
     * motion picker offers them. [] when the site isn't ready or has none; never throws.
     *
     * @return list<array{name: string, ref: string, kind: string, attribute: string, label: string, description: ?string, moves: bool, preview: array<string, mixed>}>
     */
    public function motion(int $siteId): array
    {
        try {
            $view = $this->view($siteId);
            if ($view === null) {
                return [];
            }
            $out = [];
            foreach ($view->motionPresets() as $p) {
                $preview = ChoiceSet::motionPreview($p);
                unset($preview['kind']);
                $moves = $p['kind'] === 'entrance'
                    ? (($p['move'] ?? null) !== null || ($p['scale'] ?? null) !== null)
                    : (bool) array_filter((array) ($p['states'] ?? []), fn ($s) => isset($s['move']) || isset($s['scale']));
                $out[] = [
                    'name' => (string) $p['name'],
                    'ref' => 'motion:' . $p['name'],
                    'kind' => (string) $p['kind'],
                    'attribute' => (string) $p['attribute'],
                    'label' => (string) $p['label'],
                    'description' => is_string($p['description'] ?? null) ? $p['description'] : null,
                    'moves' => $moves,
                    'preview' => $preview,
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            $this->log('motion() failed: ' . $e->getMessage());

            return [];
        }
    }

    // -- component variants (API 3) --------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function variants(int $siteId, ?string $group = null): array
    {
        try {
            $view = $this->view($siteId);
            if ($view === null) {
                return [];
            }
            $groups = $group === null ? array_values($view->variantGroups()) : array_values(array_filter([$view->variantGroup($group)]));
            $out = [];
            foreach ($groups as $g) {
                $default = null;
                foreach ($g['variants'] as $v) {
                    if ($v['default']) {
                        $default = $v;
                    }
                }
                $variants = [];
                foreach ($g['variants'] as $v) {
                    $preview = [];
                    foreach ((array) $g['tokens'] as $token) {
                        $value = $v['values'][$token]['root'] ?? null;
                        $base = $default['values'][$token]['root'] ?? null;
                        if ($value === $base && ! $v['default']) {
                            continue;
                        }
                        if ($v['default'] && ! in_array($token, $this->overriddenAnywhere($g), true)) {
                            continue;
                        }
                        $t = $view->token((string) $token);
                        $preview[] = ['token' => (string) $token, 'label' => (string) ($t['label'] ?? $token), 'type' => (string) ($t['type'] ?? ''), 'value' => $value, 'default' => $base];
                    }
                    $choice = ChoiceSet::variantPreview($view, $g, $v);
                    unset($choice['kind']);
                    $variants[] = [
                        'name' => (string) $v['name'],
                        'ref' => (string) $v['ref'],
                        'label' => (string) $v['label'],
                        'description' => is_string($v['description'] ?? null) ? $v['description'] : null,
                        'default' => (bool) $v['default'],
                        'preview' => $preview,
                        'colours' => $choice,
                    ];
                }
                $out[] = [
                    'group' => (string) $g['group'],
                    'key' => (string) $g['key'],
                    'label' => (string) $g['label'],
                    'default' => is_string($g['defaultVariant'] ?? null) ? $g['defaultVariant'] : null,
                    'tokens' => array_values(array_map('strval', (array) $g['tokens'])),
                    'variants' => $variants,
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            $this->log('variants() failed: ' . $e->getMessage());

            return [];
        }
    }

    /** @param array<string, mixed> $group @return list<string> tokens any variant of the group overrides */
    private function overriddenAnywhere(array $group): array
    {
        $out = [];
        foreach ($group['variants'] as $v) {
            array_push($out, ...array_map('strval', (array) $v['overrides']));
        }

        return array_values(array_unique($out));
    }

    // -- usage for content sources --------------------------------------------------------------------

    /** @param list<SourceCell> $cells */
    public function recordUsage(string $source, int $siteId, int $entryId, array $cells): int
    {
        try {
            $registry = $this->registry();
            if ($registry === null || $source === $this->builtIn || $registry->get($source) === null) {
                $this->log(sprintf('recordUsage(): "%s" isn\'t a registered, available content source; nothing recorded.', $source));

                return 0;
            }
            $items = [];
            $rows = [];
            $skipped = 0;
            foreach ($cells as $cell) {
                if (! $cell instanceof SourceCell || $cell->key->source !== $source || $cell->key->siteId !== $siteId || $cell->key->entryId !== $entryId) {
                    $skipped++;
                    continue;
                }
                $items[] = $cell->key->itemId;
                $value = trim($cell->value);
                if ($value !== '') {
                    $rows[] = $registry->row($cell, $value);
                }
            }
            if ($skipped > 0) {
                $this->log(sprintf('recordUsage(): %d cell%s of another source, site or entry were skipped (%s).', $skipped, $skipped === 1 ? '' : 's', $source));
            }
            $this->usage()?->recordSource($siteId, $entryId, $source, $items, $rows);

            return count($rows);
        } catch (\Throwable $e) {
            $this->log('recordUsage() failed: ' . $e->getMessage());

            return 0;
        }
    }

    public function forget(string $source, string $itemId): int
    {
        if ($source === $this->builtIn || $itemId === '') {
            return 0;
        }
        try {
            return $this->usage()?->forget($source, $itemId) ?? 0;
        } catch (\Throwable $e) {
            $this->log('forget() failed: ' . $e->getMessage());

            return 0;
        }
    }

    // -- internals ------------------------------------------------------------------------------------

    /** A site's live build, read once. @internal for the CMS wrapper (EE's settingsForm()). */
    public function view(int $siteId): ?ManifestView
    {
        if (! array_key_exists($siteId, $this->views)) {
            try {
                $this->views[$siteId] = ($this->manifest)($siteId);
            } catch (\Throwable) {
                $this->views[$siteId] = null;
            }
        }

        return $this->views[$siteId];
    }

    /** @internal for the CMS wrapper */
    public function log(string $message): void
    {
        try {
            if ($this->log !== null) {
                ($this->log)('Variflow integration: ' . $message);
            }
        } catch (\Throwable) {
        }
    }

    /** @internal for the CMS wrapper */
    public function prepare(): void
    {
        if ($this->prepare !== null) {
            ($this->prepare)();
        }
    }

    private static function settings(FieldOptions $o): FieldSettings
    {
        return FieldSettings::fromArray($o->toArray());
    }

    private function registry(): ?SourceRegistry
    {
        return $this->sources === null ? null : ($this->sources)();
    }

    private function usage(): ?UsageWriter
    {
        return $this->usage === null ? null : ($this->usage)();
    }
}
