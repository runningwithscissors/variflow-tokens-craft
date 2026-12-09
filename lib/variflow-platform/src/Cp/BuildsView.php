<?php

namespace BisonDigital\Variflow\Platform\Cp;

use BisonDigital\Variflow\Platform\Build\BuildRecord;
use BisonDigital\Variflow\Platform\Field\ManifestView;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * Builds (artboard 4, canvas note c1) from variflow_builds rows: the failure banner (consequence,
 * cause, fix), the diff of a build against the one before it, the live build card and history.
 *
 * Builds store their report and diff as JSON; values for removed and added tokens come from the
 * manifests of the builds on each side, while their files are kept.
 */
final class BuildsView
{
    /** @var array<int, ManifestView|null> */
    private array $manifests = [];

    /** @param list<BuildRecord> $history newest first */
    public function __construct(
        private readonly array $history,
        private readonly FileStore $files,
        private readonly SiteConfig $site,
    ) {
    }

    public function live(): ?BuildRecord
    {
        foreach ($this->history as $build) {
            if ($build->status === BuildRecord::LIVE) {
                return $build;
            }
        }

        return null;
    }

    public function find(int $id): ?BuildRecord
    {
        foreach ($this->history as $build) {
            if ($build->id === $id) {
                return $build;
            }
        }

        return null;
    }

    /** The newest build when it failed after the live one: what the banner reports. */
    public function unpublished(): ?BuildRecord
    {
        $newest = $this->history[0] ?? null;
        $live = $this->live();

        return $newest !== null && $newest->status === BuildRecord::FAILED && ($live === null || $newest->id > $live->id) ? $newest : null;
    }

    /**
     * The failure banner for a failed build: grouped errors, removed-in-use tokens, and the text
     * the CLI would print.
     *
     * @return array<string, mixed>
     */
    public function failure(BuildRecord $build): array
    {
        $report = self::json($build->reportJson);
        $diff = self::json($build->diffJson);
        $groups = [];
        foreach ($report['issues'] ?? [] as $issue) {
            if (($issue['severity'] ?? '') !== 'error') {
                continue;
            }
            $groups[(string) $issue['code']][] = [
                'message' => (string) ($issue['message'] ?? ''),
                'token' => $issue['token'] ?? null,
                'file' => $issue['file'] ?? null,
                'line' => $issue['line'] ?? null,
            ];
        }
        $blocking = [];
        $base = $this->manifestBefore($build);
        foreach ($diff['blocking'] ?? [] as $b) {
            $ref = (string) $b['reference'];
            $blocking[] = ['reference' => $ref, 'count' => (int) $b['count'], 'label' => $base?->token($ref)['label'] ?? null];
        }

        return [
            'build' => $build,
            'live' => $this->live(),
            'errors' => (int) ($report['summary']['errors'] ?? count($groups)),
            'groups' => $groups,
            'blocking' => $blocking,
            'cli' => $this->cliText($build, $groups, $blocking),
        ];
    }

