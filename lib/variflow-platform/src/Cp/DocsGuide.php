<?php

namespace BisonDigital\Variflow\Platform\Cp;

/**
 * The user guide inside the CP: reads docs/site/cp.json (built by tools/docs-site/build.php) and
 * turns the guide's links and images into CP URLs. Kept free of EE so it can be tested.
 */
final class DocsGuide
{
    /** @param array<string, mixed> $data cp.json */
    private function __construct(private readonly array $data)
    {
    }

    public static function load(string $dir): ?self
    {
        $file = rtrim($dir, '/') . '/cp.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) && isset($data['pages'], $data['nav']) && is_array($data['pages']) ? new self($data) : null;
    }

    public function version(): string
    {
        return (string) ($this->data['version'] ?? '');
    }

    /** @return array<string, list<string>> group => page slugs */
    public function nav(): array
    {
        return $this->data['nav'];
    }

    /** @return array<string, array<string, mixed>> */
    public function pages(): array
    {
        return $this->data['pages'];
    }

    /** @return array<string, mixed>|null title, desc, html, toc */
    public function page(string $slug): ?array
    {
        return isset($this->data['pages'][$slug]) && is_array($this->data['pages'][$slug]) ? $this->data['pages'][$slug] : null;
    }

    /** @return array{0: ?string, 1: ?string} previous and next page slugs */
    public function around(string $slug): array
    {
        $order = array_merge(...array_values($this->data['nav']));
        $i = array_search($slug, $order, true);

        return [$i !== false && $i > 0 ? $order[$i - 1] : null, $i !== false && $i < count($order) - 1 ? $order[$i + 1] : null];
    }

    /**
     * The page's HTML with "page.html#id" links and "img/x.webp" images as CP URLs. External links
     * open in a new tab, away from the CP.
     *
     * @param callable(string): string $pageUrl  slug => URL
     * @param callable(string): string $imageUrl file => URL
     */
    public static function rewrite(string $html, callable $pageUrl, callable $imageUrl): string
    {
        $html = (string) preg_replace_callback('/(href|src)="img\/([a-z0-9-]+\.webp)"/', fn ($m) => $m[1] . '="' . htmlspecialchars($imageUrl($m[2]), ENT_QUOTES) . '"', $html);
        $html = (string) preg_replace_callback('/href="([a-z0-9-]+)\.html(#[^"]*)?"/', fn ($m) => 'href="' . htmlspecialchars($pageUrl($m[1]), ENT_QUOTES) . ($m[2] ?? '') . '"', $html);

        return (string) preg_replace('/<a href="(https?:\/\/[^"]+)"/', '<a href="$1" target="_blank" rel="noopener"', $html);
    }

    /**
     * The image file to serve for ?img=, or null. Only a plain name that's in the guide's image
     * folder: no paths, no other extensions.
     */
    public static function imagePath(string $dir, string $name): ?string
    {
        if (preg_match('/^[a-z0-9-]+\.webp$/', $name) !== 1) {
            return null;
        }
        $path = rtrim($dir, '/') . '/img/' . $name;

        return is_file($path) ? $path : null;
    }
}
