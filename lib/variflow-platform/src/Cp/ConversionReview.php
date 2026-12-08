<?php

namespace BisonDigital\Variflow\Platform\Cp;

use BisonDigital\Variflow\Core\Convert\ValueMatch;
use BisonDigital\Variflow\Platform\Convert\ConversionPlan;
use BisonDigital\Variflow\Platform\Field\ManifestView;

/**
 * What the Review step draws for a ConversionPlan (artboard 8): rows with swatches, the nearest
 * token, the confidence meter and the "Map to" options, grouped as Matched (first 10, then the
 * rest behind "Show N more") and Outliers, plus the summary strip.
 */
final class ConversionReview
{
    public const FIRST = 10;

    public function __construct(private readonly ConversionPlan $plan, private readonly ManifestView $manifest)
    {
    }

    /** @return array{shown: list<array<string, mixed>>, more: list<array<string, mixed>>, more_entries: int, outliers: list<array<string, mixed>>, outlier_entries: int} */
    public function groups(): array
    {
        $matched = array_map([$this, 'row'], $this->plan->matched());
        $outliers = array_map([$this, 'row'], $this->plan->outliers());
        $more = array_slice($matched, self::FIRST);

        return [
            'shown' => array_slice($matched, 0, self::FIRST),
            'more' => $more,
            'more_entries' => array_sum(array_column($more, 'entries')),
            'outliers' => $outliers,
            'outlier_entries' => array_sum(array_column($outliers, 'entries')),
        ];
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $s = $this->plan->summary();
        $swatches = [];
        foreach (array_slice($s['refs'], 0, 6) as $ref) {
            $swatches[] = ['label' => $this->label($ref), 'preview' => $this->preview($ref)];
        }

        return $s + ['swatches' => $swatches];
    }

    /** "Use field default (Surface default)", or without a name when there's no default. */
    public function defaultLabel(): ?string
    {
        $default = $this->plan->settings->default;

        return $default === '' ? null : $this->label($default);
    }

    /** @return list<array{value: string, label: string}> the "Map to" choices, after "Use field default" */
    public function options(): array
    {
        $out = [];
        foreach ($this->plan->choices() as $ref => $choice) {
            $out[] = ['value' => (string) $ref, 'label' => (string) $choice['label']];
        }

        return $out;
    }

    /** A CSS colour for a stored value, when it is one and safe to put in a style attribute. */
    public static function swatch(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^(#[0-9a-f]{3,8}|[a-z]{3,20}|(?:rgba?|hsla?|oklch)\([0-9.,%\s\/a-z+-]*\))$/i', $value) !== 1) {
            return null;
        }

        return Preview::css($value);
    }

    /** @param array<string, mixed> $row from ConversionPlan::rows() */
    private function row(array $row): array
    {
        /** @var ValueMatch $m */
        $m = $row['match'];
        $isColourField = ! $this->plan->settings->isScheme();
        $note = match ($m->note) {
            ValueMatch::NOTE_CASE => 'case',
            ValueMatch::NOTE_SAME_COLOUR => 'same_colour',
            ValueMatch::NOTE_SAME_SIZE => 'same_size',
            ValueMatch::NOTE_REFERENCE => 'reference',
            default => null,
        };

        return [
            'key' => $row['key'],
            'value' => $row['value'],
            'swatch' => $isColourField && $m->unit !== 'px' ? self::swatch($row['value']) : null,
            'cells' => $row['cells'],
            'entries' => $row['entries'],
            'ref' => $m->ref,
            'nearest' => $m->ref === null ? null : ['label' => $this->label($m->ref), 'preview' => $this->preview($m->ref)],
            'confidence' => $m->confidence,
            'meter' => match ($m->confidence) {
                ValueMatch::EXACT, ValueMatch::HIGH => 3,
                ValueMatch::MEDIUM => 2,
                default => 0,
            },
            'distance' => $m->distance !== null && $m->distance > 0 ? ($m->unit === 'deltaE' ? sprintf('ΔE %.1f', $m->distance) : rtrim(rtrim(sprintf('%.2f', $m->distance), '0'), '.') . 'px') : null,
            'note' => $note,
            'map_to' => $row['mapTo'],
            'error' => $row['error'],
            'outlier' => $m->isOutlier(),
        ];
    }

    private function label(string $ref): string
    {
        $choice = $this->plan->choice($ref);
        if ($choice !== null) {
            return (string) $choice['label'];
        }
        if (str_starts_with($ref, 'scheme:')) {
            return (string) ($this->manifest->scheme(substr($ref, 7))['label'] ?? substr($ref, 7));
        }

        return (string) ($this->manifest->token($ref)['label'] ?? $ref);
    }

    /** @return array<string, mixed>|null for the _preview partial */
    private function preview(string $ref): ?array
    {
        if (str_starts_with($ref, 'scheme:')) {
            return null;
        }
        $token = $this->manifest->token($ref);

        return $token === null ? null : Preview::of($token);
    }
}
