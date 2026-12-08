<?php

namespace BisonDigital\Variflow\Platform\Field;

/**
 * Read-only lookups over a live build's manifest (decoded JSON). The fieldtype's only source of
 * tokens: it never re-parses or recompiles the token file.
 */
final class ManifestView
{
    /** @var array<string, array<string, mixed>> */
    private array $tokens = [];
    /** @var array<string, array<string, mixed>> */
    private array $schemes = [];
    /** @var array<string, array<string, mixed>> group path => variant group (1.3.0) */
    private array $variantGroups = [];
    /** @var array<string, array<string, mixed>> name => motion preset (1.5.0), entrances then interactions */
    private array $motionPresets = [];

    /** @param array<string, mixed> $manifest */
    public function __construct(private readonly array $manifest)
    {
        foreach ($manifest['tokens'] ?? [] as $token) {
            $this->tokens[$token['name']] = $token;
        }
        foreach ($manifest['schemes'] ?? [] as $scheme) {
            $this->schemes[$scheme['name']] = $scheme;
        }
        foreach (is_array($manifest['variants'] ?? null) ? $manifest['variants'] : [] as $group) {
            $this->variantGroups[(string) $group['group']] = $group;
        }
        foreach (is_array($manifest['motion']['presets'] ?? null) ? $manifest['motion']['presets'] : [] as $preset) {
            $this->motionPresets[(string) $preset['name']] = $preset;
        }
    }

    /**
     * The motion settings (1.5.0) as the manifest has them: presets, stagger, reducedMotion and
     * the tokens with reduced-motion values. Null for builds without motion settings.
     *
     * @return array<string, mixed>|null
     */
    public function motion(): ?array
    {
        return is_array($this->manifest['motion'] ?? null) ? $this->manifest['motion'] : null;
    }

    /** Motion presets (1.5.0) by name, entrances then interactions, in file order. @return array<string, array<string, mixed>> */
    public function motionPresets(): array
    {
        return $this->motionPresets;
    }

    /** A motion preset by name ("rise") or reference ("motion:rise"). @return array<string, mixed>|null */
    public function motionPreset(string $nameOrRef): ?array
    {
        $name = trim($nameOrRef);
        if (str_starts_with($name, 'motion:')) {
            $name = substr($name, 7);
        }

        return $this->motionPresets[$name] ?? null;
    }

    /** Component groups with variants (1.3.0), by group path ("component.button"), in manifest order. @return array<string, array<string, mixed>> */
    public function variantGroups(): array
    {
        return $this->variantGroups;
    }

    /** A variant group by path ("component.button") or key ("button"). @return array<string, mixed>|null */
    public function variantGroup(string $groupOrKey): ?array
    {
        return $this->variantGroups[$groupOrKey] ?? $this->variantGroups['component.' . $groupOrKey] ?? null;
    }

    /**
     * The group and variant a variant reference names ("button:outline"), or null.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    public function variant(string $ref): ?array
    {
        $parts = explode(':', trim($ref));
        if (count($parts) !== 2 || $parts[0] === 'scheme' || $parts[0] === 'motion') {
            return null;
        }
        $group = $this->variantGroup($parts[0]);
        foreach ($group['variants'] ?? [] as $variant) {
            if ($variant['name'] === $parts[1]) {
                return [$group, $variant];
            }
        }

        return null;
    }

    public function prefix(): string
    {
        return (string) ($this->manifest['prefix'] ?? 'vf');
    }

    public function defaultScheme(): ?string
    {
        $default = $this->manifest['defaultScheme'] ?? null;

        return is_string($default) && isset($this->schemes[$default]) ? $default : null;
    }

    /** @return array<string, array<string, mixed>> name => token, in manifest order */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * Groups the token file labels or describes (1.3.0): path => {label, description}, in file
     * order. Empty for older builds.
     *
     * @return array<string, array{label: ?string, description: ?string}>
     */
    public function groups(): array
    {
        return is_array($this->manifest['groups'] ?? null) ? $this->manifest['groups'] : [];
    }

    /** @return array<string, array<string, mixed>> name => scheme, in manifest order */
    public function schemes(): array
    {
        return $this->schemes;
    }

    /** The grid and its layout presets (1.3.0), as the manifest has them; null when the build has none. @return array<string, mixed>|null */
    public function grid(): ?array
    {
        return is_array($this->manifest['grid'] ?? null) ? $this->manifest['grid'] : null;
    }

    /** @return list<array<string, mixed>> contrast results: fg, bg, rule, scheme, ratio, pass */
    public function contrast(): array
    {
        return is_array($this->manifest['contrast'] ?? null) ? array_values($this->manifest['contrast']) : [];
    }

