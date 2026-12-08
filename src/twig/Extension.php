<?php

namespace BisonDigital\Variflow\Craft\twig;

use BisonDigital\Variflow\Craft\Plugin;
use Craft;
use craft\helpers\Template;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/**
 *   {{ variflowCss() }}                         <link> to the live build's stylesheet
 *   {{ variflowCss({inline: true}) }}           the stylesheet in a <style> tag
 *   {{ variflowLayoutCss() }}                   <link> to the layout stylesheet (token files with a grid)
 *   {{ variflowMotionCss() }}                   the motion stylesheet and deferred script (token files with motion presets)
 *   {{ variflowMotionCss({inline: true}) }}     both in the page
 *   {{ variflowValue('color.action.primary') }}                         var(--vf-color-action-primary)
 *   {{ variflowValue('typography.body', {part: 'font-size'}) }}         var(--vf-typography-body-font-size)
 *   {{ variflowValue('color.action.primary', {format: 'raw', scheme: 'dark'}) }}  #8db8a8
 *   {{ variflowAsset('logo') }}                          https://example.com/images/logo.svg (an asset's URL)
 *   {{ variflowAsset('logo', {as: 'img', class: 'site-logo'}) }}   <img src="…" alt="…" class="site-logo">
 *   {{ variflowAsset('logo', {as: 'inline', scheme: 'dark'}) }}    the dark scheme's SVG, role="img"
 *
 * Each works for the current site, outputs nothing when no build is live, and never throws on
 * the front end: a problem is logged instead. The same functions are on craft.variflow.
 */
class Extension extends AbstractExtension
{
    public function getName(): string
    {
        return 'Variflow Tokens';
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('variflowCss', [self::class, 'css']),
            new TwigFunction('variflowLayoutCss', [self::class, 'layoutCss']),
            new TwigFunction('variflowMotionCss', [self::class, 'motionCss']),
            new TwigFunction('variflowValue', [self::class, 'value']),
            new TwigFunction('variflowAsset', [self::class, 'asset']),
        ];
    }

    /** @param array<string, mixed> $options */
    public static function css(array $options = []): Markup
    {
        return self::guard(fn (TokensOutput $out, ?string &$reason) => $out->css($options, $reason));
    }

    /** @param array<string, mixed> $options */
    public static function layoutCss(array $options = []): Markup
    {
        return self::guard(fn (TokensOutput $out, ?string &$reason) => $out->layoutCss($options, $reason));
    }

    /** @param array<string, mixed> $options */
    public static function motionCss(array $options = []): Markup
    {
        return self::guard(fn (TokensOutput $out, ?string &$reason) => $out->motionCss($options, $reason));
    }

    /** @param array<string, mixed> $options */
    public static function value(string $name, array $options = []): Markup
    {
        return self::guard(fn (TokensOutput $out, ?string &$reason) => $out->value($name, $options, $reason));
    }

    /**
     * An asset: its URL as plain text (Twig escapes it), or an <img> or inline SVG as markup, as
     * EE's {exp:variflow:asset} outputs HTML only for those.
     *
     * @param array<string, mixed> $options
     */
    public static function asset(string $name, array $options = []): Markup|string
    {
        $reason = null;
        $html = false;
        try {
            $out = (new TokensOutput(self::live()))->asset($name, $options, $reason, $html);
        } catch (\Throwable $e) {
            Craft::warning('Variflow: ' . $e->getMessage(), 'variflow');

            return '';
        }
        if ($reason !== null) {
            // EE notes it in the template debugger; Craft logs info only in dev mode.
            Craft::info('Variflow: ' . $reason, 'variflow');
        }

        return $html ? Template::raw($out) : $out;
    }

    /** The current site's live build, or null when the plugin isn't there. */
    private static function live(): ?\BisonDigital\Variflow\Platform\Build\LiveBuild
    {
        $plugin = Plugin::getInstance();

        return $plugin === null ? null : $plugin->builds->live($plugin->siteConfigs->current());
    }

    /** @param callable(TokensOutput, ?string&): string $fn */
    private static function guard(callable $fn): Markup
    {
        $reason = null;
        try {
            $html = $fn(new TokensOutput(self::live()), $reason);
        } catch (\Throwable $e) {
            Craft::warning('Variflow: ' . $e->getMessage(), 'variflow');

            return Template::raw('');
        }
        if ($reason !== null) {
            Craft::info('Variflow: ' . $reason, 'variflow');
        }

        return Template::raw($html);
    }
}
