<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Model\ContrastPair;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Parser\ValueParser;

/**
 * A Variflow extras file: what a Figma or Tokens Studio export has no place for, kept beside the
 * export and merged into the imported draft before the review.
 *
 *   {
 *     "variflowExtras": 1,
 *     "description": "The token file's $description",
 *     "schemes": { "dark": { "label": "Dark · night forest", "description": "…",
 *                            "fallbacks": { "motion.easing.bouncy": [0.2, 1.6, 0.5, 1] } } },
 *     "groups": { "grid": { "description": "…", "variflow": { "presets": [ … ] } } },
 *     "tokens": {
 *       "color.mix.target": { "description": "…", "variflow": { "hidden": true } },
 *       "motion.easing.bouncy": { "variflow": { "spring": { … }, "fallback": [0.3, 1.4, 0.6, 1] } }
 *     },
 *     "contrastPairs": [ { "fg": "color.text.default", "bg": "color.surface.default", "rule": "text" } ]
 *   }
 *
 * Every key is optional. "variflow" on a group or token is its $extensions.variflow, merged over
 * what the import wrote (so a label here replaces the inferred one). "contrastPairs", when present,
 * replaces pair inference: the import writes exactly these pairs. A scheme is matched by its name
 * or its mode's name, without regard to case.
 *
 * "fallback" in a token's "variflow" isn't an extension: it's the Bézier ($value) written for a
 * spring easing, which a Figma spring has no place for. The import uses it where the export gave a
 * spring and no curve of its own, instead of the nearest fit (ModeImport), and it's never written to
 * $extensions. A scheme whose spring differs from the token's has its own, in the scheme's
 * "fallbacks". "$comment" and "$schema" are ignored; any other key
 * means it isn't an extras file.
 */
final class Extras
{
    public const VERSION = 1;
    private const KEYS = ['variflowExtras', '$comment', '$schema', 'description', 'schemes', 'groups', 'tokens', 'contrastPairs'];
    private const ENTRY_KEYS = ['description', 'variflow'];

    /**
     * @param array<string, array{label?: string, description?: string}>                $schemes
     * @param array<string, array{description?: string, variflow?: \stdClass}> $tokens
     * @param array<string, array{description?: string, variflow?: \stdClass}> $groups $extensions.variflow as decoded objects
     * @param ?list<array{fg: string, bg: string, rule: string}>                          $contrastPairs null: infer them
     * @param array<string, list<int|float>> $fallbacks token => the spring's authored Bézier
     * @param array<string, array<string, list<int|float>>> $schemeFallbacks scheme (as named) => token => its Bézier there
     */
    public function __construct(
        public readonly string $file,
        public readonly ?string $description = null,
        public readonly array $schemes = [],
        public readonly array $groups = [],
        public readonly array $tokens = [],
        public readonly ?array $contrastPairs = null,
        public readonly array $fallbacks = [],
        public readonly array $schemeFallbacks = [],
    ) {
    }

