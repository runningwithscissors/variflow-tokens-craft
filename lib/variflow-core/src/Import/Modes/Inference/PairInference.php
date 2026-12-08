<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

use BisonDigital\Variflow\Core\Change\JsonPrinter;
use BisonDigital\Variflow\Core\Contrast\ContrastChecker;
use BisonDigital\Variflow\Core\Contrast\ContrastResult;
use BisonDigital\Variflow\Core\Model\ContrastPair;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Variflow;

/**
 * Contrast pairs from naming conventions, checked in every scheme with Variflow's contrast code.
 *
 * - An "on-X" colour sits on X, and on X's state shades (X-hover, X-pressed): rule text.
 * - Text colours (text, fg, foreground, content, icon) and status colours (success, danger, …) sit
 *   on each surface (surface, background, bg, canvas, container, fill) of the same family: the
 *   path before the role word ("color" in color.text.default). Inverse sits on inverse only.
 * - Borders, dividers and focus rings sit on those surfaces too: rule ui. A border (border, divider,
 *   stroke; not a focus ring) is never paired with a background it outlines: one in its own group
 *   (component.card.border and component.card.background, and that background's hover and pressed
 *   shades; not a whole-palette group such as color), or one it takes its colour from (a border that is {color.action.primary} and a
 *   surface that is color.action.primary or refers to it). Those are listed, not paired.
 * - An action colour (action, primary, brand, accent…) that has an on-X colour is a fill: it pairs
 *   with the default surface, rule ui. One without is used as a text colour: rule text, on each
 *   surface.
 *
 * At most CAP surfaces per foreground, the closest names first. Only colours in every scheme are
 * kept. A failing pair is kept and flagged: that's the finding.
 */
final class PairInference
{
    /**
     * Surfaces per foreground. Design systems name 3 to 5 surfaces (default, raised, sunken, tint,
     * overlay); 6 keeps all of them with a little room, and keeps a palette with many "bg" tokens
     * from flooding the list.
     */
    public const CAP = 6;

    private const FG = ['text', 'fg', 'foreground', 'content', 'icon', 'icons'];
    private const BG = ['surface', 'surfaces', 'background', 'backgrounds', 'bg', 'canvas', 'container', 'fill'];
    private const UI = ['border', 'borders', 'divider', 'dividers', 'focus', 'ring', 'stroke'];
    /** Group names that hold a whole palette, not one thing's colours: color.border and color.background aren't a card's. */
    private const ROOTS = ['', 'color', 'colors', 'colour', 'colours', 'theme', 'semantic'];
    /** The UI words that outline a surface (a focus ring is drawn beside it, so it's checked against it). */
    private const OUTLINE = ['border', 'borders', 'divider', 'dividers', 'stroke'];
    private const STATUS = ['feedback', 'status', 'success', 'warning', 'danger', 'error', 'info', 'critical', 'positive', 'negative', 'caution', 'notice'];
    private const ACTION = ['action', 'actions', 'primary', 'secondary', 'tertiary', 'brand', 'accent', 'interactive', 'cta'];
    private const DEFAULTS = ['default', 'base', 'page', 'primary', 'canvas', 'main'];
    private const STATE_PAIRS = ['hover', 'pressed', 'active', 'focus'];

    public function __construct(private readonly Variflow $core)
    {
    }

    /**
     * The role a name's words give it.
     *
     * @return array{role: string, index: int, on?: string}|null role: on, fg, bg, ui, status, action
     */
    public static function roleOf(string $name): ?array
    {
        $segments = explode('.', $name);
        if (preg_match('/^\d+$/', (string) end($segments)) === 1) {
            return null; // a palette step
        }
        foreach ($segments as $i => $segment) {
            if (preg_match('/^on[-_](.+)$/i', $segment, $m) === 1 || preg_match('/^on([A-Z].*)$/', $segment, $m) === 1) {
                return ['role' => 'on', 'index' => $i, 'on' => $m[1]];
            }
        }
        foreach (['fg' => self::FG, 'bg' => self::BG, 'ui' => self::UI, 'status' => self::STATUS, 'action' => self::ACTION] as $role => $words) {
            foreach ($segments as $i => $segment) {
                foreach (self::parts($segment) as $part) {
                    if (in_array($part, $words, true)) {
                        return ['role' => $role, 'index' => $i];
                    }
                }
            }
        }

        return null;
    }

