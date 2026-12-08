<?php

namespace BisonDigital\Variflow\Craft\variables;

use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\twig\Extension;
use Craft;
use Twig\Markup;

/**
 * craft.variflow: the Twig functions as a template variable, and the Integration API's read-only
 * queries for the current site (C6).
 *
 *   {{ craft.variflow.css() }}  {{ craft.variflow.layoutCss() }}  {{ craft.variflow.motionCss() }}  {{ craft.variflow.value('color.surface.default') }}
 *   {{ craft.variflow.asset('logo', {as: 'img'}) }}
 *   {% set logo = craft.variflow.namedAsset('logo') %}  {{ logo.url }} {{ logo.alt }} {{ logo.schemes.dark ?? '' }}
 *   {% for a in craft.variflow.namedAssets() %} … {% endfor %}
 *   {% for s in craft.variflow.schemes() %} {{ s.label }} ({{ s.ref }}){{ s.default ? ', the default' }} {% endfor %}
 *   {% for p in craft.variflow.motion() %} {{ p.label }} ({{ p.attribute }}="{{ p.name }}") {% endfor %}
 *   craft.variflow.grid()  craft.variflow.variants('button')  craft.variflow.groups()  craft.variflow.tokens('color')  craft.variflow.has('scheme:dark')
 */
class VariflowVariable
{
    /** @param array<string, mixed> $options */
    public function css(array $options = []): Markup
    {
        return Extension::css($options);
    }

    /** @param array<string, mixed> $options */
    public function layoutCss(array $options = []): Markup
    {
        return Extension::layoutCss($options);
    }

    /** The motion stylesheet and script (1.5.0), as variflowMotionCss(). @param array<string, mixed> $options */
    public function motionCss(array $options = []): Markup
    {
        return Extension::motionCss($options);
    }

    /** The motion presets (API 7). @return list<array<string, mixed>> */
    public function motion(): array
    {
        return $this->integration(fn ($i, int $site) => $i->motion($site), []);
    }

    /** @param array<string, mixed> $options */
    public function value(string $name, array $options = []): Markup
    {
        return Extension::value($name, $options);
    }

    /** @param array<string, mixed> $options */
    public function asset(string $name, array $options = []): Markup|string
    {
        return Extension::asset($name, $options);
    }

    /** @return list<array<string, mixed>> */
    public function namedAssets(): array
    {
        return $this->integration(fn ($i, int $site) => $i->namedAssets($site), []);
    }

    /** @return array<string, mixed>|null */
    public function namedAsset(string $name): ?array
    {
        return $this->integration(fn ($i, int $site) => $i->namedAsset($site, $name), null);
    }

    /** The schemes (API 6). @return list<array<string, mixed>> */
    public function schemes(): array
    {
        return $this->integration(fn ($i, int $site) => $i->schemes($site), []);
    }

    /** @return array<string, mixed>|null */
    public function grid(): ?array
    {
        return $this->integration(fn ($i, int $site) => $i->grid($site), null);
    }

    /** @return list<array<string, mixed>> */
    public function variants(?string $group = null): array
    {
        return $this->integration(fn ($i, int $site) => $i->variants($site, $group), []);
    }

    /** @return list<array<string, mixed>> */
    public function groups(?string $type = null): array
    {
        return $this->integration(fn ($i, int $site) => $i->groups($site, $type), []);
    }

    /** @return list<array<string, mixed>> */
    public function tokens(string $group = '', ?string $type = null): array
    {
        return $this->integration(fn ($i, int $site) => $i->tokens($site, $group, $type), []);
    }

    public function has(string $path, ?string $type = null): bool
    {
        return $this->integration(fn ($i, int $site) => $i->has($site, $path, $type), false);
    }

    /** For the current site; $fallback when the plugin isn't there. */
    private function integration(\Closure $fn, mixed $fallback): mixed
    {
        $plugin = Plugin::getInstance();
        if ($plugin === null) {
            return $fallback;
        }
        try {
            return $fn($plugin->integration, (int) Craft::$app->getSites()->getCurrentSite()->id);
        } catch (\Throwable $e) {
            Craft::warning('Variflow: ' . $e->getMessage(), 'variflow');

            return $fallback;
        }
    }
}
