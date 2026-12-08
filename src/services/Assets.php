<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Core\Validate\Issue;
use BisonDigital\Variflow\Craft\assets\TemplateUsage;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Platform\Assets\AssetLibrary;
use BisonDigital\Variflow\Platform\Assets\AssetRefused;
use BisonDigital\Variflow\Platform\Assets\PickedFile;
use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use Craft;
use craft\base\Component;
use craft\base\LocalFsInterface;
use craft\elements\Asset as AssetElement;
use craft\helpers\FileHelper;

/**
 * Tokens › Assets ($plugin->assets, C6): EE's Assets page over Craft's own Assets. The model and
 * every write are the platform's AssetLibrary, shared with EE: saves go to the assets file beside
 * the token file ("site.tokens.json" → "site.assets.json"), never to the token file, and each
 * save builds at once. A save that would break the build is put back.
 *
 * Files come from Craft's Assets (a volume picked or uploaded to in the element select modal).
 * A file under @webroot is stored as its path from there ("/uploads/logo.svg"); any other as its
 * https:// URL; a volume without public URLs is refused (PickedFile).
 *
 * The assets file is project content beside the token file, not project config. As C5 decided
 * for import, the page is review-only when allowAdminChanges is off: add and replace assets in
 * development, then deploy the assets file.
 */
class Assets extends Component
{
    public const IMAGE = '/\.(svg|png|jpe?g|gif|webp|avif)$/i';

    private ?AssetLibrary $library = null;

    private ?BuildResult $built = null;

    public function library(): AssetLibrary
    {
        $builds = Plugin::getInstance()->builds;

        return $this->library ??= new AssetLibrary($builds->files(), $builds->core());
    }

    /** Whether this environment may write the assets file (allowAdminChanges, as import). */
    public function writable(): bool
    {
        return (bool) Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    /**
     * The page's rows: AssetLibrary::overview() with each asset's URL, preview, CSS variable,
     * Twig call and the templates that name it.
     *
     * @return array{rows: list<array<string, mixed>>, schemes: array<string, string>, problem: ?string}
     */
    public function overview(SiteConfig $site, ?string $templates = null): array
    {
        $overview = $this->library()->overview($site);
        $templates ??= Craft::$app->getPath()->getSiteTemplatesPath();
        $usage = TemplateUsage::scan(array_column($overview['rows'], 'name'), $site->prefix, TemplateUsage::templates($templates));
        $overview['rows'] = array_map(fn (array $row) => $row + [
            'url' => $site->assetUrl((string) $row['value']),
            'isImage' => preg_match(self::IMAGE, (string) parse_url((string) $row['value'], PHP_URL_PATH)) === 1,
            'css' => Asset::cssName((string) $row['name'], $site->prefix),
            'tag' => TemplateUsage::tag((string) $row['name'], (string) $row['value']),
            'usedIn' => $usage[$row['name']] ?? [],
            'swapUrls' => array_map(fn (array $swap) => $site->assetUrl((string) $swap['value']), $row['swaps']),
        ], $overview['rows']);

        return $overview;
    }

    /**
     * The picker's sources: volumes whose files have public URLs, as "volume:<uid>". Craft's
     * Temporary Uploads and private volumes are left out, since a page can't link to their files
     * (pick() still refuses them if one is posted).
     *
     * @return list<string>
     */
    public function pickerSources(): array
    {
        $sources = [];
        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            try {
                $public = (bool) ($volume->getFs()->hasUrls ?? false);
            } catch (\Throwable) {
                $public = false;
            }
            if ($public) {
                $sources[] = 'volume:' . $volume->uid;
            }
        }

        return $sources;
    }

    /**
     * A file from Craft's Assets as an asset's value.
     *
     * @return array{value: ?string, how: ?string, refusal: ?string, filename: ?string}
     */
    public function pick(SiteConfig $site, int $assetId): array
    {
        $asset = $assetId > 0 ? AssetElement::find()->id($assetId)->status(null)->one() : null;
        if (! $asset instanceof AssetElement) {
            return ['value' => null, 'how' => null, 'refusal' => Craft::t('variflow', 'variflow_cp_asset_pick_unknown'), 'filename' => null];
        }
        $volume = $asset->getVolume();
        $fs = $volume->getFs();
        $public = (bool) ($fs->hasUrls ?? false);
        $absolute = $fs instanceof LocalFsInterface
            ? FileHelper::normalizePath($fs->getRootPath() . DIRECTORY_SEPARATOR . $volume->getSubpath() . $asset->getPath())
            : null;
        try {
            $url = $public ? $asset->getUrl() : null;
        } catch (\Throwable) {
            $url = null;
        }

        return PickedFile::value($site, $absolute, $url, $public, $asset->getFilename(), sprintf('the %s volume', $volume->name)) + ['filename' => $asset->getFilename()];
    }

