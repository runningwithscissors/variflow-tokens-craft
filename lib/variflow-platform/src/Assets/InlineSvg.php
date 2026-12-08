<?php

namespace BisonDigital\Variflow\Platform\Assets;

/**
 * {exp:variflow:asset output="inline"} (1.4.0): an SVG file's markup, safe to print into a page.
 *
 * Refuses (returns null) anything that could run script or load something else: <script>,
 * on* handlers, javascript: and data: URLs, <foreignObject>, entity declarations, and any
 * href, src or url() that isn't a fragment ("#id"). It doesn't try to clean a file: a refused
 * file is reported, and the template gets nothing. Adds role="img" and aria-label from the
 * alt text, or aria-hidden="true" when the asset is decorative ("").
 */
final class InlineSvg
{
    public const MAX_BYTES = 512 * 1024;

    /** Why the last render() refused, for the template debugger. */
    public ?string $refusal = null;

    public function render(string $svg, ?string $alt, string $class = ''): ?string
    {
        $this->refusal = null;
        if (strlen($svg) > self::MAX_BYTES) {
            return $this->refuse('it is over 512 KB');
        }
        // The prolog, comments and a DOCTYPE without an internal subset can go.
        $svg = (string) preg_replace('/^\xEF\xBB\xBF/', '', $svg);
        $svg = (string) preg_replace('/<\?xml[^>]*\?>/i', '', $svg);
        $svg = (string) preg_replace('/<!--.*?-->/s', '', $svg);
        if (preg_match('/<!ENTITY|<!DOCTYPE[^>]*\[/i', $svg) === 1) {
            return $this->refuse('it declares entities');
        }
        $svg = trim((string) preg_replace('/<!DOCTYPE[^>]*>/i', '', $svg));

        if (preg_match('/^<svg[\s>]/i', $svg) !== 1 || preg_match('#</svg>$#i', $svg) !== 1) {
            return $this->refuse('it isn\'t a single <svg> element');
        }
        $checks = [
            '/<\s*script\b/i' => 'it contains <script>',
            '/<\s*foreignObject\b/i' => 'it contains <foreignObject>',
            '/<\s*(iframe|embed|object|audio|video|image|use\b[^>]*\bhref\s*=\s*["\'](?!#))/i' => 'it embeds or loads another resource',
            '/\son[a-z]+\s*=/i' => 'it has an on* event attribute',
            '/\b(javascript|vbscript|data)\s*:/i' => 'it contains a javascript:, vbscript: or data: URL',
            '/\b(?:xlink:)?href\s*=\s*["\']\s*(?!#)/i' => 'it links to something outside the file',
            '/\bsrc\s*=/i' => 'it loads a src',
            '/url\(\s*["\']?\s*(?!#)/i' => 'it has a url() outside the file',
            '/@import/i' => 'it uses @import',
        ];
        foreach ($checks as $pattern => $reason) {
            if (preg_match($pattern, $svg) === 1) {
                return $this->refuse($reason);
            }
        }

        // The opening tag: drop any accessibility attributes it brings, then add ours.
        preg_match('/^<svg\b[^>]*>/i', $svg, $m);
        $open = $m[0];
        $tag = (string) preg_replace('/\s(role|aria-label|aria-hidden|focusable)\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $open);
        $attrs = $alt === null || $alt === ''
            ? ' aria-hidden="true" focusable="false"'
            : ' role="img" aria-label="' . self::attr($alt) . '"';
        if ($class !== '') {
            if (preg_match('/\sclass\s*=\s*"([^"]*)"/i', $tag, $c) === 1) {
                $tag = str_replace($c[0], ' class="' . self::attr(trim($c[1] . ' ' . $class)) . '"', $tag);
            } else {
                $attrs .= ' class="' . self::attr($class) . '"';
            }
        }
        $tag = (string) preg_replace('/^<svg\b/i', '<svg' . $attrs, $tag);

        return $tag . substr($svg, strlen($open));
    }

    private function refuse(string $reason): ?string
    {
        $this->refusal = $reason;

        return null;
    }

    private static function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