    /**
     * A build's diff against the build that was live before it, in display sections.
     *
     * @return array<string, mixed>|null null when the build has no stored diff (a first build)
     */
    public function diff(BuildRecord $build): ?array
    {
        $diff = self::json($build->diffJson);
        if ($diff === []) {
            return null;
        }
        $before = $this->previous($build);
        $old = $before === null ? null : $this->manifest($before);
        $new = $this->manifest($build);
        $type = fn (string $name) => (string) ($new?->token($name)['type'] ?? $old?->token($name)['type'] ?? '');
        $blocking = [];
        foreach ($diff['blocking'] ?? [] as $b) {
            $blocking[(string) $b['reference']] = (int) $b['count'];
        }

        $sections = ['removed' => [], 'changed' => [], 'renamed' => [], 'deprecated' => [], 'added' => [], 'schemes' => [], 'variants' => []];
        foreach ($diff['entries'] ?? [] as $e) {
            $name = (string) $e['name'];
            $impact = is_array($e['impact'] ?? null) ? $e['impact'] : [];
            $refs = $impact['totalRefs'] ?? null;
            switch ($e['kind']) {
                case 'removed':
                    $token = $old?->token($name);
                    $sections['removed'][] = [
                        'name' => $name,
                        'label' => $token['label'] ?? null,
                        'value' => $token === null ? null : Preview::text($token['values']['root'] ?? null),
                        'preview' => $token === null ? null : Preview::of($token),
                        'refs' => $blocking[$name] ?? $refs,
                        'blocking' => isset($blocking[$name]),
                    ];
                    break;
                case 'changed':
                case 'aliasTarget':
                    $values = $e['details']['values']['base'] ?? null;
                    $target = $e['details']['target'] ?? null;
                    $t = ['type' => $type($name), 'name' => $name];
                    $sections['changed'][] = [
                        'name' => $name,
                        'from' => $target !== null ? (string) $target['before'] : Preview::text($values['before'] ?? null),
                        'to' => $target !== null ? (string) $target['after'] : Preview::text($values['after'] ?? null),
                        'fromPreview' => $values === null ? null : Preview::of($t, $values['before'] ?? null),
                        'toPreview' => $values === null ? null : Preview::of($t, $values['after'] ?? null),
                        'schemesOnly' => $values === null && $target === null,
                        'impact' => self::impact($impact),
                    ];
                    break;
                case 'renamed':
                    $sections['renamed'][] = ['name' => $name, 'to' => (string) $e['to'], 'refs' => $refs];
                    break;
                case 'deprecated':
                case 'undeprecated':
                    $message = $e['details']['message'] ?? null;
                    $sections['deprecated'][] = [
                        'name' => $name,
                        'undeprecated' => $e['kind'] === 'undeprecated',
                        'message' => is_string($message) ? $message : null,
                        'replacement' => $new?->replacementFor($name),
                        'refs' => $refs,
                    ];
                    break;
                case 'added':
                    $token = $new?->token($name);
                    $sections['added'][] = [
                        'name' => $name,
                        'value' => $token === null ? null : Preview::text($token['values']['root'] ?? null),
                        'preview' => $token === null ? null : Preview::of($token),
                    ];
                    break;
                case 'variantAdded':
                case 'variantRemoved':
                    $sections['variants'][] = [
                        'kind' => (string) $e['kind'],
                        'name' => $name,
                        'refs' => $blocking[$name] ?? $refs,
                        'blocking' => isset($blocking[$name]),
                    ];
                    break;
                default: // schemeAdded, schemeRemoved, schemeChanged
                    $sections['schemes'][] = ['kind' => (string) $e['kind'], 'name' => $name, 'details' => $e['details'] ?? []];
            }
        }

        $summary = $diff['summary'] ?? [];

        return [
            'build' => $build,
            'against' => $before,
            'summary' => [
                'removed' => (int) ($summary['removed'] ?? 0),
                'blocking' => (int) ($summary['blocking'] ?? 0),
                'changed' => (int) ($summary['changed'] ?? 0) + (int) ($summary['aliasTarget'] ?? 0),
                'renamed' => (int) ($summary['renamed'] ?? 0),
                'deprecated' => (int) ($summary['deprecated'] ?? 0),
                'added' => (int) ($summary['added'] ?? 0),
                'schemes' => (int) ($summary['schemeAdded'] ?? 0) + (int) ($summary['schemeRemoved'] ?? 0) + (int) ($summary['schemeChanged'] ?? 0),
                'variants' => (int) ($summary['variantAdded'] ?? 0) + (int) ($summary['variantRemoved'] ?? 0),
            ],
            'usageKnown' => (bool) ($diff['usageKnown'] ?? false),
            'probableRenames' => $diff['probableRenames'] ?? [],
            'sections' => $sections,
        ];
    }

