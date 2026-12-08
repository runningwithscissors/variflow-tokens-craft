<?php

namespace BisonDigital\Variflow\Craft\twig;

use BisonDigital\Variflow\Platform\Build\LiveBuild;

/**
 * What the Twig functions output, from a site's live build. No Craft calls, so it can be tested
 * alone. Front-end output never throws: with no live build each one outputs '' and gives a reason
 * for the log, as the EE add-on's tags do.
 */
final class TokensOutput
{
    public function __construct(private readonly ?LiveBuild $live)
    {
    }

    /**
     * <link> to the live build's stylesheet, or with ['inline' => true] the stylesheet in a <style>
     * tag ({exp:variflow:css}).
     *
     * @param array<string, mixed> $options
     */
    public function css(array $options = [], ?string &$reason = null): string
    {
        $reason = null;
        if (self::inline($options)) {
            $css = $this->live?->css();
            if ($css === null) {
                $reason = 'no live build, so variflowCss({inline: true}) output nothing.';

                return '';
            }

            return self::style($css);
        }
        $url = $this->live?->cssUrl();
        if ($url === null) {
            $reason = 'no live build, so variflowCss() output nothing. Run php craft variflow/build.';

            return '';
        }

        return self::link($url);
    }

    /**
     * The opt-in layout stylesheet ({exp:variflow:layout_css}): nothing when the token file has
     * no grid.
     *
     * @param array<string, mixed> $options
     */
    public function layoutCss(array $options = [], ?string &$reason = null): string
    {
        $reason = null;
        $none = 'no layout stylesheet in the live build (no build yet, or the token file has no grid), so variflowLayoutCss() output nothing.';
        if (self::inline($options)) {
            $css = $this->live?->layoutCss();
            if ($css === null) {
                $reason = $none;

                return '';
            }

            return self::style($css);
        }
        $url = $this->live?->layoutUrl();
        if ($url === null) {
            $reason = $none;

            return '';
        }

        return self::link($url);
    }

    /**
     * The opt-in motion stylesheet and script ({exp:variflow:motion_css}, 1.5.0): a <link> and a
     * deferred <script>, or with ['inline' => true] both in the page. Nothing when the token file
     * has no motion presets.
     *
     * @param array<string, mixed> $options
     */
    public function motionCss(array $options = [], ?string &$reason = null): string
    {
        $reason = null;
        $inline = self::inline($options);
        if ($this->live === null) {
            $reason = 'no live build, so variflowMotionCss() output nothing.';

            return '';
        }

        return $this->live->motionHtml($inline, $reason, $inline ? 'variflowMotionCss({inline: true})' : 'variflowMotionCss()');
    }

    /**
     * A token as var(--vf-…), or with ['format' => 'raw'] its resolved value
     * ({exp:variflow:value}). Options: part, format, scheme.
     *
     * @param array<string, mixed> $options
     */
    public function value(string $name, array $options = [], ?string &$reason = null): string
    {
        $reason = null;
        $name = trim($name);
        if ($this->live === null || $name === '') {
            return '';
        }
        $part = isset($options['part']) && $options['part'] !== '' ? (string) $options['part'] : null;
        $scheme = isset($options['scheme']) && $options['scheme'] !== '' ? (string) $options['scheme'] : null;
        $raw = strtolower((string) ($options['format'] ?? '')) === 'raw' || ($options['raw'] ?? false) === true;
        $value = $this->live->value($name, $part, $raw, $scheme);
        if ($value === null) {
            $reason = sprintf('variflowValue(\'%s\') matched nothing in the live build.', $name);

            return '';
        }

        return $value;
    }

    /**
     * A named asset ({exp:variflow:asset}, 1.4.0): its URL by default; with ['as' => 'img'] an
     * <img> (alt text from the asset, or 'alt'; plus class, width, height and loading); with
     * ['as' => 'inline'] an .svg file's markup with role="img", refused (nothing output) when the
     * file could run script or load anything else. 'scheme' picks that scheme's file.
     *
     * $html says whether the output is markup (img, inline) or plain text (the URL), so Twig
     * escapes only the URL.
     *
     * @param array<string, mixed> $options
     */
    public function asset(string $name, array $options = [], ?string &$reason = null, ?bool &$html = null): string
    {
        $reason = null;
        $html = false;
        $name = trim($name);
        if ($name === '') {
            $reason = 'variflowAsset() needs an asset name.';

            return '';
        }
        $call = sprintf('variflowAsset(\'%s\')', $name);
        if ($this->live?->build() === null) {
            $reason = sprintf('no live build, so %s output nothing.', $call);

            return '';
        }
        $scheme = isset($options['scheme']) && $options['scheme'] !== '' ? (string) $options['scheme'] : null;
        if ($scheme !== null && ! $this->live->hasScheme($scheme)) {
            $reason = sprintf('%s: there\'s no scheme "%s"; using the asset\'s own file.', $call, $scheme);
        }
        $asset = $this->live->asset($name, $scheme);
        if ($asset === null) {
            $reason = sprintf('%s matched nothing in the live build.', $call);

            return '';
        }
        if (array_key_exists('alt', $options) && $options['alt'] !== null) {
            $asset['alt'] = (string) $options['alt'];
        }
        $as = strtolower((string) ($options['as'] ?? 'url'));
        $class = trim((string) ($options['class'] ?? ''));

        switch ($as) {
            case 'img':
                if ($asset['alt'] === null) {
                    $reason = sprintf('asset "%s" has no alt text; the <img> gets alt="". Add "alt" to the asset, or {alt: \'\'} to the call.', $name);
                }
                $out = '<img src="' . self::attr($asset['url']) . '" alt="' . self::attr($asset['alt'] ?? '') . '"';
                foreach (['class' => $class, 'width' => $options['width'] ?? null, 'height' => $options['height'] ?? null, 'loading' => $options['loading'] ?? null] as $attr => $value) {
                    if ((is_string($value) || is_int($value)) && (string) $value !== '') {
                        $out .= ' ' . $attr . '="' . self::attr((string) $value) . '"';
                    }
                }
                $html = true;

                return $out . '>';
            case 'inline':
                $svg = $this->live->inlineSvg($asset, $class, $why);
                if ($svg === null) {
                    $reason = sprintf('%s with {as: \'inline\'} output nothing: %s.', $call, $why);

                    return '';
                }
                $html = true;

                return $svg;
            case 'url':
                return $asset['url'];
            default:
                $reason = sprintf('%s: "as" is url, img or inline, not "%s"; output the URL.', $call, $as);

                return $asset['url'];
        }
    }

    private static function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string, mixed> $options */
    private static function inline(array $options): bool
    {
        $inline = $options['inline'] ?? false;

        return $inline === true || in_array(strtolower((string) $inline), ['yes', 'y', 'true', '1'], true);
    }

    private static function link(string $url): string
    {
        return '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES) . '">';
    }

    private static function style(string $css): string
    {
        return '<style>' . str_ireplace('</style', '<\/style', $css) . '</style>';
    }
}
