<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Core\Color\ColorMath;
use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Cp\Preview;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * Remap removed tokens (artboard 4b, canvas c2). A failed build removes tokens that content still
 * uses; each gets a replacement that exists in BOTH the live build and the incoming file, so the
 * remap can apply now and still resolve after the rebuild.
 *
 * A removed name the live build doesn't have as a token either (content stored a name that was
 * already missing, or only a rename alias) has no known type. Its candidates are then every token
 * in both builds, of any type, nearest names first; the screen says the type is unknown.
 *
 * A removed component variant (1.3.0, "button:ghost") is remapped to another variant of the same
 * component that both builds have; a removed motion preset (1.5.0, "motion:rise") to another of
 * the same kind (entrance or interaction).
 */
final class RemapPlan
{
    public function __construct(
        private readonly Variflow $core,
        private readonly ManifestView $live,
        private readonly ?TokenSet $liveSet,
        private readonly TokenSet $incoming,
        private readonly int $liveId,
        private readonly int $incomingId,
    ) {
    }

    /** Whether the live build has $removed as a token, so its type is known. */
    public function known(string $removed): bool
    {
        return isset($this->live->tokens()[$removed]);
    }

    /**
     * Tokens of the removed token's type that are real tokens (not rename aliases) in the live
     * build and in the incoming file, and not deprecated in the incoming file. When the type is
     * unknown, tokens of any type: those sharing the removed name's groups first, nearest first
     * (color.brand.* before color.*), then the rest by type.
     *
     * @return list<string>
     */
    public function candidates(string $removed): array
    {
        if (str_starts_with($removed, Reference::MOTION_PREFIX)) {
            return $this->motionCandidates($removed);
        }
        if (Reference::looksLikeVariant($removed)) {
            return $this->variantCandidates($removed);
        }
        $known = $this->known($removed);
        $type = $known ? $this->live->tokens()[$removed]['type'] : null;
        $out = [];
        foreach ($this->live->tokens() as $name => $token) {
            $name = (string) $name;
            if ($name === $removed || ($known && $token['type'] !== $type)) {
                continue;
            }
            $next = $this->incoming->get($name);
            if ($next !== null && $next->deprecated === false) {
                $out[] = $name;
            }
        }
        if ($known) {
            return $out;
        }
        $order = [];
        foreach ($out as $i => $name) {
            $order[$name] = [-self::shared($removed, $name), $this->groupOf($removed, $name), $i];
        }
        usort($out, fn ($a, $b) => $order[$a] <=> $order[$b]);

        return $out;
    }

    /** @return list<string> the same component's other variants, in both builds */
    private function variantCandidates(string $removed): array
    {
        $key = (string) substr($removed, 0, (int) strrpos($removed, ':'));
        $out = [];
        foreach ($this->live->variantGroup($key)['variants'] ?? [] as $variant) {
            $ref = (string) $variant['ref'];
            if ($ref !== $removed && $this->incoming->variant($ref) !== null) {
                $out[] = $ref;
            }
        }

        return $out;
    }

    /** @return list<string> other presets of the removed one's kind, in both builds (either kind when the live build doesn't have it) */
    private function motionCandidates(string $removed): array
    {
        $kind = $this->live->motionPreset($removed)['kind'] ?? null;
        $out = [];
        foreach ($this->live->motionPresets() as $name => $preset) {
            $ref = Reference::MOTION_PREFIX . $name;
            if ($ref !== $removed && ($kind === null || $preset['kind'] === $kind) && $this->incoming->hasMotionPreset((string) $name)) {
                $out[] = $ref;
            }
        }

        return $out;
    }

    public function allows(string $removed, string $replacement): bool
    {
        return in_array($replacement, $this->candidates($removed), true);
    }

