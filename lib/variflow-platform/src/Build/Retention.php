<?php

namespace BisonDigital\Variflow\Platform\Build;

/**
 * Which builds keep their files: the live build plus the newest $keep superseded builds.
 * A file shared with a kept build (an identical rebuild) is never deleted.
 */
final class Retention
{
    public function __construct(public readonly int $keep = 5)
    {
    }

    /**
     * @param list<BuildRecord> $history newest first
     * @return array{prune: list<BuildRecord>, deleteFiles: list<string>}
     */
    public function plan(array $history): array
    {
        $kept = [];
        $prune = [];
        $superseded = 0;
        foreach ($history as $build) {
            if (! $build->hasFiles()) {
                continue;
            }
            if ($build->status === BuildRecord::LIVE) {
                $kept[] = $build;
            } elseif ($build->status === BuildRecord::SUPERSEDED && $superseded < $this->keep) {
                $kept[] = $build;
                $superseded++;
            } elseif ($build->status === BuildRecord::SUPERSEDED) {
                $prune[] = $build;
            }
        }

        $keepFiles = [];
        foreach ($kept as $build) {
            foreach ($build->files() as $file) {
                $keepFiles[$file] = true;
            }
        }
        $delete = [];
        foreach ($prune as $build) {
            foreach ($build->files() as $file) {
                if (! isset($keepFiles[$file])) {
                    $delete[$file] = true;
                }
            }
        }

        return ['prune' => $prune, 'deleteFiles' => array_keys($delete)];
    }
}
