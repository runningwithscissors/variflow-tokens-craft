<?php

namespace BisonDigital\Variflow\Craft\usage;

/**
 * Who holds a nested entry. Craft 5's Matrix blocks are entries with a primary owner, which can
 * itself be nested. Usage rows keep the top-level owner (ownerId), and an element only counts as
 * content when it and every owner above it are canonical: not a draft, a revision, or deleted.
 * A nested entry that a draft or revision duplicated has that draft or revision as its owner, so
 * it's left out too.
 *
 * Pure apart from $fetch, which reads a batch of elements' owners and status.
 */
final class Owners
{
    /** How deep owners nest before we stop looking (Matrix in Matrix in …). */
    private const MAX_DEPTH = 32;

    /** @var array<int, array{owner: ?int, excluded: bool}> */
    private array $known = [];

    /**
     * @param \Closure(list<int>): array<int, array{owner: ?int, excluded: bool}> $fetch
     *        ids => their primary owner (null at the top) and whether they're a draft, a revision
     *        or deleted. An id it doesn't return no longer exists.
     */
    public function __construct(private readonly \Closure $fetch)
    {
    }

    /** Load several elements at once (a rebuild does this per batch). @param list<int> $ids */
    public function prime(array $ids): void
    {
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            $missing = array_values(array_unique(array_filter($ids, fn (int $id) => ! isset($this->known[$id]))));
            if ($missing === []) {
                return;
            }
            $rows = ($this->fetch)($missing);
            foreach ($missing as $id) {
                $this->known[$id] = $rows[$id] ?? ['owner' => null, 'excluded' => true];
            }
            $ids = array_values(array_filter(array_map(fn (int $id) => $this->known[$id]['owner'], $missing)));
        }
    }

    /** The top-level owner, or null when the element isn't nested. */
    public function root(int $id): ?int
    {
        $this->prime([$id]);
        $root = null;
        $seen = [];
        for ($owner = $this->known[$id]['owner'] ?? null; $owner !== null && ! isset($seen[$owner]); $owner = $this->known[$owner]['owner'] ?? null) {
            $seen[$owner] = true;
            $root = $owner;
            $this->prime([$owner]);
        }

        return $root;
    }

    /** Whether the element, or any owner above it, is a draft, a revision, deleted or gone. */
    public function excluded(int $id): bool
    {
        $this->prime([$id]);
        $seen = [];
        for ($at = $id; $at !== null && ! isset($seen[$at]); $at = $this->known[$at]['owner'] ?? null) {
            $seen[$at] = true;
            $this->prime([$at]);
            if ($this->known[$at]['excluded']) {
                return true;
            }
        }

        return false;
    }

    public function forget(): void
    {
        $this->known = [];
    }
}