    /**
     * Adds or changes an asset (AssetLibrary::save()), then builds. A refusal or a build the save
     * breaks comes back as the message (the file is then as it was); null when it's saved.
     *
     * @param array<string, string> $swaps scheme => file ("" for none)
     */
    public function save(SiteConfig $site, ?string $was, string $name, string $value, string $label, ?string $alt, string $description, array $swaps): ?string
    {
        if (! $this->writable()) {
            return Craft::t('variflow', 'variflow_cp_assets_review_only');
        }
        try {
            $previous = $this->library()->save($site, $was, $name, $value, $label, $alt, $description, $swaps);
        } catch (AssetRefused $e) {
            return $e->getMessage();
        } catch (\RuntimeException $e) {
            return sprintf(Craft::t('variflow', 'variflow_cp_asset_write_failed'), $this->relative($site->assetsFile()), $e->getMessage());
        }

        return $this->publish($site, $previous);
    }

    /** Removes an asset added on the page, or undoes a replacement, then builds. Null when done. */
    public function remove(SiteConfig $site, string $name): ?string
    {
        if (! $this->writable()) {
            return Craft::t('variflow', 'variflow_cp_assets_review_only');
        }
        try {
            $previous = $this->library()->remove($site, $name);
        } catch (AssetRefused $e) {
            return $e->getMessage();
        } catch (\RuntimeException $e) {
            return sprintf(Craft::t('variflow', 'variflow_cp_asset_write_failed'), $this->relative($site->assetsFile()), $e->getMessage());
        }

        return $this->publish($site, $previous);
    }

    /** The build the last save or remove ran. */
    public function built(): ?BuildResult
    {
        return $this->built;
    }

    /** One line on that build, for the success notice (EE's builtNote()). */
    public function builtNote(): string
    {
        $r = $this->built;
        if ($r === null) {
            return '';
        }

        return match ($r->status) {
            BuildResult::PUBLISHED => sprintf(Craft::t('variflow', 'variflow_cp_asset_live'), (int) $r->build?->id),
            BuildResult::UNCHANGED => Craft::t('variflow', 'variflow_cp_asset_unchanged'),
            BuildResult::FAILED => Craft::t('variflow', 'variflow_cp_asset_build_failed_file'),
            default => sprintf(Craft::t('variflow', 'variflow_cp_asset_not_built'), implode(' ', $r->messages)),
        };
    }

    /** $name, or $name-2, -3… when it's taken. */
    public function freeName(SiteConfig $site, string $name): string
    {
        $taken = array_column($this->library()->overview($site)['rows'], 'name');
        $candidate = $name;
        for ($i = 2; in_array($candidate, $taken, true); $i++) {
            $candidate = $name . '-' . $i;
        }

        return $candidate;
    }

    /** A path relative to the project root, for display. */
    public function relative(string $path): string
    {
        $root = rtrim((string) Craft::getAlias('@root'), '/');

        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    }

    /**
     * Builds right away so the change is live. When the build fails because of the assets file,
     * the file is put back (and built again) and the reason returned; a failure the token file
     * causes is reported in the notice, but the save stands, as on EE.
     */
    private function publish(SiteConfig $site, ?string $previous): ?string
    {
        $builds = Plugin::getInstance()->builds;
        $result = $builds->build($site, 'cp');
        $this->built = $result;
        if ($result->status !== BuildResult::FAILED) {
            return null;
        }
        $ours = array_values(array_filter($result->report?->errors() ?? [], fn (Issue $i) => $i->file?->value === 'assets'));
        if ($ours === []) {
            return null;
        }
        $this->library()->restore($site, $previous);
        $this->built = $builds->build($site, 'cp');

        return sprintf(Craft::t('variflow', 'variflow_cp_asset_build_refused'), implode(' ', array_map(fn (Issue $i) => $i->message, $ours)));
    }
}
