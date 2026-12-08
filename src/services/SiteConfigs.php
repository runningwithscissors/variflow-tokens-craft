<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Craft\config\SiteSettings;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\stores\DbSettingsStore;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Site\SiteConfigResolver;
use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\models\Site;

/**
 * Each Craft site's resolved settings ($plugin->siteConfigs): config/variflow.php, then the
 * stored CP settings, then the defaults. Sites are named by handle, so the output folder for the
 * "default" site is <outputDir>/default.
 */
class SiteConfigs extends Component
{
    /** @var array<int, SiteConfig> */
    private array $cache = [];

    public function current(): SiteConfig
    {
        return $this->forSite(Craft::$app->getSites()->getCurrentSite()->id);
    }

    public function primary(): SiteConfig
    {
        return $this->forSite(Craft::$app->getSites()->getPrimarySite()->id);
    }

    /** A site by ID or handle. */
    public function forSite(int|string $site): SiteConfig
    {
        $model = $this->site($site);

        return $this->cache[$model->id] ??= (new SiteSettings(static fn (string $v) => App::parseEnv($v)))->resolve(
            Plugin::getInstance()->getSettings()->configured(),
            $model->id,
            $model->handle,
            $this->baseUrl($model),
            (string) Craft::getAlias('@root'),
            (string) Craft::getAlias('@webroot'),
            Craft::$app->getConfig()->getGeneral()->devMode,
            (new DbSettingsStore())->cpSettings($model->id, SiteConfigResolver::CP_SETTINGS),
        );
    }

    /** @return array<int, string> site ID => handle, primary site first */
    public function sites(): array
    {
        $out = [];
        $primary = Craft::$app->getSites()->getPrimarySite();
        $out[$primary->id] = $primary->handle;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $out[$site->id] ??= $site->handle;
        }

        return $out;
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    private function site(int|string $site): Site
    {
        $sites = Craft::$app->getSites();
        $model = is_int($site) || ctype_digit($site) ? $sites->getSiteById((int) $site) : $sites->getSiteByHandle($site);
        if ($model === null) {
            throw new \InvalidArgumentException(sprintf('There is no site "%s". Sites: %s.', $site, implode(', ', $this->sites())));
        }

        return $model;
    }

    /** The site's base URL, which Craft may leave empty or relative ("/") for the primary site. */
    private function baseUrl(Site $site): string
    {
        $url = (string) $site->getBaseUrl();
        if ($url === '' || str_starts_with($url, '/')) {
            $primary = (string) App::parseEnv('$PRIMARY_SITE_URL');
            if ($primary !== '' && ! str_starts_with($primary, '$')) {
                return rtrim($primary, '/') . '/' . ltrim($url, '/');
            }
        }

        return $url;
    }
}