    /**
     * @param list<array<string, mixed>> $usage UsageQuery rows for the removed name
     * @return array<string, mixed>
     */
    public function row(string $removed, array $usage): array
    {
        if (str_starts_with($removed, Reference::MOTION_PREFIX)) {
            return $this->motionRow($removed, $usage);
        }
        if (Reference::looksLikeVariant($removed)) {
            return $this->variantRow($removed, $usage);
        }
        $known = $this->known($removed);
        $token = $this->live->tokens()[$removed] ?? ['name' => $removed, 'type' => '', 'values' => []];
        $entries = [];
        $fields = [];
        foreach ($usage as $r) {
            $entries[(int) $r['entryId']] = true;
            $fields[(string) $r['field']] = true;
        }
        $options = [];
        foreach ($this->candidates($removed) as $name) {
            $options[] = [
                'name' => $name,
                'label' => (string) ($this->live->tokens()[$name]['label'] ?? $name),
                'check' => $this->check($removed, $name),
                'distance' => $known ? $this->distance($removed, $name) : null,
                // Unknown type: the select groups by shared prefix, then by type.
                'group' => $known ? null : $this->groupOf($removed, $name),
            ];
        }
        $pick = null;
        foreach ($options as $o) {
            if ($pick === null || ($o['distance'] ?? INF) < ($pick['distance'] ?? INF)) {
                $pick = $o;
            }
        }

        return [
            'name' => $removed,
            'label' => (string) ($token['label'] ?? $removed),
            'value' => Preview::text($token['values']['root'] ?? null),
            'preview' => Preview::of($token),
            'refs' => count($usage),
            'entries' => count($entries),
            'fields' => array_keys($fields),
            'options' => $options,
            'pick' => $pick['name'] ?? null,
            'typeUnknown' => ! $known,
        ];
    }

    /**
     * A removed variant's row: the same shape as a token's, with the other variants as options
     * (the default variant first picked).
     *
     * @param list<array<string, mixed>> $usage
     * @return array<string, mixed>
     */
    private function variantRow(string $removed, array $usage): array
    {
        $entries = [];
        $fields = [];
        foreach ($usage as $r) {
            $entries[(int) $r['entryId']] = true;
            $fields[(string) $r['field']] = true;
        }
        $found = $this->live->variant($removed);
        $options = [];
        $pick = null;
        foreach ($this->candidates($removed) as $ref) {
            [$group, $variant] = $this->live->variant($ref) ?? [[], []];
            $options[] = ['name' => $ref, 'label' => (string) ($variant['label'] ?? $ref), 'check' => sprintf('In #%d and #%d', $this->liveId, $this->incomingId), 'distance' => null, 'group' => null];
            if (($variant['default'] ?? false) || $pick === null) {
                $pick = ($variant['default'] ?? false) ? $ref : ($pick ?? $ref);
            }
        }

        return [
            'name' => $removed,
            'label' => $found === null ? $removed : sprintf('%s: %s', $found[0]['label'], $found[1]['label']),
            'value' => 'variant',
            'preview' => null,
            'refs' => count($usage),
            'entries' => count($entries),
            'fields' => array_keys($fields),
            'options' => $options,
            'pick' => $pick,
            'typeUnknown' => false,
            'variant' => true,
        ];
    }

    /**
     * A removed motion preset's row (1.5.0): the other presets of its kind as options, the first
     * picked.
     *
     * @param list<array<string, mixed>> $usage
     * @return array<string, mixed>
     */
    private function motionRow(string $removed, array $usage): array
    {
        $entries = [];
        $fields = [];
        foreach ($usage as $r) {
            $entries[(int) $r['entryId']] = true;
            $fields[(string) $r['field']] = true;
        }
        $found = $this->live->motionPreset($removed);
        $options = [];
        foreach ($this->candidates($removed) as $ref) {
            $options[] = ['name' => $ref, 'label' => (string) ($this->live->motionPreset($ref)['label'] ?? $ref), 'check' => sprintf('In #%d and #%d', $this->liveId, $this->incomingId), 'distance' => null, 'group' => null];
        }

        return [
            'name' => $removed,
            'label' => $found === null ? $removed : sprintf('%s: %s', ($found['kind'] ?? '') === 'interaction' ? 'Interaction' : 'Entrance', $found['label']),
            'value' => 'motion',
            'preview' => null,
            'refs' => count($usage),
            'entries' => count($entries),
            'fields' => array_keys($fields),
            'options' => $options,
            'pick' => $options[0]['name'] ?? null,
            'typeUnknown' => false,
            'motion' => true,
        ];
    }

