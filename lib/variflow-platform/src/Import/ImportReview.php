<?php

namespace BisonDigital\Variflow\Platform\Import;

use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Import\DraftToken;
use BisonDigital\Variflow\Core\Import\ImportDraft;
use BisonDigital\Variflow\Core\Import\ValueGuesser;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Parser\ValueParser;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Cp\Preview;

/**
 * The Review and Result steps' read model: the draft after decisions, as table rows grouped like
 * the field conversion artboard (tokens by confidence, scheme overrides, unclassified), plus the
 * token file and whether it validates.
 *
 * Low-confidence and unclassified properties start excluded and only join when a person includes
 * them (canvas note d2: low never snaps silently).
 */
final class ImportReview
{
    public readonly string $json;
    public readonly bool $valid;
    /** @var list<string> validation error messages; empty when valid */
    public readonly array $problems;
    private int $position = 0;

    public function __construct(
        private readonly Variflow $core,
        public readonly ImportDraft $fresh,
        public readonly ImportDraft $draft,
    ) {
        $this->json = $draft->toDtcgJson();
        $problems = [];
        try {
            $report = $core->validate($core->load($this->json));
            foreach ($report->errors() as $issue) {
                $problems[] = $issue->message;
            }
        } catch (\Throwable $e) {
            $problems[] = $e->getMessage();
        }
        $this->problems = $problems;
        $this->valid = $problems === [];
    }

    /** @return array<string, mixed> ImportDraft::summary() plus the property count */
    public function summary(): array
    {
        $originals = [];
        foreach ([...$this->fresh->tokens] as $t) {
            $originals[$t->originalName] = true;
        }
        foreach ($this->fresh->unclassified as $u) {
            $originals[$u['original']] = true;
        }

        return ['properties' => count($originals)] + $this->draft->summary();
    }

    /**
     * Rows for the review table.
     *
     * @return array{tokens: list<array<string, mixed>>, overrides: list<array<string, mixed>>, unclassified: list<array<string, mixed>>}
     */
    public function rows(): array
    {
        $suggested = [];
        foreach ($this->fresh->tokens as $t) {
            $suggested[$t->originalName] = $t->suggestedName;
        }
        $errors = $this->draft->errors;

        $tokens = [];
        $order = ['high' => 0, 'medium' => 1, 'manual' => 2];
        foreach ($this->draft->tokens as $t) {
            $tokens[] = $this->tokenRow($t, true, $suggested, $errors);
        }
        foreach ($this->draft->excluded as $t) {
            $tokens[] = $this->tokenRow($t, false, $suggested, $errors);
        }
        usort($tokens, fn ($a, $b) => [$order[$a['confidence']] ?? 3, $a['position']] <=> [$order[$b['confidence']] ?? 3, $b['position']]);

        $overrides = [];
        $types = [];
        foreach ($this->draft->tokens as $t) {
            $types[$t->suggestedName] = $t->type;
        }
        foreach ($this->draft->schemes as $scheme => $values) {
            foreach ($values as $name => $value) {
                $text = is_string($value) && str_starts_with($value, '{') ? $value : $this->css($types[$name] ?? '', $value);
                $overrides[] = [
                    'scheme' => (string) $scheme,
                    'name' => (string) $name,
                    'value' => $text,
                    'preview' => ($types[$name] ?? '') === 'color' && ! str_starts_with($text, '{') ? Preview::of(['type' => 'color'], $text) : null,
                ];
            }
        }

        $unclassified = [];
        $promoted = [];
        foreach ($this->draft->tokens as $t) {
            $promoted[$t->originalName] = true;
        }
        foreach ($this->draft->unclassified as $u) {
            if ($u['reason'] === 'left out during review' || isset($promoted[$u['original']])) {
                continue;
            }
            $unclassified[] = [
                'original' => $u['original'],
                'raw' => $u['value'],
                'reason' => $u['reason'],
                'context' => $u['context'],
                'promotable' => $u['context'] === ':root' && ! isset($suggested[$u['original']]),
                'error' => $errors[$u['original']] ?? null,
                'preview' => (new ValueGuesser())->color($u['value']) !== null ? Preview::of(['type' => 'color'], $u['value']) : null,
            ];
        }

        return ['tokens' => $tokens, 'overrides' => $overrides, 'unclassified' => $unclassified];
    }

    /** The JSON with line numbers, for the Result step's preview. @return list<string> */
    public function lines(): array
    {
        return explode("\n", rtrim($this->json, "\n"));
    }

    /**
     * @param array<string, string> $suggested
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private function tokenRow(DraftToken $t, bool $included, array $suggested, array $errors): array
    {
        $isAlias = $t->references !== [];

        return [
            'position' => $this->position++,
            'original' => $t->originalName,
            'raw' => $t->rawValue,
            'suggested' => $suggested[$t->originalName] ?? $t->suggestedName,
            'name' => $t->suggestedName,
            'type' => $t->type,
            'tier' => $t->tier,
            'confidence' => $t->confidence,
            'include' => $included,
            'alias' => $isAlias ? trim((string) $t->value, '{}') : null,
            'error' => $errors[$t->originalName] ?? null,
            // Colours get a swatch and easings their curve (1.4.0: an imported linear() draws as
            // itself); other values read fine from the raw CSS under the name.
            'preview' => match (true) {
                $isAlias => null,
                $t->type === 'color' => Preview::of(['type' => 'color'], $this->css('color', $t->value)),
                $t->type === 'cubicBezier' || $t->type === 'transition' => Preview::of(['type' => $t->type], is_string($t->variflow['linear'] ?? null) ? $t->variflow['linear'] : $this->css($t->type, $t->value)),
                default => null,
            },
        ];
    }

    /** A DTCG value as CSS text, for previews. */
    private function css(string $type, mixed $value): string
    {
        $tokenType = TokenType::tryFrom($type);
        if ($tokenType !== null) {
            try {
                // The parser reads DTCG objects as decoded JSON (stdClass), not arrays.
                $parsed = (new ValueParser())->parse($tokenType, json_decode((string) json_encode($value)));
                if ($parsed->isValid()) {
                    $css = (new ValueSerializer())->serialize($parsed->value, fn () => '');
                    if (is_string($css)) {
                        return $css;
                    }
                }
            } catch (\Throwable) {
                // fall through to JSON
            }
        }

        return is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
