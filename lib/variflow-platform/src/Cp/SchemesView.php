<?php

namespace BisonDigital\Variflow\Platform\Cp;

use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Resolve\DependencyGraph;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * Schemes (artboard 3): every scheme on the same sample section, coloured from its resolved
 * values (ManifestView::schemeColours, the same roles the pickers draw), with its overrides,
 * how many sections use it, and its contrast results (canvas note b3).
 */
final class SchemesView
{
    /** @param array<string, int> $directCounts reference => direct uses (scheme:<name> for schemes) */
    public function __construct(
        private readonly ManifestView $manifest,
        private readonly ?TokenSet $set,
        private readonly array $directCounts,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function cards(): array
    {
        $default = $this->manifest->defaultScheme();
        $issues = [];
        foreach ($this->manifest->contrast() as $result) {
            if (! ($result['pass'] ?? true)) {
                $issues[(string) ($result['scheme'] ?? '')][] = $result;
            }
        }

        $out = [];
        foreach ($this->manifest->schemes() as $name => $scheme) {
            $overrides = [];
            foreach ($scheme['overrides'] ?? [] as $token) {
                $value = $this->manifest->value((string) $token, $name);
                $overrides[] = [
                    'token' => (string) $token,
                    'type' => (string) ($this->manifest->token((string) $token)['type'] ?? ''),
                    'ref' => $this->overrideRef($name, (string) $token),
                    'value' => Preview::text($value),
                    'css' => Preview::css(is_string($value) ? $value : null),
                ];
            }
            $colours = array_map(fn ($v) => Preview::css($v), $this->manifest->schemeColours($name));
            $out[] = [
                'name' => $name,
                'label' => (string) ($scheme['label'] ?? ucfirst($name)),
                'description' => is_string($scheme['description'] ?? null) ? $scheme['description'] : null,
                'isDefault' => $name === $default,
                'isBase' => $overrides === [],
                'used' => $this->directCounts['scheme:' . $name] ?? 0,
                'issues' => array_map(fn (array $r) => [
                    'fg' => $r['fg'], 'bg' => $r['bg'], 'rule' => $r['rule'] ?? 'text', 'ratio' => isset($r['ratio']) ? (float) $r['ratio'] : null,
                ], $issues[$name] ?? []),
                'colours' => $colours,
                'overrides' => $overrides,
            ];
        }

        return $out;
    }

    /**
     * "Compare overrides": every token any scheme overrides, with its value in each scheme.
     *
     * @return array{schemes: list<array{name: string, label: string}>, rows: list<array<string, mixed>>}
     */
    public function compare(): array
    {
        $schemes = $this->manifest->schemes();
        $tokens = [];
        foreach ($schemes as $scheme) {
            foreach ($scheme['overrides'] ?? [] as $token) {
                $tokens[(string) $token] = true;
            }
        }
        ksort($tokens);
        $rows = [];
        foreach (array_keys($tokens) as $token) {
            $cells = [];
            foreach ($schemes as $name => $scheme) {
                $value = $this->manifest->value($token, $name);
                $cells[$name] = [
                    'overridden' => in_array($token, $scheme['overrides'] ?? [], true),
                    'value' => Preview::text($value),
                    'css' => ($this->manifest->token($token)['type'] ?? null) === 'color' ? Preview::css(is_string($value) ? $value : null) : null,
                ];
            }
            $rows[] = ['token' => $token, 'label' => $this->manifest->token($token)['label'] ?? $token, 'cells' => $cells];
        }

        return [
            'schemes' => array_map(fn ($n, $s) => ['name' => $n, 'label' => (string) ($s['label'] ?? ucfirst($n))], array_keys($schemes), $schemes),
            'rows' => $rows,
        ];
    }

    private function overrideRef(string $scheme, string $token): ?string
    {
        $override = $this->set?->scheme($scheme)?->override($token);
        if ($override === null) {
            return null;
        }
        $aliases = DependencyGraph::aliasesIn($override->raw);

        return $aliases !== [] ? $aliases[0] : (is_scalar($override->raw) ? (string) $override->raw : null);
    }
}