    /** @throws UnreadableExport when it isn't an extras file, with what's wrong */
    public static function fromJson(string $json, string $file = 'extras.json'): self
    {
        $bad = fn (string $why) => new UnreadableExport(sprintf('%s isn\'t a Variflow extras file: %s', $file, $why));
        try {
            $doc = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $bad('it isn\'t valid JSON (' . $e->getMessage() . ').');
        }
        if (! is_array($doc) || ($doc !== [] && array_is_list($doc))) {
            throw $bad('it must be a JSON object.');
        }
        $unknown = array_diff(array_keys($doc), self::KEYS);
        if ($unknown !== []) {
            throw $bad(sprintf('it has %s, which an extras file doesn\'t (it holds description, schemes, groups, tokens and contrastPairs). Is it the export itself?', self::quote(array_values($unknown))));
        }
        if (isset($doc['variflowExtras']) && $doc['variflowExtras'] !== self::VERSION) {
            throw $bad(sprintf('it\'s version %s; this Variflow reads version %d.', json_encode($doc['variflowExtras']), self::VERSION));
        }
        if (isset($doc['description']) && ! is_string($doc['description'])) {
            throw $bad('"description" must be text.');
        }

        // The same JSON as objects, so {} stays an object in what's merged (an empty "overrides").
        $objects = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        $schemes = [];
        $schemeFallbacks = [];
        foreach (self::map($doc, 'schemes', $bad) as $name => $entry) {
            if (is_array($entry) && array_key_exists('fallbacks', $entry)) {
                foreach (self::map($entry, 'fallbacks', fn (string $why) => $bad("schemes.{$name}: " . $why)) as $token => $curve) {
                    $schemeFallbacks[$name][$token] = self::curve($curve, sprintf('schemes.%s.fallbacks["%s"]', $name, $token), $bad);
                }
                unset($entry['fallbacks']);
            }
            if (! is_array($entry) || array_diff(array_keys($entry), ['label', 'description']) !== [] || array_filter($entry, fn ($v) => ! is_string($v)) !== []) {
                throw $bad(sprintf('schemes.%s must hold "label" and "description" as text, and "fallbacks" (a curve per spring token), and nothing else.', $name));
            }
            $schemes[$name] = $entry;
        }
        $entries = [];
        $fallbacks = [];
        foreach (['groups', 'tokens'] as $key) {
            $entries[$key] = [];
            foreach (self::map($doc, $key, $bad) as $name => $entry) {
                if (preg_match('/^[^.{}$][^{}]*$/', $name) !== 1 || str_contains($name, '..') || str_ends_with($name, '.')) {
                    throw $bad(sprintf('"%s" in %s isn\'t a dotted token or group name.', $name, $key));
                }
                if (! is_array($entry) || ($entry !== [] && array_is_list($entry)) || array_diff(array_keys($entry), self::ENTRY_KEYS) !== []) {
                    throw $bad(sprintf('%s.%s must hold "description" and "variflow" ($extensions.variflow), and nothing else.', $key, $name));
                }
                if (isset($entry['description']) && ! is_string($entry['description'])) {
                    throw $bad(sprintf('%s.%s.description must be text.', $key, $name));
                }
                if (isset($entry['variflow']) && (! is_array($entry['variflow']) || ($entry['variflow'] !== [] && array_is_list($entry['variflow'])))) {
                    throw $bad(sprintf('%s.%s.variflow must be an object.', $key, $name));
                }
                if (isset($entry['variflow'])) {
                    $entry['variflow'] = $objects->$key->$name->variflow;
                    if ($key === 'tokens' && property_exists($entry['variflow'], 'fallback')) {
                        $fallbacks[$name] = self::curve($entry['variflow']->fallback, sprintf('tokens["%s"].variflow.fallback', $name), $bad);
                        unset($entry['variflow']->fallback);
                    }
                }
                $entries[$key][$name] = $entry;
            }
        }

        $pairs = null;
        if (array_key_exists('contrastPairs', $doc)) {
            if (! is_array($doc['contrastPairs']) || ! array_is_list($doc['contrastPairs'])) {
                throw $bad('"contrastPairs" must be a list.');
            }
            $pairs = [];
            foreach ($doc['contrastPairs'] as $i => $p) {
                $rule = $p['rule'] ?? ContrastPair::RULE_TEXT;
                if (! is_array($p) || ! is_string($p['fg'] ?? null) || ! is_string($p['bg'] ?? null) || ! in_array($rule, [ContrastPair::RULE_TEXT, ContrastPair::RULE_UI], true)) {
                    throw $bad(sprintf('contrastPairs[%d] needs "fg" and "bg" token names, and "rule" text or ui.', $i));
                }
                $pairs[] = ['fg' => self::bare($p['fg']), 'bg' => self::bare($p['bg']), 'rule' => $rule];
            }
        }

        return new self($file, $doc['description'] ?? null, $schemes, $entries['groups'], $entries['tokens'], $pairs, $fallbacks, $schemeFallbacks);
    }

    public function isEmpty(): bool
    {
        return $this->description === null && $this->schemes === [] && $this->groups === [] && $this->tokens === [] && $this->contrastPairs === null;
    }

    /**
     * A spring's Bézier fallback, by the same rules as a cubicBezier token's value.
     *
     * @return list<int|float>
     */
    private static function curve(mixed $raw, string $where, \Closure $bad): array
    {
        $numbers = is_array($raw) && array_is_list($raw) && count($raw) === 4 && array_filter($raw, fn ($n) => ! is_int($n) && ! is_float($n)) === [];
        $parsed = $numbers ? (new ValueParser())->parse(TokenType::CubicBezier, $raw) : null;
        if ($parsed === null || ! $parsed->isValid()) {
            throw $bad(sprintf('%s: %s.', $where, $parsed?->error ?? 'a spring\'s fallback must be a list of four numbers, [x1, y1, x2, y2]'));
        }

        // As the import writes curves, so a 1.0 here and a 1 there are the same curve.
        return array_map([FigmaMotion::class, 'num'], $raw);
    }

    /** "{color.text.default}" and "color.text.default" name the same token. */
    private static function bare(string $name): string
    {
        $name = trim($name);

        return str_starts_with($name, '{') && str_ends_with($name, '}') ? substr($name, 1, -1) : $name;
    }

    /** @return array<string, mixed> */
    private static function map(array $doc, string $key, \Closure $bad): array
    {
        if (! array_key_exists($key, $doc)) {
            return [];
        }
        if (! is_array($doc[$key]) || ($doc[$key] !== [] && array_is_list($doc[$key]))) {
            throw $bad(sprintf('"%s" must be an object.', $key));
        }
        $out = [];
        foreach ($doc[$key] as $name => $entry) {
            $out[(string) $name] = $entry;
        }

        return $out;
    }

    /** @param list<string> $items */
    private static function quote(array $items): string
    {
        return implode(', ', array_map(fn ($i) => '"' . $i . '"', $items));
    }
}