    /** "In #47 and #48 · ΔE 9.8 from the old value", or "In #47 and #48 · 96px now, 88px after #48". */
    public function check(string $removed, string $replacement): string
    {
        $line = sprintf('In #%d and #%d', $this->liveId, $this->incomingId);
        if (! $this->known($removed)) {
            // Nothing to measure against: the old value isn't in either build.
            return $line;
        }
        $old = $this->colour($this->liveSet, $removed);
        $now = $this->colour($this->liveSet, $replacement);
        if ($old !== null && $now !== null && ($d = self::deltaE($old, $now)) !== null) {
            return $line . sprintf(' · ΔE %.1f from the old value', $d);
        }
        $nowText = Preview::text($this->live->value($replacement));
        $after = $this->text($this->incoming, $replacement);
        if (Preview::px($nowText) !== null) {
            return $line . ($after === null || $after === $nowText
                ? sprintf(' · %s now and after #%d', $nowText, $this->incomingId)
                : sprintf(' · %s now, %s after #%d', $nowText, $after, $this->incomingId));
        }

        return $line;
    }

    /** How far a replacement is from the removed value (lower = closer), for the default pick. */
    private function distance(string $removed, string $replacement): ?float
    {
        $old = $this->colour($this->liveSet, $removed);
        $now = $this->colour($this->liveSet, $replacement);
        if ($old !== null && $now !== null) {
            return self::deltaE($old, $now);
        }
        $a = Preview::px(Preview::text($this->live->value($removed)));
        $b = Preview::px(Preview::text($this->live->value($replacement)));

        return $a !== null && $b !== null ? abs($a - $b) : null;
    }

    /** How many of $removed's groups $name shares, from the left: color.brand.primary vs color.action.x = 1. */
    private static function shared(string $removed, string $name): int
    {
        $groups = explode('.', $removed);
        array_pop($groups);
        $parts = explode('.', $name);
        $n = 0;
        while ($n < count($groups) && $n < count($parts) - 1 && $groups[$n] === $parts[$n]) {
            $n++;
        }

        return $n;
    }

    /** "color.brand.*" for a name sharing groups with $removed, else its type ("dimension"). */
    private function groupOf(string $removed, string $name): string
    {
        $n = self::shared($removed, $name);
        if ($n > 0) {
            return implode('.', array_slice(explode('.', $name), 0, $n)) . '.*';
        }

        return (string) ($this->live->tokens()[$name]['type'] ?? '');
    }

    /** ΔE in OKLab, scaled ×100 (about 1 = just noticeable). */
    public static function deltaE(Color $a, Color $b): ?float
    {
        $x = ColorMath::toOklch($a);
        $y = ColorMath::toOklch($b);
        if ($x === null || $y === null) {
            return null;
        }
        $lab = fn (array $c) => [$c[0], $c[1] * cos(deg2rad($c[2] ?? 0.0)), $c[1] * sin(deg2rad($c[2] ?? 0.0))];
        [$l1, $a1, $b1] = $lab($x);
        [$l2, $a2, $b2] = $lab($y);

        return 100 * sqrt(($l1 - $l2) ** 2 + ($a1 - $a2) ** 2 + ($b1 - $b2) ** 2);
    }

    private function colour(?TokenSet $set, string $name): ?Color
    {
        if ($set === null || ! $set->has($name)) {
            return null;
        }
        $value = $this->core->resolve($set, $name)->value;

        return $value instanceof Color ? $value : null;
    }

    private function text(TokenSet $set, string $name): ?string
    {
        $resolved = $set->has($name) ? $this->core->resolve($set, $name) : null;
        if ($resolved?->value === null) {
            return null;
        }
        try {
            $value = (new ValueSerializer())->serialize($resolved->value);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return is_string($value) ? $value : null;
    }
}
