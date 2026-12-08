<?php

namespace BisonDigital\Variflow\Platform\Sources;

use BisonDigital\Variflow\Platform\Integration\CellKey;
use BisonDigital\Variflow\Platform\Integration\ContentSource;
use BisonDigital\Variflow\Platform\Integration\SourceCell;

/**
 * A source another add-on registered, held at arm's length: whatever it throws is caught and
 * reported (the call then returns nothing, or false), and cells that break the contract (another
 * source's name, another site or entry, not a SourceCell, a find() result that doesn't match) are
 * dropped and reported. A misbehaving integration never breaks a build, a rewrite or the CP.
 * Internal.
 */
final class GuardedSource implements ContentSource
{
    /** @param \Closure(string, string): void $fail (source name, what went wrong) */
    public function __construct(
        private readonly ContentSource $inner,
        private readonly string $name,
        private readonly \Closure $fail,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    /** The add-on's own class, for Doctor. */
    public function className(): string
    {
        return get_class($this->inner);
    }

    public function available(): bool
    {
        try {
            return $this->inner->available();
        } catch (\Throwable $e) {
            $this->fail('available() threw: ' . $e->getMessage());

            return false;
        }
    }

    public function cells(int $siteId): iterable
    {
        return $this->collect('cells()', fn () => $this->inner->cells($siteId), $siteId);
    }

    public function cellsFor(int $siteId, int $entryId): iterable
    {
        return $this->collect('cellsFor()', fn () => $this->inner->cellsFor($siteId, $entryId), $siteId, $entryId);
    }

    public function find(int $siteId, string $reference): iterable
    {
        $out = [];
        $wrong = 0;
        foreach ($this->collect('find()', fn () => $this->inner->find($siteId, $reference), $siteId) as $cell) {
            if (trim($cell->value) === $reference) {
                $out[] = $cell;
            } else {
                $wrong++;
            }
        }
        if ($wrong > 0) {
            $this->fail(sprintf('find() returned %d cell%s that don\'t hold "%s"; they were ignored.', $wrong, $wrong === 1 ? '' : 's', $reference));
        }

        return $out;
    }

    public function replace(CellKey $key, string $from, ?string $to): bool
    {
        if ($key->source !== $this->name) {
            return false;
        }
        try {
            return $this->inner->replace($key, $from, $to) === true;
        } catch (\Throwable $e) {
            $this->fail('replace() threw: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Read a source's cells into a list, keeping the ones that follow the contract.
     *
     * @param \Closure(): iterable<mixed> $read
     * @return list<SourceCell>
     */
    private function collect(string $what, \Closure $read, int $siteId, ?int $entryId = null): array
    {
        $out = [];
        $wrong = 0;
        try {
            foreach ($read() as $cell) {
                if (! $cell instanceof SourceCell || $cell->key->source !== $this->name || $cell->key->siteId !== $siteId
                    || ($entryId !== null && $cell->key->entryId !== $entryId)) {
                    $wrong++;
                    continue;
                }
                $out[] = $cell;
            }
        } catch (\Throwable $e) {
            $this->fail(sprintf('%s threw: %s', $what, $e->getMessage()));

            return [];
        }
        if ($wrong > 0) {
            $this->fail(sprintf('%s returned %d cell%s of another source, site or entry (or not a SourceCell); they were ignored.', $what, $wrong, $wrong === 1 ? '' : 's'));
        }

        return $out;
    }

    private function fail(string $message): void
    {
        ($this->fail)($this->name, $message);
    }
}
