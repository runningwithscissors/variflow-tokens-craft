<?php

namespace BisonDigital\Variflow\Platform\Changes;

/** Open items by token name: what the browser and token detail show as pending. */
final class PendingIndex
{
    /** @var array<string, RewriteItem> */
    private array $byName = [];

    /** @param list<RewriteItem> $open */
    public function __construct(array $open)
    {
        foreach ($open as $item) {
            if ($item->isOpen() && $item->kind !== RewriteItem::REMAP) {
                $this->byName[$item->fromRef] ??= $item;
            }
        }
    }

    public function of(string $name): ?RewriteItem
    {
        return $this->byName[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->byName[$name]);
    }
}
