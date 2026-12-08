<?php

namespace BisonDigital\Variflow\Platform\Assets;

use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Platform\Site\SiteConfig;

/**
 * A file an editor picked in the CMS's own file manager (EE's File Manager, Craft's Assets), as
 * the value an asset stores (Craft C6; the rule EE's Assets page applies):
 *
 * - a file under the site's webroot is stored as its path from there ("/uploads/logo.svg"), so it
 *   moves with the site between environments, and can be inlined;
 * - any other file is stored as its URL, which must be https:// (a CDN or a remote volume);
 * - a file with no public URL at all (a private volume) is refused.
 */
final class PickedFile
{
    public const PATH = 'path';
    public const URL = 'url';

    /**
     * @param string|null $absolute the file on this server, when the file manager keeps it locally
     * @param string|null $url      its public URL, null when it has none
     * @param bool        $public   whether its storage gives files public URLs at all
     * @param string      $file     the file's name, for messages
     * @param string      $where    the storage's name (the volume or upload folder), for messages
     * @return array{value: ?string, how: ?string, refusal: ?string} how: PATH or URL; refusal: why it can't be used
     */
    public static function value(SiteConfig $site, ?string $absolute, ?string $url, bool $public, string $file, string $where): array
    {
        if (! $public) {
            return self::refuse(sprintf('%s is in %s, whose files have no public URLs, so a page can\'t link to it. Pick a file from storage with public URLs, or give the file\'s https:// address.', $file, $where));
        }
        $path = $absolute === null ? null : AssetLibrary::sitePath($site, $absolute);
        if ($path !== null) {
            return Asset::isValidValue($path)
                ? ['value' => $path, 'how' => self::PATH, 'refusal' => null]
                : self::refuse(sprintf('%s can\'t be used by its path, %s: an asset path can\'t have spaces, quotes or angle brackets. Rename the file and pick it again.', $file, $path));
        }
        $url = $url === null ? null : trim($url);
        if ($url !== null && Asset::isUrl($url) && Asset::isValidValue($url)) {
            return ['value' => $url, 'how' => self::URL, 'refusal' => null];
        }
        if ($url !== null && Asset::isUrl($url)) {
            return self::refuse(sprintf('%s\'s address, %s, can\'t be used: an asset URL can\'t have spaces, quotes or angle brackets. Rename the file and pick it again.', $file, $url));
        }

        return self::refuse(sprintf('%s is in %s, outside the site\'s web root, and its address (%s) isn\'t https://, so it can\'t be used. Pick a file from storage under the web root or with https:// URLs.', $file, $where, $url ?? 'none'));
    }

    /** @return array{value: null, how: null, refusal: string} */
    private static function refuse(string $why): array
    {
        return ['value' => null, 'how' => null, 'refusal' => $why];
    }
}
