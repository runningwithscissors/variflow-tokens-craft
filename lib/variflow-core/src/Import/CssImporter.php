<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

use BisonDigital\Variflow\Core\Compile\ValueSerializer;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\TokenType;

/**
 * Turns a site's existing CSS custom properties into a draft DTCG token file.
 *
 * Properties on :root, html or :host become base tokens. Properties under a theme selector
 * ([data-theme="dark"], [data-bs-theme=dark], .dark, .theme-dark, …) or a prefers-color-scheme
 * media query become scheme overrides of those tokens. Anything that can't be classified with
 * confidence goes to the unclassified list instead of becoming a token, so the draft always
 * loads and validates with zero errors.
 */
final class CssImporter
{
    public const CATEGORIES = ['color', 'colour', 'space', 'spacing', 'size', 'font', 'radius', 'shadow', 'border', 'duration', 'transition', 'easing', 'ease', 'opacity', 'z'];
    private const BASE_SELECTORS = [':root', 'html', ':host', '*:root'];

    public function __construct(
        private readonly CssTokenizer $tokenizer = new CssTokenizer(),
        private readonly ValueGuesser $guesser = new ValueGuesser(),
    ) {
    }

    public function import(string $css): ImportDraft
    {
        $base = [];
        $schemes = [];
        $unclassified = [];
        $notes = [];

        foreach ($this->tokenizer->declarations($css) as $decl) {
            [$kind, $detail] = $this->context($decl['selectors'], $decl['atRules']);
            if ($kind === 'base') {
                unset($base[$decl['name']]); // later declarations win and move to the end
                $base[$decl['name']] = $decl['value'];
            } elseif ($kind === 'scheme') {
                $schemes[$detail][$decl['name']] = $decl['value'];
            } else {
                $unclassified[] = ['original' => $decl['name'], 'value' => $decl['value'], 'reason' => $detail, 'context' => $this->describe($decl['selectors'], $decl['atRules'])];
            }
        }

        $prefix = $this->sharedPrefix(array_keys($base));

        // 1. Classify base properties.
        $drafts = [];
        foreach ($base as $name => $value) {
            if (preg_match('/^var\(\s*(--[\w-]+)\s*(?:,.*)?\)$/s', $value, $m) === 1) {
                $drafts[$name] = ['alias' => $m[1], 'value' => $value];
            } elseif (str_contains($value, 'var(')) {
                $unclassified[] = $this->unclassified($name, $value, 'an expression built from other variables', ':root');
            } else {
                $guess = $this->guesser->guess($name, $value);
                if (isset($guess['split'])) {
                    // A transition shorthand with a property, or several (1.4.0): its first
                    // duration and easing become tokens of their own.
                    $made = [];
                    foreach ($guess['split'] as $part => $partGuess) {
                        $partName = $name . '-' . $part;
                        if (isset($base[$partName]) || isset($drafts[$partName])) {
                            continue;
                        }
                        $partValue = $part === 'duration' ? ValueSerializer::number($partGuess['value']['value']) . $partGuess['value']['unit'] : $this->easingText($value);
                        $drafts[$partName] = ['type' => $partGuess['type'], 'dtcg' => $partGuess['value'], 'confidence' => $partGuess['confidence'], 'value' => $partValue, 'variflow' => $partGuess['variflow'] ?? []];
                        $made[] = $partName;
                    }
                    if ($made === []) {
                        $unclassified[] = $this->unclassified($name, $value, 'a transition that names a property or lists several, whose parts are already taken', ':root');
                        continue;
                    }
                    $why = $guess['count'] > 1 ? sprintf('lists %d transitions', $guess['count']) : sprintf('names the property "%s"', $guess['property']);
                    $notes[] = sprintf('%s %s, which a transition token can\'t hold, so its first duration and easing were imported as %s. Write transition: <property> var(…) in your CSS.', $name, $why, implode(' and ', $made));
                } elseif (isset($guess['reason']) || $guess['confidence'] === 'low') {
                    $unclassified[] = $this->unclassified($name, $value, $guess['reason'] ?? 'low confidence', ':root');
                } else {
                    $drafts[$name] = ['type' => $guess['type'], 'dtcg' => $guess['value'], 'confidence' => $guess['confidence'], 'value' => $value, 'variflow' => $guess['variflow'] ?? []];
                }
            }
        }

        // 2. Aliases need a classified target; drop those that don't have one, until stable.
        do {
            $dropped = false;
            foreach ($drafts as $name => $draft) {
                if (isset($draft['alias']) && $this->finalType($drafts, $name) === null) {
                    $unclassified[] = $this->unclassified($name, $draft['value'], sprintf('refers to %s, which isn\'t imported as a token', $draft['alias']), ':root');
                    unset($drafts[$name]);
                    $dropped = true;
                }
            }
        } while ($dropped);

        // 3. Names.
        $names = $this->suggestNames(array_keys($drafts), $prefix, $notes);

        $tokens = [];
        foreach ($drafts as $name => $draft) {
            if (isset($draft['alias'])) {
                $tokens[] = new DraftToken($name, $draft['value'], $names[$name], $this->finalType($drafts, $name)->value, 'semantic', '{' . $names[$draft['alias']] . '}', [$draft['alias']], 'high');
            } else {
                $tokens[] = new DraftToken($name, $draft['value'], $names[$name], $draft['type']->value, 'primitive', $draft['dtcg'], [], $draft['confidence'], $draft['variflow']);
                if (isset($draft['variflow']['linear'])) {
                    $notes[] = sprintf('%s is a linear() easing, which has no cubic-bezier() equivalent. It was imported as the nearest fit, cubic-bezier(%s), and the original linear() is kept, so the token compiles back to it unchanged.', $name, implode(', ', array_map([ValueSerializer::class, 'number'], $draft['dtcg'])));
                }
            }
        }

        // 4. Schemes: overrides of imported tokens only.
        $schemeOut = [];
        ksort($schemes, SORT_STRING);
        foreach ($schemes as $scheme => $props) {
            foreach ($props as $name => $value) {
                $context = sprintf('scheme "%s"', $scheme);
                if (! isset($drafts[$name])) {
                    $unclassified[] = $this->unclassified($name, $value, isset($base[$name]) ? 'its base value isn\'t imported' : 'only set in a scheme, with no base value', $context);
                    continue;
                }
                $type = $this->finalType($drafts, $name);
                if (preg_match('/^var\(\s*(--[\w-]+)\s*(?:,.*)?\)$/s', $value, $m) === 1) {
                    if (isset($drafts[$m[1]]) && $this->finalType($drafts, $m[1]) === $type) {
                        $schemeOut[$scheme][$names[$name]] = '{' . $names[$m[1]] . '}';
                    } else {
                        $unclassified[] = $this->unclassified($name, $value, sprintf('refers to %s, which isn\'t an imported %s token', $m[1], $type?->value), $context);
                    }
                    continue;
                }
                $guess = str_contains($value, 'var(') ? ['reason' => 'an expression built from other variables'] : $this->guesser->guess($name, $value);
                if (isset($guess['reason']) || $guess['type'] !== $type) {
                    $unclassified[] = $this->unclassified($name, $value, $guess['reason'] ?? sprintf('looks like a %s, but the base token is a %s', $guess['type']->value, $type?->value), $context);
                    continue;
                }
                $schemeOut[$scheme][$names[$name]] = $guess['value'];
            }
        }

        return new ImportDraft($tokens, $schemeOut, $unclassified, $prefix, $notes);
    }

