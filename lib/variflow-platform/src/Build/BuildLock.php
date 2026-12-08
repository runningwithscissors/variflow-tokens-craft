<?php

namespace BisonDigital\Variflow\Platform\Build;

/** One build per site at a time. */
interface BuildLock
{
    public function acquire(int $siteId): bool;

    public function release(int $siteId): void;
}
