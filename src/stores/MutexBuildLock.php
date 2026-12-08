<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Platform\Build\BuildLock;
use Craft;

/**
 * One build per site at a time, through Craft's mutex. EE uses a MySQL named lock; Craft's mutex
 * is the platform's convention, works on PostgreSQL too, and is shared between servers when the
 * site configures a database or Redis mutex.
 */
final class MutexBuildLock implements BuildLock
{
    public function acquire(int $siteId): bool
    {
        return Craft::$app->getMutex()->acquire($this->name($siteId), 0);
    }

    public function release(int $siteId): void
    {
        Craft::$app->getMutex()->release($this->name($siteId));
    }

    private function name(int $siteId): string
    {
        return 'variflow-build-' . $siteId;
    }
}