    /**
     * Where a declaration sits: ['base', null], ['scheme', name] or ['other', reason].
     *
     * @param list<string> $selectors
     * @param list<string> $atRules
     * @return array{0: string, 1: ?string}
     */
    private function context(array $selectors, array $atRules): array
    {
        $mediaScheme = null;
        foreach ($atRules as $rule) {
            if (preg_match('/^@media\b/i', $rule) !== 1) {
                continue;
            }
            if (preg_match('/prefers-color-scheme\s*:\s*(dark|light)/i', $rule, $m) === 1 && preg_match('/\band\b|,/i', preg_replace('/\(prefers-color-scheme\s*:\s*\w+\)/i', '', $rule)) !== 1) {
                $mediaScheme = strtolower($m[1]);
            } else {
                return ['other', sprintf('inside %s, which a token file can\'t express', $rule)];
            }
        }

        $isBase = false;
        $scheme = null;
        foreach ($selectors as $selector) {
            $lower = strtolower($selector);
            if (in_array($lower, self::BASE_SELECTORS, true)) {
                $isBase = true;
            } elseif (($name = self::schemeFromSelector($lower)) !== null) {
                $scheme ??= $name;
            }
        }

        if ($isBase) {
            return $mediaScheme === null ? ['base', null] : ['scheme', $mediaScheme];
        }
        if ($scheme !== null) {
            return ['scheme', $scheme];
        }

        return ['other', sprintf('set on %s, not on :root', implode(', ', $selectors))];
    }

    /** "dark" from [data-theme="dark"], [data-bs-theme=dark], .dark, .theme-dark, .dark-mode, html.dark, :root[data-theme=dark]. */
    public static function schemeFromSelector(string $selector): ?string
    {
        $selector = (string) preg_replace('/^(:root|html|body)(?=[.\[])/', '', trim($selector));
        if (preg_match('/^\[data-[\w-]*(?:theme|scheme|mode)\s*=\s*["\']?([\w-]+)["\']?\s*\]$/', $selector, $m) === 1) {
            return strtolower($m[1]);
        }
        if (preg_match('/^\.(?:theme-([\w-]+)|([\w-]+)-(?:theme|mode)|(dark|light))$/', $selector, $m) === 1) {
            return strtolower($m[1] ?: ($m[2] ?: $m[3]));
        }

        return null;
    }

