<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Usage;

/**
 * Supplied by a CMS adapter so the core can see which token references content uses,
 * without the core touching a database.
 *
 * References are canonical strings, e.g. "color.action.primary" or "scheme:dark".
 */
interface UsageProvider
{
    /**
     * Use count for every reference stored in content.
     *
     * @return array<string, int> canonical reference => number of uses
     */
    public function directCounts(): array;

    /**
     * Where one reference is used, newest first.
     *
     * @return list<array<string, mixed>> adapter-defined rows (entry, field, row ids, title, …)
     */
    public function usagesOf(string $reference, int $limit = 50): array;
}
