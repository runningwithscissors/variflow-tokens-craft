<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Validate\Issue;

/**
 * Which of a map's rules apply to a token set, and why the others don't.
 */
final class MapPlan
{
    /**
     * @param list<array{selector: string, set: array<string, string>, note: ?string, optional: bool}> $applied
     * @param list<array{selector: string, missing: list<string>, reason: string}>                     $skipped
     * @param list<Issue>                                                                              $issues
     * @param array<string, true>                                                                      $rgb tokens used with |rgb in applied rules
     */
    public function __construct(
        public readonly FrameworkMap $map,
        public readonly array $applied,
        public readonly array $skipped,
        public readonly array $issues,
        public readonly array $rgb,
    ) {
    }

    /** @return array{name: string, version: string, rules: int, applied: int, skipped: list<array{selector: string, missing: list<string>, reason: string}>} */
    public function summary(): array
    {
        return [
            'name' => $this->map->name,
            'version' => $this->map->version,
            'rules' => count($this->map->rules),
            'applied' => count($this->applied),
            'skipped' => $this->skipped,
        ];
    }

    /** "Bootstrap 5.3 (v5.3.8): 41 of 63 rules applied, 22 skipped" */
    public static function line(array $summary): string
    {
        $title = ($summary['version'] ?? '') === '' ? $summary['name'] : sprintf('%s (%s)', $summary['name'], $summary['version']);
        $skipped = count($summary['skipped'] ?? []);

        return sprintf('%s: %d of %d rule%s applied%s', $title, $summary['applied'], $summary['rules'], $summary['rules'] === 1 ? '' : 's', $skipped > 0 ? sprintf(', %d skipped', $skipped) : '');
    }
}
