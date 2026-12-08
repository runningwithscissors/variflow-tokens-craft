<?php

namespace BisonDigital\Variflow\Platform\Sources;

use BisonDigital\Variflow\Platform\Integration\CellKey;
use BisonDigital\Variflow\Platform\Integration\ContentSource;
use BisonDigital\Variflow\Platform\Integration\Registrar;
use BisonDigital\Variflow\Platform\Integration\SourceCell;
use BisonDigital\Variflow\Platform\Usage\FieldDataSource;
use BisonDigital\Variflow\Platform\Usage\Location;
use BisonDigital\Variflow\Platform\Usage\UsageStore;

/**
 * The content sources on this install: the CMS's own field storage (a NativeSource; EE's
 * `channel`), any others Variflow brings (EE: `bloqs` when Bloqs 5 is installed), and (1.2.0) any
 * another add-on registers through the CMS's hook (EE: `variflow_content_sources`). Usage
 * rebuilds, rewrites, remaps and the CP iterate these instead of assuming one storage.
 *
 * Each CMS builds it with its own sources and its own Location type ($locate: EE's
 * UsageKey::fromCell), and fires its hook into collect().
 *
 * Sources from other add-ons are wrapped in GuardedSource. A name that's invalid or taken, a
 * listener that throws, and a source that misbehaves later are each recorded in failures() and
 * logged; Doctor lists them.
 */
final class SourceRegistry implements FieldDataSource
{
    public const HOOK = 'variflow_content_sources';

    /** @var array<string, ContentSource> */
    private array $sources = [];

    /** @var list<array{name: string, reason: string}> */
    private array $failures = [];

    private bool $pruned = false;

    /** @var \Closure(CellKey): Location */
    private readonly \Closure $locate;

    /**
     * @param list<ContentSource>                      $sources Variflow's own (first of a name wins)
     * @param (\Closure(string): void)|null            $log
     * @param (\Closure(CellKey): Location)|null        $locate a cell's location, as the CMS's stores want it (default: a plain Location)
     */
    public function __construct(array $sources, private readonly ?\Closure $log = null, ?\Closure $locate = null)
    {
        foreach ($sources as $source) {
            $this->sources[$source->name()] ??= $source;
        }
        $this->locate = $locate ?? fn (CellKey $cell): Location => Location::of($cell, $this->native($cell->source));
    }

    /**
     * Fire the hook (once, when the registry is built). Each listener gets a Registrar.
     *
     * @param \Closure(Registrar): void $hook
     */
    public function collect(\Closure $hook): void
    {
        try {
            $hook(new Registrar(fn (ContentSource $source) => $this->register($source)));
        } catch (\Throwable $e) {
            $this->fail(self::HOOK, 'a listener threw: ' . $e->getMessage());
        }
    }

    /** Add another add-on's source. False (and a failure recorded) when it's skipped. */
    public function register(ContentSource $source): bool
    {
        try {
            $name = $source->name();
        } catch (\Throwable $e) {
            $this->fail(get_class($source), 'name() threw: ' . $e->getMessage());

            return false;
        }
        if (! CellKey::validName($name)) {
            $this->fail($name === '' ? get_class($source) : $name, 'isn\'t a valid source name (lower case letters, digits and _, starting with a letter, up to 32 characters)');

            return false;
        }
        if (isset($this->sources[$name])) {
            $this->fail($name, sprintf('the name is taken (by %s), so %s was skipped', $this->className($this->sources[$name]), get_class($source)));

            return false;
        }
        $this->sources[$name] = new GuardedSource($source, $name, fn (string $n, string $reason) => $this->fail($n, $reason));

        return true;
    }

    /** @return list<array{name: string, reason: string}> sources skipped, or misbehaving, this request */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * Every registered source, available or not, for Doctor.
     *
     * @return list<array{name: string, class: string, builtIn: bool, available: bool}>
     */
    public function registered(): array
    {
        $out = [];
        foreach ($this->sources as $name => $source) {
            $out[] = ['name' => $name, 'class' => $this->className($source), 'builtIn' => $source instanceof BuiltInSource, 'available' => $source->available()];
        }

        return $out;
    }