    /** @return list<string> "link-hover" → [link, hover]; "focusRing" → [focus, ring] */
    private static function parts(string $segment): array
    {
        $s = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $segment));

        return array_values(array_filter(preg_split('/[-_]/', $s) ?: []));
    }

    private static function family(string $name, int $index): string
    {
        return implode('.', array_slice(explode('.', $name), 0, $index));
    }

    private static function inverse(string $name): bool
    {
        return preg_match('/invers/i', $name) === 1;
    }

    private static function isState(string $name): bool
    {
        $state = DeriveInference::stateOf($name);

        return $state !== null && in_array($state['state'], self::STATE_PAIRS, true);
    }

    /**
     * @param list<string> $primitive tokens tier inference puts in a primitive collection, never paired
     * @return array{proposals: list<Proposal>, notInferred: list<array{kind: string, target: string, reason: string}>}
     */
    public function run(Draft $draft, array $primitive = []): array
    {
        $names = $draft->names();
        $skipNames = array_fill_keys($primitive, true);
        $roles = [];
        foreach ($names as $name) {
            if (isset($skipNames[$name]) || ! self::colorType($draft, $name)) {
                continue;
            }
            $role = self::roleOf($name);
            if ($role !== null) {
                $roles[$name] = $role;
            }
        }
        $bgs = array_keys(array_filter($roles, fn ($r) => $r['role'] === 'bg'));

        $candidates = []; // key => [fg, bg, rule, reason]
        $notInferred = [];
        $add = function (string $fg, string $bg, string $rule, string $reason) use (&$candidates): void {
            $key = $fg . '|' . $bg;
            $candidates[$key] ??= ['fg' => $fg, 'bg' => $bg, 'rule' => $rule, 'reason' => $reason];
        };

        // on-X sits on X and its state shades.
        $hasOn = [];
        foreach ($roles as $fg => $role) {
            if ($role['role'] !== 'on') {
                continue;
            }
            $x = $this->findOn($draft, $fg, $role, $names);
            if ($x === null) {
                $notInferred[] = ['kind' => InferenceOptions::PAIR, 'target' => $fg, 'reason' => sprintf('There\'s no "%s" colour for it to sit on.', $role['on'])];
                continue;
            }
            $hasOn[$x] = true;
            $add($fg, $x, ContrastPair::RULE_TEXT, sprintf('%s sits on %s.', self::last($fg), self::last($x)));
            foreach ($names as $other) {
                if ($other !== $x && self::isState($other) && DeriveInference::baseOf($draft, $other) === $x) {
                    $add($fg, $other, ContrastPair::RULE_TEXT, sprintf('%s sits on %s, %s\'s %s shade.', self::last($fg), self::last($other), self::last($x), DeriveInference::stateOf($other)['state'] ?? 'state'));
                }
            }
        }

        // Foregrounds on surfaces.
        foreach ($roles as $fg => $role) {
            $rule = null;
            $why = '';
            if (in_array($role['role'], ['fg', 'status'], true)) {
                $rule = ContrastPair::RULE_TEXT;
                $why = $role['role'] === 'fg' ? 'a text colour' : 'a status colour, used as text';
            } elseif ($role['role'] === 'ui') {
                $rule = ContrastPair::RULE_UI;
                $why = 'a border or focus colour';
            } elseif ($role['role'] === 'action' && ! self::isState($fg)) {
                if (isset($hasOn[$fg])) {
                    $surface = $this->defaultSurface($fg, $role, $bgs, $roles);
                    if ($surface !== null) {
                        $add($fg, $surface, ContrastPair::RULE_UI, sprintf('%s is a fill (it has an on- colour), so it needs 3:1 against the default surface %s.', self::last($fg), self::last($surface)));
                    }
                    continue;
                }
                $rule = ContrastPair::RULE_TEXT;
                $why = 'an action colour with no on- colour, so it\'s used as text';
            }
            if ($rule === null) {
                continue;
            }
            [$surfaces, $scope] = $this->surfacesFor($fg, $role, $bgs, $roles);
            if ($role['role'] === 'ui' && self::isOutline($fg, $role)) {
                $own = array_values(array_filter($surfaces, fn ($bg) => $this->outlines($draft, $fg, $bg)));
                if ($own !== []) {
                    $surfaces = array_values(array_diff($surfaces, $own));
                    $notInferred[] = ['kind' => InferenceOptions::PAIR, 'target' => $fg, 'reason' => sprintf('Not paired with %s: a border outlines its own background, so contrast against it isn\'t what makes it visible.', implode(', ', $own))];
                }
            }
            foreach (array_slice($surfaces, 0, self::CAP) as $bg) {
                $add($fg, $bg, $rule, sprintf('%s is %s; %s is a surface in %s.', self::last($fg), $why, self::last($bg), $scope));
            }
            if (count($surfaces) > self::CAP) {
                $notInferred[] = ['kind' => InferenceOptions::PAIR, 'target' => $fg, 'reason' => sprintf('Paired with the %d closest surfaces only; left out: %s.', self::CAP, implode(', ', array_slice($surfaces, self::CAP)))];
            }
        }

        // Kept: colours in every scheme, present in every mode.
        $kept = [];
        foreach ($candidates as $key => $c) {
            $missing = array_unique([...$draft->missingIn($c['fg']), ...$draft->missingIn($c['bg'])]);
            if (! $draft->isColor($c['fg']) || ! $draft->isColor($c['bg'])) {
                $notInferred[] = ['kind' => InferenceOptions::PAIR, 'target' => $key, 'reason' => 'One of the two isn\'t a colour in every mode.'];
            } elseif ($missing !== []) {
                $notInferred[] = ['kind' => InferenceOptions::PAIR, 'target' => $key, 'reason' => sprintf('One of the two isn\'t in every mode (not in %s).', implode(', ', $missing))];
            } else {
                $kept[$key] = $c;
            }
        }

        return ['proposals' => $this->checked($draft, $kept), 'notInferred' => $notInferred];
    }

    /** A border, divider or stroke (not a focus ring), by the word that gave it its role. */
    private static function isOutline(string $name, array $role): bool
    {
        $segment = explode('.', $name)[$role['index']] ?? '';

        return array_intersect(self::parts($segment), self::OUTLINE) !== [] && array_intersect(self::parts($segment), ['focus', 'ring']) === [];
    }

    /**
     * Whether a border outlines this background: it's in the border's own group (a component's
     * border and background), or the two take their colour from the same token in every scheme
     * (a filled button whose border is its fill).
     */
    private function outlines(Draft $draft, string $border, string $bg): bool
    {
        $parent = self::parentOf($border);
        if ($parent === self::parentOf($bg) && ! in_array(strtolower($parent), self::ROOTS, true)) {
            return true;
        }
        foreach ($draft->schemes as $scheme) {
            $b = self::target($draft->raw($border, $scheme)) ?? $border;
            $s = self::target($draft->raw($bg, $scheme)) ?? $bg;
            if ($b !== $s && $b !== $bg) {
                return false;
            }
        }

        return true;
    }

    private static function target(mixed $raw): ?string
    {
        return Draft::isReference($raw) ? Reference::aliasTarget($raw) : null;
    }

    private static function colorType(Draft $draft, string $name): bool
    {
        $type = $draft->set->get($name)?->type;

        return $type === null || $type->value === 'color';
    }

    /** The last two segments, enough to tell tokens apart in a reason. */
    private static function last(string $name): string
    {
        return implode('.', array_slice(explode('.', $name), -2));
    }

    /** The token an on-X colour sits on: X beside it, else the closest token named X. */
    private function findOn(Draft $draft, string $fg, array $role, array $names): ?string
    {
        $segments = explode('.', $fg);
        $x = $role['on'];
        $parent = array_slice($segments, 0, $role['index']);
        $sibling = implode('.', [...$parent, $x]);
        foreach ([$sibling, implode('.', [...$parent, lcfirst($x)]), implode('.', [...$parent, strtolower($x)])] as $try) {
            if ($try !== $fg && $draft->set->has($try) && $draft->isColor($try)) {
                return $try;
            }
        }
        $best = null;
        $bestScore = -1;
        $tie = false;
        foreach ($names as $name) {
            $last = explode('.', $name);
            if ($name === $fg || strtolower((string) end($last)) !== strtolower($x) || ! $draft->isColor($name)) {
                continue;
            }
            $score = self::common($fg, $name);
            if ($score > $bestScore) {
                [$best, $bestScore, $tie] = [$name, $score, false];
            } elseif ($score === $bestScore) {
                $tie = true;
            }
        }

        return $tie ? null : $best;
    }

    /**
     * The surfaces of the foreground's family (else of the nearest family above it that has any),
     * closest first, inverse matched to inverse.
     *
     * @param list<string> $bgs
     * @return array{0: list<string>, 1: string} surfaces, how they were chosen
     */
    private function surfacesFor(string $fg, array $role, array $bgs, array $roles): array
    {
        $family = self::family($fg, $role['index']);
        $inverse = self::inverse($fg);
        $pool = array_values(array_filter($bgs, fn ($bg) => self::inverse($bg) === $inverse && $bg !== $fg));
        $scope = $family === '' ? 'the same family' : "the {$family} family";
        $inFamily = array_values(array_filter($pool, fn ($bg) => self::family($bg, $roles[$bg]['index']) === $family));
        if ($inFamily === []) {
            $fam = $family;
            while ($inFamily === [] && $fam !== '') {
                $fam = str_contains($fam, '.') ? substr($fam, 0, (int) strrpos($fam, '.')) : '';
                $inFamily = array_values(array_filter($pool, fn ($bg) => self::family($bg, $roles[$bg]['index']) === $fam));
            }
            $scope = $fam === '' ? 'the top-level family' : "the {$fam} family, the closest with surfaces";
        }
        $order = array_flip($bgs);
        $fgLast = explode('.', $fg);
        $fgLast = (string) end($fgLast);
        usort($inFamily, function (string $a, string $b) use ($fg, $fgLast, $order): int {
            $pa = self::parentOf($a) === self::parentOf($fg) ? 1 : 0;
            $pb = self::parentOf($b) === self::parentOf($fg) ? 1 : 0;
            $la = explode('.', $a);
            $lb = explode('.', $b);
            $ma = end($la) === $fgLast ? 1 : 0;
            $mb = end($lb) === $fgLast ? 1 : 0;
            $da = in_array(end($la), self::DEFAULTS, true) ? 1 : 0;
            $db = in_array(end($lb), self::DEFAULTS, true) ? 1 : 0;

            return [$pb, self::common($fg, $b), $mb, $db, -$order[$b]] <=> [$pa, self::common($fg, $a), $ma, $da, -$order[$a]];
        });

        return [$inFamily, $scope];
    }

    private function defaultSurface(string $fg, array $role, array $bgs, array $roles): ?string
    {
        [$surfaces] = $this->surfacesFor($fg, $role, $bgs, $roles);
        foreach ($surfaces as $bg) {
            $last = explode('.', $bg);
            if (in_array(end($last), self::DEFAULTS, true)) {
                return $bg;
            }
        }

        return $surfaces[0] ?? null;
    }

    private static function parentOf(string $name): string
    {
        return str_contains($name, '.') ? substr($name, 0, (int) strrpos($name, '.')) : '';
    }

    /** Leading segments two names share. */
    private static function common(string $a, string $b): int
    {
        $sa = explode('.', $a);
        $sb = explode('.', $b);
        $n = 0;
        while ($n < count($sa) && $n < count($sb) && $sa[$n] === $sb[$n]) {
            $n++;
        }

        return $n;
    }

    /**
     * Each pair's worst ratio and scheme, with Variflow's contrast checker.
     *
     * @param array<string, array{fg: string, bg: string, rule: string, reason: string}> $kept
     * @return list<Proposal>
     */
    private function checked(Draft $draft, array $kept): array
    {
        if ($kept === []) {
            return [];
        }
        $doc = json_decode((string) json_encode($draft->doc, JSON_PRESERVE_ZERO_FRACTION), false);
        $doc->{'$extensions'} ??= new \stdClass();
        $doc->{'$extensions'}->variflow ??= new \stdClass();
        $doc->{'$extensions'}->variflow->contrastPairs = array_values(array_map(fn ($c) => (object) ['fg' => $c['fg'], 'bg' => $c['bg'], 'rule' => $c['rule']], $kept));
        $set = $this->core->load(JsonPrinter::pretty($doc));
        $results = [];
        foreach ((new ContrastChecker())->check($set) as $r) {
            $results[$r->pair->fg . '|' . $r->pair->bg][] = $r;
        }

        $out = [];
        foreach ($kept as $key => $c) {
            $worst = null;
            $pass = true;
            foreach ($results[$key] ?? [] as $r) {
                /** @var ContrastResult $r */
                if ($r->ratio === null) {
                    $pass = false;
                    continue;
                }
                $pass = $pass && $r->passes();
                if ($worst === null || $r->ratio < $worst->ratio) {
                    $worst = $r;
                }
            }
            $out[] = new Proposal(InferenceOptions::PAIR, $key, ['fg' => $c['fg'], 'bg' => $c['bg'], 'rule' => $c['rule']], $c['reason'], [
                'ratio' => $worst?->ratio,
                'required' => ContrastChecker::required($c['rule']),
                'scheme' => $worst === null ? null : $draft->label($worst->scheme),
                'pass' => $pass && $worst !== null,
            ]);
        }

        return $out;
    }
}