    /** The manifest's renames: old name => new name. @return array<string, string> */
    public function renames(): array
    {
        return is_array($this->manifest['renames'] ?? null) ? $this->manifest['renames'] : [];
    }

    /** @return list<string> old names the build renames to $name (directly or through a chain) */
    public function renamedFrom(string $name): array
    {
        $out = [];
        foreach (array_keys($this->renames()) as $old) {
            if ($old !== $name && $this->follow((string) $old) === $name) {
                $out[] = (string) $old;
            }
        }

        return $out;
    }

    /** The token, following renames. */
    public function token(string $name): ?array
    {
        return $this->tokens[$this->follow($name)] ?? null;
    }

    public function scheme(string $name): ?array
    {
        return $this->schemes[$name] ?? null;
    }

    /**
     * Whether a reference stored in content resolves in this build: "scheme:<name>", a
     * component variant ("button:outline"), a motion preset ("motion:rise", 1.5.0), or a token
     * (following renames). Usage rebuilds list the ones that don't.
     */
    public function resolves(string $ref): bool
    {
        $ref = trim($ref);
        if (str_starts_with($ref, 'scheme:')) {
            return $this->scheme(substr($ref, 7)) !== null;
        }
        if (str_starts_with($ref, 'motion:')) {
            return $this->motionPreset($ref) !== null;
        }
        if (str_contains($ref, ':')) {
            return $this->variant($ref) !== null;
        }

        return $this->token($ref) !== null;
    }

    public function follow(string $name): string
    {
        $renames = $this->manifest['renames'] ?? [];
        for ($i = 0; $i < 20 && ! isset($this->tokens[$name]) && isset($renames[$name]); $i++) {
            $name = (string) $renames[$name];
        }

        return $name;
    }

    /** A token's serialised value in a scheme (null = what :root shows). */
    public function value(string $token, ?string $scheme = null): string|array|null
    {
        $values = $this->token($token)['values'] ?? null;
        if ($values === null) {
            return null;
        }

        return $scheme === null ? ($values['root'] ?? null) : ($values['schemes'][$scheme] ?? $values['root'] ?? null);
    }

    /**
     * The colour roles a scheme preview draws, each from the first token in its chain that the
     * build has ("@role" falls back to a role listed earlier). Field-settings minis, picker cards and the CP's scheme samples all read this, so
     * they always agree. A role with no token is null.
     */
    public const SCHEME_ROLES = [
        'surface' => ['color.surface.default', 'color.background.default', 'color.surface', 'color.background'],
        'text' => ['color.text.default', 'color.text', 'color.foreground'],
        'muted' => ['color.text.muted', 'color.text.subtle', '@text'],
        'action' => ['color.action.primary', 'color.primary', 'color.brand.primary', '@text'],
        'link' => ['color.text.link', 'color.link.default', 'color.link', '@action'],
        'onAction' => ['color.action.on-primary', 'color.text.on-action', 'color.text.inverse', '@surface'],
        'raised' => ['color.surface.raised', 'color.surface.card', '@surface'],
        'border' => ['color.border.default', 'color.border', '@muted'],
        'sunken' => ['color.surface.sunken', 'color.surface.muted', '@raised'],
    ];

    /** @return array<string, string|null> role => serialised colour, for $scheme (null = :root) */
    public function schemeColours(?string $scheme): array
    {
        $out = [];
        foreach (self::SCHEME_ROLES as $role => $chain) {
            $out[$role] = null;
            foreach ($chain as $candidate) {
                $value = str_starts_with($candidate, '@')
                    ? ($out[substr($candidate, 1)] ?? null)
                    : (isset($this->tokens[$this->follow($candidate)]) ? $this->value($candidate, $scheme) : null);
                if (is_string($value)) {
                    $out[$role] = $value;
                    break;
                }
            }
        }

        return $out;
    }

    /** The replacement named by a deprecation message ("Use color.text.link."), if it exists. */
    public function replacementFor(string $token): ?string
    {
        $message = $this->token($token)['deprecatedMessage'] ?? null;
        if (! is_string($message) || preg_match('/\b([A-Za-z0-9][\w-]*(?:\.[A-Za-z0-9][\w-]*)+)/', $message, $m) !== 1) {
            return null;
        }
        $name = rtrim($m[1], '.');

        return isset($this->tokens[$this->follow($name)]) && $this->follow($name) !== $this->follow($token) ? $this->follow($name) : null;
    }
}
