<?php

namespace BisonDigital\Variflow\Platform\Build;

/** Storage for variflow_builds. */
interface BuildStore
{
    public function live(int $siteId): ?BuildRecord;

    public function find(int $buildId): ?BuildRecord;

    /** The newest failed build, if any. */
    public function latestFailed(int $siteId): ?BuildRecord;

    /** @return list<BuildRecord> newest first */
    public function history(int $siteId, int $limit = 50): array;

    /** Insert a failed build. Returns its ID. */
    public function recordFailure(BuildRecord $record): int;

    /** In one transaction: insert $record as live and mark the current live build superseded. */
    public function publish(BuildRecord $record): int;

    /** In one transaction: mark $buildId live and the current live build superseded. */
    public function makeLive(int $siteId, int $buildId): void;

    /** Null a build's file columns once its files are deleted. */
    public function pruneFiles(int $buildId): void;
}
