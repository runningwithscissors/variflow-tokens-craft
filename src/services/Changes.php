<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Craft\changes\CraftPickerSettings;
use BisonDigital\Variflow\Craft\changes\EntriesContentWriter;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\stores\DbCellLog;
use BisonDigital\Variflow\Craft\stores\DbRewriteStore;
use BisonDigital\Variflow\Platform\Changes\ChangeService;
use BisonDigital\Variflow\Platform\Changes\PatchService;
use BisonDigital\Variflow\Platform\Changes\PendingIndex;
use BisonDigital\Variflow\Platform\Changes\RewriteItem;
use BisonDigital\Variflow\Platform\Changes\RewriteRunner;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Sources\SourcedContentWriter;
use BisonDigital\Variflow\Platform\Support\SystemClock;
use BisonDigital\Variflow\Platform\Usage\UsageWriter;
use Craft;
use craft\base\Component;

/**
 * Changes ($plugin->changes, Phase C4a): renames, deprecations and remaps, the platform's
 * ChangeService over Craft's tables and content. The token file is never written: the CP gives
 * the developer a patch to commit, and once a build with it publishes, settle() finishes the
 * change (and rewrites content where asked).
 */
class Changes extends Component
{
    private ?ChangeService $service = null;

    private ?DbRewriteStore $store = null;

    private ?CraftPickerSettings $pickers = null;

    public function service(): ChangeService
    {
        if ($this->service === null) {
            $usage = Plugin::getInstance()->usage;
            $writer = new SourcedContentWriter(new EntriesContentWriter($usage->entries()), $usage->sources());
            // Field settings aren't written (project config): no PickerSettings for the runner.
            $runner = new RewriteRunner($writer, new UsageWriter($usage->store(), new SystemClock(), $usage->sources()), RewriteRunner::BATCH, new DbCellLog());
            $this->service = new ChangeService($this->store(), $runner, new SystemClock(), ['value from other plugins', 'values from other plugins']);
        }

        return $this->service;
    }

    public function store(): DbRewriteStore
    {
        return $this->store ??= new DbRewriteStore();
    }

    public function pickers(): CraftPickerSettings
    {
        return $this->pickers ??= new CraftPickerSettings();
    }

    public function patches(): PatchService
    {
        return new PatchService(Plugin::getInstance()->builds->core(), Plugin::getInstance()->builds->files());
    }

    public function pending(SiteConfig $site): PendingIndex
    {
        try {
            return new PendingIndex($this->store()->open($site->siteId));
        } catch (\Throwable) {
            return new PendingIndex([]);
        }
    }

    /**
     * Finish what the live build makes possible (EE's PublishHook and variflow:rewrite:run). A
     * finished change whose old name is still in a field's settings says so in its note: Craft
     * doesn't rewrite field settings.
     *
     * @return list<array<string, mixed>> ChangeService::settle()'s results
     */
    public function settle(SiteConfig $site, bool $dryRun = false, ?int $buildId = null): array
    {
        $manifest = Plugin::getInstance()->builds->live($site)->manifest();
        if ($manifest === null) {
            return [];
        }
        $results = $this->service()->settle($site->siteId, new ManifestView($manifest), $dryRun, $buildId);
        if (! $dryRun) {
            foreach ($results as $result) {
                $item = $result['item'] ?? null;
                if ($item instanceof RewriteItem && $item->id !== null && $item->status === RewriteItem::DONE) {
                    $this->noteFieldSettings($item);
                }
            }
        }

        return $results;
    }

    /** Add "field settings still name X" to a finished item's note (once). */
    public function noteFieldSettings(RewriteItem $item): void
    {
        $naming = $this->pickers()->naming($item->siteId, $item->fromRef);
        if ($naming === '' || $item->kind === RewriteItem::DEPRECATE) {
            return;
        }
        $line = sprintf('Field settings that still name %s: %s. They keep working through the rename; update them in each field\'s settings.', $item->fromRef, $naming);
        if (str_contains((string) $item->note, $line)) {
            return;
        }
        $fresh = $this->store()->find((int) $item->id) ?? $item;
        $this->store()->save($fresh->with(['note' => trim((string) $fresh->note . ' ' . $line)]));
    }

    /** The CP user's ID, or 0 in the console. */
    public static function userId(): int
    {
        return (int) (Craft::$app->getUser()->getId() ?? 0);
    }
}