    /** @return array<string, mixed>|null the live build's card */
    public function liveCard(): ?array
    {
        $live = $this->live();
        if ($live === null) {
            return null;
        }
        $manifest = $this->manifest($live);
        $stat = $live->cssFile === null ? null : $this->files->stat($this->site->path($live->cssFile));
        $report = self::json($live->reportJson);

        return [
            'build' => $live,
            'fileHash' => $live->shortFileHash(),
            'label' => $live->label(),
            'cssFile' => $live->cssFile,
            'cssBytes' => $stat['size'] ?? null,
            'tokens' => $manifest === null ? null : count($manifest->tokens()),
            'schemes' => $manifest === null ? null : count($manifest->schemes()),
            'warnings' => (int) ($report['summary']['warnings'] ?? 0),
        ];
    }

    /**
     * A build's grid and layout presets (1.3.0) for the build page, with each preset's span
     * diagram rows: null when the build's token file has no grid, or its manifest is gone.
     *
     * @return array{columns: int, minSpan: int, presetsDefault: bool, breakpoints: array<string, string>, layoutFile: ?string, presets: list<array<string, mixed>>}|null
     */
    public function layout(BuildRecord $build): ?array
    {
        $grid = $build->status === BuildRecord::FAILED ? null : $this->manifest($build)?->grid();
        if ($grid === null) {
            return null;
        }
        $breakpoints = [];
        foreach ((array) ($grid['breakpoints'] ?? []) as $name => $b) {
            $breakpoints[(string) $name] = (string) ($b['value'] ?? '');
        }
        $presets = [];
        foreach ((array) ($grid['presets'] ?? []) as $p) {
            $presets[] = [
                'name' => (string) $p['name'],
                'label' => (string) $p['label'],
                'spans' => array_map('intval', (array) $p['spans']),
                'tablet' => is_array($p['tablet'] ?? null) ? array_map('intval', $p['tablet']) : null,
                'stackBelow' => (string) $p['stackBelow'],
                'stackWidth' => $breakpoints[(string) $p['stackBelow']] ?? '',
                'minSlot' => (int) $p['minSlot'],
            ];
        }

        return [
            'columns' => (int) $grid['columns'],
            'minSpan' => (int) ($grid['minSpan'] ?? 1),
            'presetsDefault' => (bool) ($grid['presetsDefault'] ?? false),
            'breakpoints' => $breakpoints,
            'layoutFile' => $build->layoutFile(),
            'presets' => $presets,
        ];
    }

    /**
     * A build's motion presets (1.5.0) for the build page's Motion presets panel: each preset with
     * what it does in words, its preview (resolved timings and states for the sample card) and its
     * warnings from the build report; the reduced-motion mode, the stagger and the stylesheet.
     * Null when the build has no motion presets, failed, or its manifest is gone.
     *
     * @return array{reducedMotion: string, reduced: list<string>, stagger: array<string, mixed>, motionFile: ?string, warnings: list<array<string, mixed>>, presets: list<array<string, mixed>>}|null
     */
    public function motion(BuildRecord $build): ?array
    {
        $manifest = $build->status === BuildRecord::FAILED ? null : $this->manifest($build);
        $motion = $manifest?->motion();
        if ($motion === null || ($motion['presets'] ?? []) === []) {
            return null;
        }
        $report = is_string($build->reportJson) ? json_decode($build->reportJson, true) : null;
        $warnings = [];
        foreach (is_array($report['issues'] ?? null) ? $report['issues'] : [] as $issue) {
            if (str_starts_with((string) ($issue['code'] ?? ''), 'motion_')) {
                $warnings[] = ['code' => (string) $issue['code'], 'message' => (string) $issue['message'], 'preset' => is_string($issue['params']['preset'] ?? null) ? $issue['params']['preset'] : null, 'line' => $issue['line'] ?? null];
            }
        }
        $presets = [];
        foreach ($motion['presets'] as $p) {
            $presets[] = [
                'name' => (string) $p['name'],
                'ref' => (string) $p['ref'],
                'kind' => (string) $p['kind'],
                'attribute' => (string) $p['attribute'],
                'label' => (string) $p['label'],
                'description' => is_string($p['description'] ?? null) ? $p['description'] : null,
                'summary' => self::motionSummary($p),
                'preview' => \BisonDigital\Variflow\Platform\Field\ChoiceSet::motionPreview($p),
                'curve' => Curve::of($p['preview']['easing'] ?? null),
                'card' => self::motionCard(\BisonDigital\Variflow\Platform\Field\ChoiceSet::motionPreview($p)),
                'warnings' => array_values(array_filter($warnings, fn ($w) => $w['preset'] === $p['name'])),
            ];
        }

        return [
            'reducedMotion' => (string) ($motion['reducedMotion'] ?? 'soften'),
            'reduced' => array_values(array_map('strval', (array) ($motion['reduced'] ?? []))),
            'stagger' => is_array($motion['stagger'] ?? null) ? $motion['stagger'] : [],
            'motionFile' => $build->motionFile(),
            'warnings' => array_values(array_filter($warnings, fn ($w) => $w['preset'] === null)),
            'presets' => $presets,
        ];
    }