    /**
     * The type an alias ends at, or null if its chain doesn't end at a classified literal.
     *
     * @param array<string, array<string, mixed>> $drafts
     */
    private function finalType(array $drafts, string $name): ?TokenType
    {
        $seen = [];
        while (isset($drafts[$name]['alias'])) {
            if (isset($seen[$name])) {
                return null;
            }
            $seen[$name] = true;
            $name = $drafts[$name]['alias'];
        }

        return $drafts[$name]['type'] ?? null;
    }

    /** @param list<string> $names */
    private function sharedPrefix(array $names): ?string
    {
        if (count($names) < 2) {
            return null;
        }
        $counts = [];
        foreach ($names as $name) {
            $parts = explode('-', ltrim($name, '-'), 2);
            if (count($parts) === 2 && $parts[1] !== '') {
                $counts[strtolower($parts[0]) . '-'] = ($counts[strtolower($parts[0]) . '-'] ?? 0) + 1;
            }
        }
        arsort($counts);
        $best = array_key_first($counts);

        return $best !== null && $counts[$best] / count($names) >= 0.6 && ! in_array(rtrim($best, '-'), self::CATEGORIES, true) ? $best : null;
    }

    /**
     * @param list<string> $originals
     * @param list<string> $notes
     * @return array<string, string> original => suggested name
     */
    private function suggestNames(array $originals, ?string $prefix, array &$notes): array
    {
        $names = [];
        foreach ($originals as $original) {
            $names[$original] = self::nameFor($original, $prefix);
        }

        // A name can't be both a token and a group: "link" next to "link.hover" becomes "link.default".
        $all = array_values($names);
        foreach ($names as $original => $name) {
            foreach ($all as $other) {
                if (str_starts_with($other, $name . '.')) {
                    $notes[] = sprintf('%s became "%s.default" because "%s" is also a group.', $original, $name, $name);
                    $names[$original] = $name . '.default';
                    break;
                }
            }
        }

        // Same name or same CSS name: add -2, -3, …
        $taken = [];
        foreach ($names as $original => $name) {
            $candidate = $name;
            for ($n = 2; isset($taken[Naming::cssName($candidate, 'vf')]); $n++) {
                $candidate = $name . '-' . $n;
            }
            if ($candidate !== $name) {
                $notes[] = sprintf('%s became "%s" because "%s" was already taken.', $original, $candidate, $name);
            }
            $taken[Naming::cssName($candidate, 'vf')] = true;
            $names[$original] = $candidate;
        }

        return $names;
    }

    /**
     * The token name a property suggests on its own: the shared prefix is stripped and the first
     * category segment moves to the front ("--brand-color-x" → "color.brand.x"). Collisions are
     * handled by the caller.
     */
    public static function nameFor(string $original, ?string $prefix): string
    {
        $base = strtolower(ltrim($original, '-'));
        if ($prefix !== null && str_starts_with($base, $prefix)) {
            $base = substr($base, strlen($prefix));
        }
        $segments = array_values(array_filter(array_map(
            fn ($s) => ltrim($s, '_'),
            explode('-', (string) preg_replace('/[^a-z0-9_-]+/', '-', $base)),
        ), fn ($s) => $s !== ''));
        if ($segments === []) {
            $segments = ['token'];
        }
        foreach ($segments as $i => $segment) {
            if ($i > 0 && in_array($segment, self::CATEGORIES, true)) {
                array_splice($segments, $i, 1);
                array_unshift($segments, $segment);
                break;
            }
            if ($i === 0 && in_array($segment, self::CATEGORIES, true)) {
                break;
            }
        }

        return implode('.', $segments);
    }

    /** The first transition's easing as written ("ease-in-out"), for a split part's raw value. */
    private function easingText(string $value): string
    {
        foreach (preg_split('/\s+(?![^(]*\))/', trim(CssTokenizer::splitTopLevel($value, ',')[0] ?? '')) ?: [] as $word) {
            if ($this->guesser->easing($word) !== null) {
                return $word;
            }
        }

        return $value;
    }

    /** @return array{original: string, value: string, reason: string, context: string} */
    private function unclassified(string $name, string $value, string $reason, string $context): array
    {
        return ['original' => $name, 'value' => $value, 'reason' => $reason, 'context' => $context];
    }

    /**
     * @param list<string> $selectors
     * @param list<string> $atRules
     */
    private function describe(array $selectors, array $atRules): string
    {
        return trim(implode(' ', $atRules) . ' ' . implode(', ', $selectors));
    }
}
