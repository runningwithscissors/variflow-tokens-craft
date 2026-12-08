<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * The modal's Impact box (artboard 5): what a rename or deprecation of a token touches.
 *
 * Counts are of values stored as exactly this name, the values a rewrite would change. Content
 * stored under an older name that a rename points here keeps resolving and isn't counted.
 */
final class ImpactReport
{
    public function __construct(private readonly ManifestView $manifest)
    {
    }

    /**
     * @param list<array<string, mixed>> $rows        UsageQuery rows for [$name]
     * @param array<int, string>         $unversioned group ID => title among the rows' groups whose entries keep no revisions (EE: channels, Craft: sections)
     * @return array<string, mixed>
     */
    public function of(string $name, array $rows, array $unversioned = []): array
    {
        $entries = [];
        $fields = [];
        $groups = [];
        $byField = [];
        foreach ($rows as $r) {
            $entries[(int) $r['entryId']] = true;
            $fields[(int) $r['fieldId']] = true;
            $groups[(int) $r['groupId']] = true;
            $label = (string) $r['field'];
            $byField[$label] = ($byField[$label] ?? 0) + 1;
        }
        arsort($byField);

        $aliasedBy = [];
        foreach ($this->manifest->tokens() as $token) {
            if (($token['aliasOf'] ?? null) === $name) {
                $aliasedBy[] = (string) $token['name'];
            }
        }

        return [
            'name' => $name,
            'refs' => count($rows),
            'entries' => count($entries),
            'entryIds' => array_keys($entries),
            'fields' => count($fields),
            'groups' => count($groups),
            'topFields' => array_slice($byField, 0, 3, true),
            'aliasedBy' => $aliasedBy,
            'unversioned' => $unversioned,
        ];
    }

    /**
     * The picker settings a rewrite of $name will change (explicit lists and defaults naming it),
     * and, once the new name is known, the filter-only pickers that would stop offering it.
     *
     * @param list<PickerSetting> $pickers
     * @return array{counts: array{field: int, grid: int, bloqs: int}, total: int, warnings: list<string>}
     */
    public function pickers(array $pickers, string $name, ?string $to = null): array
    {
        if ($to === null || $to === '' || $to === $name) {
            $counts = PickerSetting::counts(array_values(array_filter($pickers, fn (PickerSetting $p) => $p->mentions($name))));

            return ['counts' => $counts, 'total' => array_sum($counts), 'warnings' => []];
        }
        $plan = PickerSetting::plan($pickers, $name, $to, $this->manifest);
        $counts = PickerSetting::counts(array_column($plan['changes'], 0));

        return ['counts' => $counts, 'total' => array_sum($counts), 'warnings' => $plan['warnings']];
    }

    /**
     * Active tokens of the same type, for the Deprecate tab's replacement picker.
     *
     * @return list<array{name: string, label: string}>
     */
    public function replacements(string $name): array
    {
        $type = $this->manifest->token($name)['type'] ?? null;
        $out = [];
        foreach ($this->manifest->tokens() as $token) {
            if ($token['name'] !== $name && $token['type'] === $type && ! ($token['deprecated'] ?? false)) {
                $out[] = ['name' => (string) $token['name'], 'label' => (string) ($token['label'] ?? $token['name'])];
            }
        }

        return $out;
    }
}