    /**
     * The sample card's custom properties (as the picker's motion cards read them, see
     * components/src/vf-motion-cards.js) and which properties its hover and press states set.
     * Values are the build's, resolved; anything that could leave a style attribute is dropped.
     *
     * @param array<string, mixed> $preview ChoiceSet::motionPreview()
     * @return array{style: string, hover: string, press: string}
     */
    public static function motionCard(array $preview): array
    {
        $safe = fn (mixed $v) => is_string($v) && $v !== '' && strlen($v) <= 400 && preg_match('/^[#\w\s.,%()+*\/-]+$/', $v) === 1 ? $v : null;
        $vars = ['--mo-d' => $safe($preview['duration'] ?? null), '--mo-dl' => $safe($preview['delay'] ?? null), '--mo-e' => $safe($preview['easing'] ?? null)];
        $from = is_array($preview['from'] ?? null) ? $preview['from'] : [];
        $vars += ['--mo-o' => $safe($from['opacity'] ?? null), '--mo-t' => $safe($from['translate'] ?? null), '--mo-s' => $safe($from['scale'] ?? null)];
        $sets = [];
        foreach (['hover' => 'h', 'press' => 'p'] as $state => $key) {
            $s = is_array($preview[$state] ?? null) ? $preview[$state] : [];
            $set = ['translate' => $safe($s['translate'] ?? null), 'scale' => $safe($s['scale'] ?? null), 'sh' => $safe($s['box-shadow'] ?? null), 'bg' => $safe($s['background-color'] ?? null), 'c' => $safe($s['color'] ?? null)];
            $sets[$state] = implode(' ', array_keys(array_filter($set, fn ($v) => $v !== null)));
            foreach (['translate' => 't', 'scale' => 's', 'sh' => 'sh', 'bg' => 'bg', 'c' => 'c'] as $name => $suffix) {
                $vars['--mo-' . $key . '-' . $suffix] = $set[$name];
            }
        }
        $style = implode(';', array_map(fn ($k, $v) => $k . ':' . $v, array_keys(array_filter($vars, fn ($v) => $v !== null)), array_filter($vars, fn ($v) => $v !== null)));

        return ['style' => $style, 'hover' => $sets['hover'], 'press' => $sets['press']];
    }

