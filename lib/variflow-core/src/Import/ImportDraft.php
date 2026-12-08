<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

use BisonDigital\Variflow\Core\Change\JsonPrinter;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\TokenType;

/**
 * The result of importing CSS: draft tokens, schemes, and what couldn't be classified.
 *
 * apply() returns the draft as a person's review decisions change it. Whatever the decisions,
 * toDtcgJson() still loads and validates with zero errors: a decision that can't be carried out
 * is left undone and reported in $errors, keyed by the original property.
 */
final class ImportDraft
{
    /**
     * @param list<DraftToken>                                     $tokens
     * @param array<string, array<string, mixed>>                  $schemes      scheme => token name => DTCG value
     * @param list<array{original: string, value: string, reason: string, context: string}> $unclassified
     * @param list<string>                                         $notes
     * @param list<DraftToken>                                     $excluded     tokens a person left out
     * @param array<string, string>                                $errors       original property => why its decision wasn't applied
     */
    public function __construct(
        public readonly array $tokens,
        public readonly array $schemes,
        public readonly array $unclassified,
        public readonly ?string $strippedPrefix,
        public readonly array $notes,
        public readonly array $excluded = [],
        public readonly array $errors = [],
    ) {
    }

    public function token(string $suggestedName): ?DraftToken
    {
        foreach ($this->tokens as $token) {
            if ($token->suggestedName === $suggestedName) {
                return $token;
            }
        }

        return null;
    }

    /** A DTCG file that loads and validates with zero errors. */
    public function toDtcgJson(): string
    {
        $doc = new \stdClass();
        foreach ($this->tokens as $token) {
            $meta = (object) [];
            // The parser infers primitive for a value and semantic for an alias; write only a change.
            if ($token->tier !== ($token->references === [] ? 'primitive' : 'semantic')) {
                $meta->tier = $token->tier;
            }
            foreach ($token->variflow as $key => $value) {
                $meta->$key = $this->toJson($value);
            }
            $meta->import = (object) ['original' => $token->originalName, 'confidence' => $token->confidence];
            $node = (object) [
                '$type' => $token->type,
                '$value' => $this->toJson($token->value),
                '$extensions' => (object) ['variflow' => $meta],
            ];
            $group = $doc;
            $segments = Naming::segments($token->suggestedName);
            $last = array_pop($segments);
            foreach ($segments as $segment) {
                $group->$segment ??= new \stdClass();
                $group = $group->$segment;
            }
            $group->$last = $node;
        }

        $meta = new \stdClass();
        if ($this->schemes !== []) {
            $schemes = new \stdClass();
            foreach ($this->schemes as $name => $overrides) {
                $schemes->$name = (object) ['label' => ucfirst($name), 'overrides' => (object) array_map(fn ($v) => $this->toJson($v), $overrides)];
            }
            $meta->schemes = $schemes;
        }
        $meta->import = (object) [
            'source' => 'css',
            'strippedPrefix' => $this->strippedPrefix,
            'unclassified' => array_map(fn ($u) => (object) $u, $this->unclassified),
        ];
        $doc->{'$extensions'} = (object) ['variflow' => $meta];

        return JsonPrinter::pretty($doc) . "\n";
    }

    public function toArray(): array
    {
        return [
            'tokens' => array_map(fn (DraftToken $t) => $t->toArray(), $this->tokens),
            'schemes' => $this->schemes,
            'unclassified' => $this->unclassified,
            'strippedPrefix' => $this->strippedPrefix,
            'notes' => $this->notes,
            'excluded' => array_map(fn (DraftToken $t) => $t->toArray(), $this->excluded),
            'errors' => $this->errors === [] ? new \stdClass() : $this->errors,
            'summary' => $this->summary(),
        ];
    }

    /**
     * Counts for the review's summary strip and the CLI.
     *
     * @return array{tokens: int, byType: array<string, int>, byTier: array<string, int>, confidence: array<string, int>, schemes: int, overrides: int, unclassified: int, byReason: array<string, int>, excluded: int}
     */
    public function summary(): array
    {
        $byType = [];
        $byTier = ['primitive' => 0, 'semantic' => 0, 'component' => 0];
        $confidence = ['high' => 0, 'medium' => 0, 'manual' => 0];
        foreach ($this->tokens as $t) {
            $byType[$t->type] = ($byType[$t->type] ?? 0) + 1;
            $byTier[$t->tier] = ($byTier[$t->tier] ?? 0) + 1;
            $confidence[$t->confidence] = ($confidence[$t->confidence] ?? 0) + 1;
        }
        ksort($byType);
        $byReason = [];
        foreach ($this->unclassified as $u) {
            $byReason[$u['reason']] = ($byReason[$u['reason']] ?? 0) + 1;
        }
        arsort($byReason);

        return [
            'tokens' => count($this->tokens),
            'byType' => $byType,
            'byTier' => $byTier,
            'confidence' => $confidence,
            'schemes' => count($this->schemes),
            'overrides' => array_sum(array_map('count', $this->schemes)),
            'unclassified' => count($this->unclassified),
            'byReason' => $byReason,
            'excluded' => count($this->excluded),
        ];
    }

    /**
     * Apply review decisions to a fresh import. Call it on the draft CssImporter returned, not on
     * one that already has decisions applied.
     */
    public function apply(Classification $decisions, ValueGuesser $guesser = new ValueGuesser()): self
    {
        return (new DraftEditor($this, $guesser))->apply($decisions);
    }

    private function toJson(mixed $value): mixed
    {
        return json_decode((string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION), false);
    }
}