    /** @return list<ContentSource> the sources available here, the native one first */
    public function all(): array
    {
        return array_values(array_filter($this->sources, fn (ContentSource $s) => $s->available()));
    }

    /** @return list<ContentSource> available sources other than the native one */
    public function others(): array
    {
        return array_values(array_filter($this->all(), fn (ContentSource $s) => ! $s instanceof NativeSource));
    }

    /** Whether $name is the CMS's own field storage (EE: `channel`). */
    public function native(string $name): bool
    {
        return ($this->sources[$name] ?? null) instanceof NativeSource;
    }

    /** A cell's location, as this CMS's stores want it. */
    public function locate(CellKey $cell): Location
    {
        return ($this->locate)($cell);
    }

    public function get(string $name): ?ContentSource
    {
        $source = $this->sources[$name] ?? null;

        return $source !== null && $source->available() ? $source : null;
    }

    /**
     * Every source's cells, for a usage rebuild: [key, value, description, edit URL].
     *
     * @return iterable<array{0: Location, 1: string, 2: string, 3: ?string}>
     */
    public function cells(int $siteId): iterable
    {
        foreach ($this->all() as $source) {
            foreach ($source->cells($siteId) as $cell) {
                yield $this->row($cell, $cell->value);
            }
        }
    }

    /**
     * Replace one entry's usage rows for each non-native source with what its storage holds now.
     * Native rows are kept current by the field as it saves.
     */
    public function syncEntry(int $siteId, int $entryId, UsageStore $store, \DateTimeImmutable $now): void
    {
        foreach ($this->others() as $source) {
            $rows = [];
            foreach ($source->cellsFor($siteId, $entryId) as $cell) {
                $value = trim($cell->value);
                if ($value !== '') {
                    $rows[] = $this->row($cell, $value);
                }
            }
            $store->replaceEntrySource($siteId, $entryId, $source->name(), $rows, $now);
        }
    }

    /** A usage row from a cell: [key, value, description, edit URL]. @return array{0: Location, 1: string, 2: string, 3: ?string} */
    public function row(SourceCell $cell, string $value): array
    {
        return [$this->locate($cell->key), $value, $cell->description, $cell->editUrl];
    }

    /**
     * Drop usage rows whose location a source no longer has (once per request). Only Variflow's
     * own sources can tell; other add-ons call Integration::forget().
     *
     * @return array<string, int> rows removed per source
     */
    public function prune(): array
    {
        if ($this->pruned) {
            return [];
        }
        $this->pruned = true;
        $out = [];
        foreach ($this->sources as $name => $source) {
            if (! $source instanceof BuiltInSource) {
                continue;
            }
            // A source that's gone (Bloqs uninstalled) still prunes its own rows.
            try {
                $out[$name] = $source->prune();
            } catch (\Throwable) {
                $out[$name] = 0;
            }
        }

        return $out;
    }

    /**
     * Live descriptions from Variflow's own sources. Other sources' rows carry a stored one.
     *
     * @param list<Location> $keys
     * @return array<string, array<string, array{location: string, draft: bool}>> source => item ID => description
     */
    public function describe(array $keys): array
    {
        $bySource = [];
        foreach ($keys as $key) {
            if (! $key->isNative()) {
                $bySource[$key->source][] = $key;
            }
        }
        $out = [];
        foreach ($bySource as $name => $list) {
            $source = $this->get($name);
            $out[$name] = $source instanceof BuiltInSource ? $source->describe($list) : [];
        }

        return $out;
    }

    /** Whether a source is one of Variflow's own (EE: channel, bloqs). */
    public function builtIn(string $name): bool
    {
        return ($this->sources[$name] ?? null) instanceof BuiltInSource;
    }

    private function fail(string $name, string $reason): void
    {
        foreach ($this->failures as $f) {
            if ($f['name'] === $name && $f['reason'] === $reason) {
                return;
            }
        }
        $this->failures[] = ['name' => $name, 'reason' => $reason];
        if ($this->log !== null) {
            try {
                ($this->log)(sprintf('%s: %s', $name, $reason));
            } catch (\Throwable) {
            }
        }
    }

    private function className(ContentSource $source): string
    {
        return $source instanceof GuardedSource ? $source->className() : get_class($source);
    }
}