    /**
     * What a preset does, in words: "Fade · rise 16px · 400ms · motion.easing.enter".
     *
     * @param array<string, mixed> $p
     */
    public static function motionSummary(array $p): string
    {
        $preview = is_array($p['preview'] ?? null) ? $p['preview'] : [];
        $parts = [];
        if ($p['kind'] === 'entrance') {
            if ($p['fade'] ?? false) {
                $parts[] = 'Fade';
            }
            if (is_array($p['move'] ?? null)) {
                $distance = preg_replace('/^-|^0 |^calc\(-1 \* |\)$| 0$/', '', (string) ($preview['translate'] ?? ''));
                $parts[] = match ($p['move']['from']) {
                    'below' => 'rise',
                    'above' => 'drop',
                    'start' => 'slide from the start',
                    default => 'slide from the end',
                } . ($distance === '' ? '' : ' ' . trim((string) $distance));
            }
            if (($p['scale'] ?? null) !== null) {
                $parts[] = 'scale from ' . $preview['scale'];
            }
            $parts[0] = ucfirst($parts[0] ?? '');
        } else {
            foreach (['hover' => 'Hover and focus', 'press' => 'Press'] as $state => $label) {
                if (! is_array($preview[$state] ?? null)) {
                    continue;
                }
                $bits = [];
                foreach ($preview[$state] as $property => $value) {
                    $bits[] = match ($property) {
                        'translate' => 'move ' . $value,
                        'scale' => 'scale ' . $value,
                        'box-shadow' => 'shadow',
                        'background-color' => 'background',
                        default => 'colour',
                    };
                }
                $parts[] = $label . ': ' . implode(', ', $bits);
            }
        }
        $parts[] = (string) ($preview['duration'] ?? '') . (($p['spring'] ?? null) !== null ? ' (spring)' : '');
        if (($preview['delay'] ?? '0ms') !== '0ms') {
            $parts[] = 'after ' . $preview['delay'];
        }
        $parts[] = (string) $p['easing'];

        return implode(' · ', array_filter($parts, fn ($s) => $s !== ''));
    }

