<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Craft\events\RegisterContentSourcesEvent;
use BisonDigital\Variflow\Craft\sources\EntriesSource;
use BisonDigital\Variflow\Platform\Integration\Registrar;
use BisonDigital\Variflow\Craft\stores\DbUsageStore;
use BisonDigital\Variflow\Craft\stores\UsageIndex;
use BisonDigital\Variflow\Craft\usage\Owners;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Sources\SourceRegistry;
use BisonDigital\Variflow\Platform\Support\SystemClock;
use BisonDigital\Variflow\Platform\Usage\UsageScanner;
use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\ElementHelper;

/**
 * Usage ($plugin->usage): the index of every stored token reference, kept current as elements
 * save, delete and restore, and rebuilt from content by variflow/usage-rebuild.
 *
 * Only canonical content counts. Drafts, provisional drafts and revisions aren't indexed;
 * applying a draft saves the canonical element, which re-indexes it.
 */
class Usage extends Component
{
    /**
     * Register another plugin's content source (RegisterContentSourcesEvent): Craft's
     * variflow_content_sources hook. Fired once per request, when the registry is first built.
     */
    public const EVENT_REGISTER_CONTENT_SOURCES = 'registerContentSources';

    private ?Owners $owners = null;

    private ?EntriesSource $entries = null;

    private ?SourceRegistry $sources = null;

    private ?DbUsageStore $store = null;

    /** What the build guard checks a site's token file against. */
    public function index(SiteConfig $site): UsageIndex
    {
        return new UsageIndex($site->siteId, $this->sources());
    }

    /**
     * Re-read one element's Variflow values on one site (or every site it's on) and replace its
     * rows. A draft, revision or deleted element (or one nested in them) gets no rows.
     */
    public function indexElement(int $elementId, ?int $siteId = null): void
    {
        $this->owners()->forget();
        $siteIds = $siteId !== null ? [$siteId] : array_map('intval', (new Query())->select(['siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $elementId])->column());
        $now = (new SystemClock())->now();
        foreach ($siteIds as $id) {
            $rows = [];
            foreach ($this->entries()->cellsFor($id, $elementId) as $cell) {
                if ($cell->value !== '') {
                    $rows[] = $this->sources()->row($cell, $cell->value);
                }
            }
            $this->store()->replaceEntrySource($id, $elementId, EntriesSource::NAME, $rows, $now);
            // Other plugins' sources: re-read what this element holds in their storage.
            $this->sources()->syncEntry($id, $elementId, $this->store(), $now);
        }
    }

    /**
     * After a save: index a canonical element; skip drafts and revisions. Resaves are indexed
     * too (one read and one replace per element and site): a resave after a field layout change
     * is exactly when rows go stale.
     */
    public function elementSaved(ElementInterface $element): void
    {
        if ($element->id === null || ElementHelper::isDraftOrRevision($element)) {
            return;
        }
        $this->indexElement((int) $element->id, (int) $element->siteId);
    }

    /** After a delete: the element's rows, and its nested entries' rows. */
    public function elementDeleted(ElementInterface $element): void
    {
        if ($element->id !== null && ! ElementHelper::isDraftOrRevision($element)) {
            $this->store()->deleteEntries([(int) $element->id]);
        }
    }

    /** After a restore: the element and its nested entries on every site. */
    public function elementRestored(ElementInterface $element): void
    {
        if ($element->id === null) {
            return;
        }
        foreach ($this->tree((int) $element->id) as $id) {
            $this->indexElement($id);
        }
    }

    /** @return array{rows: int, perField: array<int, int>, references: array<string, int>, unresolved: array<string, int>, perSource: array<string, int>} */
    public function rebuild(SiteConfig $site, bool $dryRun = false, ?callable $resolves = null): array
    {
        $this->owners()->forget();
        $scanner = new UsageScanner($this->sources(), $this->store(), new SystemClock());
        $result = $scanner->rebuild($site->siteId, $dryRun, $resolves);

        return $result + ['perSource' => $scanner->perSource()];
    }

    /** Sites that have Variflow values in content but no usage rows (doctor). @return list<int> */
    public function unindexedSites(): array
    {
        $out = [];
        foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
            $indexed = (new Query())->from(DbUsageStore::TABLE)->where(['siteId' => $siteId])->exists();
            if ($indexed) {
                continue;
            }
            foreach ($this->entries()->cells((int) $siteId) as $cell) {
                if ($cell->value !== '') {
                    $out[] = (int) $siteId;
                    break;
                }
            }
        }

        return $out;
    }

    /** Craft's entries, then the sources plugins register (EVENT_REGISTER_CONTENT_SOURCES). */
    public function sources(): SourceRegistry
    {
        if ($this->sources === null) {
            $this->sources = new SourceRegistry([$this->entries()], static fn (string $m) => Craft::warning('Variflow content sources: ' . $m, 'variflow'));
            if ($this->hasEventHandlers(self::EVENT_REGISTER_CONTENT_SOURCES)) {
                $this->sources->collect(function (Registrar $registrar): void {
                    $this->trigger(self::EVENT_REGISTER_CONTENT_SOURCES, new RegisterContentSourcesEvent(['registrar' => $registrar]));
                });
            }
        }

        return $this->sources;
    }

    public function entries(): EntriesSource
    {
        return $this->entries ??= new EntriesSource($this->owners());
    }

    public function store(): DbUsageStore
    {
        return $this->store ??= new DbUsageStore($this->owners());
    }

    public function owners(): Owners
    {
        return $this->owners ??= new Owners(EntriesSource::ownerLookup());
    }

    /** The element and every entry nested in it, at any depth. @return list<int> */
    private function tree(int $rootId): array
    {
        $all = [$rootId];
        $level = [$rootId];
        $db = Craft::$app->getDb();
        for ($depth = 0; $depth < 32 && $level !== []; $depth++) {
            $next = [];
            foreach ([Table::ENTRIES, '{{%contentblocks}}', Table::ADDRESSES] as $table) {
                if ($db->tableExists($table)) {
                    $next = array_merge($next, array_map('intval', (new Query())->select(['id'])->from($table)->where(['primaryOwnerId' => $level])->column()));
                }
            }
            $level = array_values(array_diff(array_unique($next), $all));
            $all = array_merge($all, $level);
        }

        return $all;
    }
}
