<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

use BisonDigital\Variflow\Core\Model\SchemeOverride;

/**
 * A token file's validated motion presets (1.5.0): entrances and interactions in file order, the
 * stagger token, the reduced-motion mode and the reduced-motion values (a Figma "Reduced" mode).
 */
final class Motion
{
    public const SOFTEN = 'soften';
    public const OFF = 'off';
    public const NONE = 'none';
    public const MODES = [self::SOFTEN, self::OFF, self::NONE];
    /** Staggered children past this many share the last one's delay, so long lists don't crawl. */
    public const STAGGER_CAP = 8;
    /** A stagger without a token: the delay between children. */
    public const DEFAULT_STAGGER = '60ms';
    /** Soften: entrances become fades of at most this long. */
    public const SOFTEN_MAX = '150ms';

    /**
     * @param list<MotionPreset>            $entrances
     * @param list<MotionPreset>            $interactions
     * @param array<string, SchemeOverride> $reduced token => its reduced-motion value
     */
    public function __construct(
        public readonly array $entrances,
        public readonly array $interactions,
        public readonly ?string $stagger,
        public readonly string $reducedMotion,
        public readonly array $reduced = [],
        public readonly ?string $staggerPreview = null,
    ) {
    }

    /** @return list<MotionPreset> entrances, then interactions */
    public function presets(): array
    {
        return [...$this->entrances, ...$this->interactions];
    }

    public function hasPresets(): bool
    {
        return $this->entrances !== [] || $this->interactions !== [];
    }

    public function preset(string $name): ?MotionPreset
    {
        foreach ($this->presets() as $preset) {
            if ($preset->name === $name) {
                return $preset;
            }
        }

        return null;
    }

    /** The same presets under another reduced-motion mode (a site's config overrides the file's). */
    public function withMode(string $mode): self
    {
        return new self($this->entrances, $this->interactions, $this->stagger, $mode, $this->reduced, $this->staggerPreview);
    }

    /** @return array<string, mixed> the manifest's `motion` entry */
    public function toArray(): array
    {
        $reduced = array_keys($this->reduced);
        sort($reduced);

        return [
            'presets' => array_map(fn (MotionPreset $p) => $p->toArray(), $this->presets()),
            'stagger' => ['token' => $this->stagger, 'value' => $this->staggerPreview ?? self::DEFAULT_STAGGER, 'cap' => self::STAGGER_CAP],
            'reducedMotion' => $this->reducedMotion,
            'reduced' => $reduced,
        ];
    }
}
