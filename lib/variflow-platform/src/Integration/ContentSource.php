<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * Somewhere token references are stored that Variflow should look after: another add-on's own
 * table or JSON document. Register one through the `variflow_content_sources` extension hook
 * (Registrar::add()). Variflow then covers it like a Tokens field:
 *
 * - usage tracking: `variflow:usage:rebuild` reads cells(); after an entry saves Variflow re-reads
 *   cellsFor() for that entry; Integration::recordUsage() lets you push changes as they happen;
 * - the build guard: a build can't remove a token, scheme or (1.3.0, API 3) component variant
 *   your content uses;
 * - renames with rewrite, deprecate-and-swap and remaps find() and replace() your values, and
 *   Undo puts them back through replace(). A remap can also replace a removed variant reference
 *   ("button:ghost" → "button:outline"), so handle those strings like any other value.
 *
 * Variflow never reads or writes your storage itself. Public API (1.2.0), stable until 2.0.
 *
 * Rules (the contract tests in Variflow's ee/tests/Integration check each one):
 * - Every cell you yield has `key->source === name()` and the site asked for (and the entry, for
 *   cellsFor()). Cells that don't are ignored.
 * - Item IDs are stable: the same location has the same CellKey on every read.
 * - find() returns exactly the cells whose value, ignoring surrounding whitespace, is $reference,
 *   read from your storage (not from Variflow's usage index).
 * - replace() writes $to only where the value is still $from (ignoring surrounding whitespace)
 *   and returns whether it wrote. A null or empty $to means "nothing stored" (store it however
 *   your format stores an empty value). Return false for keys of other sources, locations that
 *   no longer exist, or values you won't change; the rewrite then reports them as skipped.
 * - Nothing you throw breaks Variflow: it's caught, logged and shown by variflow:doctor, and the
 *   call counts as returning nothing (or false). Don't rely on that; return cleanly.
 */
interface ContentSource
{
    /**
     * Your source's name, stored with each usage row: lower case letters, digits and _, starting
     * with a letter, up to 32 characters (usually your add-on's short name). "channel" and
     * "bloqs" are Variflow's own.
     */
    public function name(): string;

    /** Whether your storage is there to read (your add-on installed, its tables present). */
    public function available(): bool;

    /**
     * Every stored value on a site, including empty ones.
     *
     * @return iterable<SourceCell>
     */
    public function cells(int $siteId): iterable;

    /**
     * The stored values of one channel entry (none, if your content isn't entry content).
     *
     * @return iterable<SourceCell>
     */
    public function cellsFor(int $siteId, int $entryId): iterable;

    /**
     * Every cell whose value is exactly $reference, ignoring surrounding whitespace.
     *
     * @return iterable<SourceCell>
     */
    public function find(int $siteId, string $reference): iterable;

    /** Write $to where the value at $key is still $from. Whether it wrote. */
    public function replace(CellKey $key, string $from, ?string $to): bool;
}