    /**
     * A build's component variants (1.3.0) for the build page: each group's variants with their
     * reference, how many tokens each overrides, and contrast failures in that variant. [] when
     * the build has none, failed, or its manifest is gone.
     *
     * @return list<array{group: string, key: string, label: string, tokens: int, variants: list<array<string, mixed>>}>
     */
    public function variants(BuildRecord $build): array
    {
        $manifest = $build->status === BuildRecord::FAILED ? null : $this->manifest($build);
        if ($manifest === null) {
            return [];
        }
        $fails = [];
        $checked = [];
        foreach ($manifest->contrast() as $result) {
            foreach (explode(' ', (string) ($result['variant'] ?? '')) as $ref) {
                if ($ref === '') {
                    continue;
                }
                $checked[$ref] = ($checked[$ref] ?? 0) + 1;
                if (($result['pass'] ?? true) === false) {
                    $fails[$ref] = ($fails[$ref] ?? 0) + 1;
                }
            }
        }
        $out = [];
        foreach ($manifest->variantGroups() as $path => $group) {
            $variants = [];
            foreach ($group['variants'] as $v) {
                $variants[] = [
                    'name' => (string) $v['name'],
                    'ref' => (string) $v['ref'],
                    'label' => (string) $v['label'],
                    'description' => is_string($v['description'] ?? null) ? $v['description'] : null,
                    'default' => (bool) $v['default'],
                    'overrides' => count((array) $v['overrides']),
                    'checked' => $checked[(string) $v['ref']] ?? 0,
                    'fails' => $fails[(string) $v['ref']] ?? 0,
                ];
            }
            $out[] = ['group' => (string) $path, 'key' => (string) $group['key'], 'label' => (string) $group['label'], 'tokens' => count((array) $group['tokens']), 'variants' => $variants];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function historyRows(): array
    {
        return array_map(fn (BuildRecord $b) => [
            'build' => $b,
            'fileHash' => $b->shortFileHash(),
            // "Build #774 · file 02d5d59 · CSS tokens.2f76b50.css", as the CLI names it.
            'label' => $b->label(),
            'hashes' => $b->hashes(),
            'summary' => $this->summary($b),
            'canRollback' => $b->status === BuildRecord::SUPERSEDED && $b->hasFiles(),
        ], $this->history);
    }

    /** One line per build: the first error, or the diff in short. */
    public function summary(BuildRecord $build): string
    {
        if ($build->status === BuildRecord::FAILED) {
            $diff = self::json($build->diffJson);
            $blocking = $diff['blocking'] ?? [];
            if ($blocking !== []) {
                // "button:outline" (a variant) and "scheme:dark" aren't tokens.
                $tokens = array_filter($blocking, fn ($b) => ! str_contains((string) ($b['reference'] ?? ''), ':'));
                $what = count($tokens) === count($blocking) ? 'token' : ($tokens === [] && ! array_filter($blocking, fn ($b) => preg_match('/^(scheme|motion):/', (string) ($b['reference'] ?? '')) === 1) ? 'variant' : 'reference');

                return sprintf('%d removed %s%s in use', count($blocking), $what, count($blocking) === 1 ? '' : 's');
            }
            foreach (self::json($build->reportJson)['issues'] ?? [] as $issue) {
                if (($issue['severity'] ?? '') === 'error') {
                    return (string) $issue['message'];
                }
            }

            return 'Failed';
        }
        $diff = self::json($build->diffJson);
        if ($diff === []) {
            return 'First build';
        }
        $s = $diff['summary'] ?? [];
        $parts = [];
        foreach (['added' => '+%d token%s', 'removed' => '−%d token%s', 'changed' => '%d changed', 'renamed' => '%d renamed', 'deprecated' => '%d deprecated', 'schemeAdded' => '+%d scheme%s', 'schemeRemoved' => '−%d scheme%s', 'schemeChanged' => '%d scheme%s changed', 'variantAdded' => '+%d variant%s', 'variantRemoved' => '−%d variant%s'] as $key => $format) {
            $n = (int) ($s[$key] ?? 0) + ($key === 'changed' ? (int) ($s['aliasTarget'] ?? 0) : 0);
            if ($n > 0) {
                $parts[] = sprintf($format, $n, $n === 1 ? '' : 's');
            }
        }

        return $parts === [] ? 'No token changes' : implode(', ', $parts);
    }

    /** "4 dependent tokens · 214 refs" */
    public static function impact(array $impact): string
    {
        $parts = [];
        $deps = (int) ($impact['dependentTokens'] ?? 0);
        if ($deps > 0) {
            $parts[] = sprintf('%d dependent token%s', $deps, $deps === 1 ? '' : 's');
        }
        if (($impact['totalRefs'] ?? null) !== null) {
            $n = (int) $impact['totalRefs'];
            $parts[] = sprintf('%d ref%s', $n, $n === 1 ? '' : 's');
        }

        return implode(' · ', $parts);
    }

    /** The build that was live just before $build: what its diff compared against. */
    public function previous(BuildRecord $build): ?BuildRecord
    {
        foreach ($this->history as $candidate) {
            if ($candidate->id < $build->id && $candidate->status !== BuildRecord::FAILED) {
                return $candidate;
            }
        }

        return null;
    }

    private function manifestBefore(BuildRecord $build): ?ManifestView
    {
        $before = $this->previous($build);

        return $before === null ? null : $this->manifest($before);
    }

    private function manifest(BuildRecord $build): ?ManifestView
    {
        $id = (int) $build->id;
        if (! array_key_exists($id, $this->manifests)) {
            $json = $build->manifestFile === null ? null : $this->files->read($this->site->path($build->manifestFile));
            $data = $json === null ? null : json_decode($json, true);
            $this->manifests[$id] = is_array($data) ? new ManifestView($data) : null;
        }

        return $this->manifests[$id];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $groups
     * @param list<array<string, mixed>>                 $blocking
     */
    private function cliText(BuildRecord $build, array $groups, array $blocking): string
    {
        $lines = [sprintf('[%s] Build #%d failed validation; nothing was published.', $this->site->shortName, $build->id)];
        foreach ($groups as $code => $issues) {
            $lines[] = sprintf('  Error · %s (%d)', $code, count($issues));
            foreach ($issues as $issue) {
                $where = $issue['line'] !== null ? sprintf(' (%s:%d)', $issue['file'] ?? 'site', $issue['line']) : '';
                $lines[] = '    ' . $issue['message'] . $where;
            }
        }
        foreach ($blocking as $b) {
            $lines[] = sprintf('    Blocking: %s is removed but used %d time%s', $b['reference'], $b['count'], $b['count'] === 1 ? '' : 's');
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private static function json(?string $json): array
    {
        $data = $json === null ? null : json_decode($json, true);

        return is_array($data) ? $data : [];
    }
}
