<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * A named file the token file points at: a logo, a mark, a default social image (1.3.0).
 * Assets aren't tokens (DTCG has no image type), so they live under the root's
 * $extensions.variflow.assets, apart from the token tree. A scheme can swap the file.
 *
 * The value is kept as written; the validator checks its form ("/…" or "https://…").
 * $alt is null when the file doesn't give one, and "" when the asset is decorative.
 */
final class Asset
{
    /** Lowercase; starts with a letter; dots group ("logo.reversed"). */
    public const NAME_PATTERN = '/^[a-z][a-z0-9-]*(\.[a-z0-9][a-z0-9-]*)*$/';

    /** CSS custom properties for assets sit under this segment: --vf-asset-logo. */
    public const CSS_SEGMENT = 'asset';

    public function __construct(
        public readonly string $name,
        public readonly mixed $value,
        public readonly ?string $label,
        public readonly ?string $alt,
        public readonly ?string $description,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * A site-relative path ("/themes/…", not "//host/…") or an absolute https:// URL, with no
     * spaces, control characters, backslashes, quotes, angle brackets, or "." and ".." segments.
     */
    public static function isValidValue(mixed $value): bool
    {
        if (! is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f\\\\"\'<>`]/', $value) === 1) {
            return false;
        }
        // No "." or ".." segments: a path must name a file under the webroot as written.
        $path = (string) (parse_url($value, PHP_URL_PATH) ?? '');
        if (preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1) {
            return false;
        }
        if (str_starts_with($value, '/')) {
            return ! str_starts_with($value, '//');
        }

        return preg_match('#^https://[^/\s]+#i', $value) === 1;
    }

    public static function isUrl(string $value): bool
    {
        return stripos($value, 'https://') === 0;
    }

    /** "--vf-asset-logo"; dots flatten to hyphens, as token names do. */
    public static function cssName(string $name, string $prefix): string
    {
        return Naming::cssName(self::CSS_SEGMENT . '.' . $name, $prefix);
    }

    /** The label pickers and the CP show: the file's, else one made from the name. */
    public function displayLabel(): string
    {
        return $this->label ?? Naming::label($this->name);
    }
}
