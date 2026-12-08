<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Craft\events\BuildEvent;
use BisonDigital\Variflow\Craft\stores\DbBuildStore;
use BisonDigital\Variflow\Craft\stores\DbSettingsStore;
use BisonDigital\Variflow\Craft\stores\MutexBuildLock;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\stores\UsageIndex;
use BisonDigital\Variflow\Platform\Build\AutoBuild;
use BisonDigital\Variflow\Platform\Build\BuildRecord;
use BisonDigital\Variflow\Platform\Build\BuildResult;
use BisonDigital\Variflow\Platform\Build\BuildService;
use BisonDigital\Variflow\Platform\Build\LiveBuild;
use BisonDigital\Variflow\Platform\Build\LiveSet;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Support\LocalFileStore;
use BisonDigital\Variflow\Platform\Support\SystemClock;
use craft\base\Component;

/**
 * Builds ($plugin->builds): the platform's build pipeline over Craft's database and mutex.
 * Validate, diff against the live build, compile, write hashed files into
 * <outputDir>/<site handle>/, and publish only when there are no errors.
 */
class Builds extends Component
{
    /** After a build or rollback goes live: $event->build is the new live BuildRecord. */
    public const EVENT_AFTER_PUBLISH = 'afterPublish';

    private ?Variflow $core = null;

    private ?BuildService $service = null;

    private ?DbBuildStore $store = null;

    private ?LocalFileStore $files = null;

    /** @var array<int, LiveBuild> */
    private array $live = [];

    public function build(SiteConfig $site, string $trigger = 'cli', bool $force = false): BuildResult
    {
        $result = $this->service()->build($site, $this->usage($site), $trigger, $force);
        $this->live = [];

        return $result;
    }

    public function verify(SiteConfig $site): BuildResult
    {
        return $this->service()->verify($site, $this->usage($site));
    }

    public function rollback(SiteConfig $site, int|string $target): BuildResult
    {
        $result = $this->service()->rollback($site, $target);
        $this->live = [];

        return $result;
    }

    /** @return list<BuildRecord> newest first */
    public function history(SiteConfig $site, int $limit = 50): array
    {
        return $this->service()->history($site, $limit);
    }

    /** Rebuild when the token file changed, if auto-build is on for the site. */
    public function autoBuild(SiteConfig $site): ?BuildResult
    {
        $result = (new AutoBuild($this->service(), $this->store(), $this->files(), new DbSettingsStore()))->run($site, $this->usage($site));
        if ($result !== null) {
            $this->live = [];
        }

        return $result;
    }

    /** The site's live build, read once per request (Twig functions, the CP page). */
    public function live(SiteConfig $site): LiveBuild
    {
        return $this->live[$site->siteId] ??= new LiveBuild($this->store(), $this->files(), $site);
    }

    /** The live build with the token set it was built from (the CP's token detail and schemes). */
    public function liveSet(SiteConfig $site): LiveSet
    {
        return new LiveSet($this->core(), $this->store(), $this->files(), $site);
    }

    /** What the build guard checks content against: the site's usage index. */
    public function usage(SiteConfig $site): UsageIndex
    {
        return Plugin::getInstance()->usage->index($site);
    }

    public function store(): DbBuildStore
    {
        return $this->store ??= new DbBuildStore();
    }

    public function files(): LocalFileStore
    {
        return $this->files ??= new LocalFileStore();
    }

    public function core(): Variflow
    {
        return $this->core ??= new Variflow();
    }

    public function service(): BuildService
    {
        return $this->service ??= new BuildService(
            $this->core(),
            $this->store(),
            $this->files(),
            new MutexBuildLock(),
            new SystemClock(),
            function (BuildRecord $build): void {
                if ($this->hasEventHandlers(self::EVENT_AFTER_PUBLISH)) {
                    $this->trigger(self::EVENT_AFTER_PUBLISH, new BuildEvent(['build' => $build]));
                }
            },
        );
    }
}
