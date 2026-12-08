<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

use BisonDigital\Variflow\Core\Model\Value\Color;

/**
 * Hover, pressed and other state shades that a design tool exported as plain values become
 * derive rules again, when one rule reproduces them from their base colour in every scheme.
 *
 * Candidates are found by name only: a colour whose last segment is a state word ("hover",
 * "pressed", …) or ends in one ("primary-hover"), with a base colour beside or above it. The
 * fit is the simplest that works: one keyword target (black, white, transparent) in every
 * scheme, else a per-scheme target (black in some schemes, white in others) held by one token,
 * color.mix.target, which is reused when the export has it. Amounts that differ between
 * schemes, and anything off by more than DeriveFit::THRESHOLD, are listed instead.
 */
final class DeriveInference
{
    public const STATES = ['hover', 'pressed', 'active', 'focus', 'subtle', 'muted', 'strong', 'emphasis'];
    public const MIX_TARGET = 'color.mix.target';
    /** Siblings a state token named only by its state ("button.background.hover") can derive from. */
    private const BASE_SIBLINGS = ['default', 'base', 'rest', 'DEFAULT', 'normal'];

    /**
     * The state a token's name ends in, and the stem before it: "primary-hover" → [hover, primary],
     * "hover" → [hover, null], "primaryHover" → [hover, primary].
     *
     * @return array{state: string, stem: ?string}|null
     */
    public static function stateOf(string $name): ?array
    {
        $segments = explode('.', $name);
        $last = (string) end($segments);
        $states = implode('|', self::STATES);
        if (in_array(strtolower($last), self::STATES, true)) {
            return ['state' => strtolower($last), 'stem' => null];
        }
        if (preg_match('/^(.+?)[-_](' . $states . ')$/i', $last, $m) === 1) {
            return ['state' => strtolower($m[2]), 'stem' => $m[1]];
        }
        if (preg_match('/^([a-z][a-z0-9]*)(' . implode('|', array_map('ucfirst', self::STATES)) . ')$/', $last, $m) === 1) {
            return ['state' => strtolower($m[2]), 'stem' => $m[1]];
        }

        return null;
    }

    /**
     * Where a state token's base colour would be, in the order looked for: the stem as a sibling
     * ("primary-hover" → "primary"), else the parent token, else a "default" or "base" sibling.
     *
     * @return list<string>
     */
    public static function baseNames(string $name): array
    {
        $state = self::stateOf($name);
        if ($state === null) {
            return [];
        }
        $segments = explode('.', $name);
        array_pop($segments);
        $parent = implode('.', $segments);
        if ($state['stem'] !== null) {
            return [$parent === '' ? $state['stem'] : $parent . '.' . $state['stem']];
        }
        $out = [];
        if ($parent !== '') {
            $out[] = $parent;
        }
        foreach (self::BASE_SIBLINGS as $sibling) {
            $out[] = $parent === '' ? $sibling : $parent . '.' . $sibling;
        }

        return $out;
    }

    /** The base token a state token derives from, when the draft has one. */
    public static function baseOf(Draft $draft, string $name): ?string
    {
        foreach (self::baseNames($name) as $candidate) {
            if ($candidate !== $name && $draft->set->has($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array{proposals: list<Proposal>, notInferred: list<array{kind: string, target: string, reason: string}>, mixTarget: ?array{name: string, created: bool, assignment: array<string, string>}}
     */
    public function run(Draft $draft): array
    {
        $proposals = [];
        $notInferred = [];
        $free = [];
        $existingTarget = $draft->set->has(self::MIX_TARGET) ? $draft->colors(self::MIX_TARGET) : null;
        $multi = count($draft->schemes) > 1;

        foreach ($draft->names() as $name) {
            if (self::stateOf($name) === null || $draft->meta($name, 'derive') !== null || $draft->set->get($name)?->derive !== null) {
                continue;
            }
            $values = $draft->colors($name);
            if ($values === null) {
                continue;
            }
            $skip = function (string $reason) use (&$notInferred, $name): void {
                $notInferred[] = ['kind' => InferenceOptions::DERIVE, 'target' => $name, 'reason' => $reason];
            };
            // A reference is a palette choice, not a derived shade: it stays one, and isn't an edge case.
            $refs = $draft->referenceIn($name);
            if ($refs === 'all') {
                continue;
            }
            if ($refs === 'some') {
                $skip('It refers to another token in some modes and has a plain value in others.');
                continue;
            }
            $base = self::baseOf($draft, $name);
            if ($base === null) {
                $skip(sprintf('No base colour: there\'s no %s.', implode(' or ', array_slice(self::baseNames($name), 0, 3))));
                continue;
            }
            $bases = $draft->colors($base);
            if ($bases === null) {
                $skip(sprintf('Its base, %s, isn\'t a colour in every mode.', $base));
                continue;
            }
            $missing = array_unique([...$draft->missingIn($name), ...$draft->missingIn($base)]);
            if ($missing !== []) {
                $skip(sprintf('It or %s isn\'t in every mode (not in %s).', $base, implode(', ', $missing)));
                continue;
            }
            $same = true;
            foreach ($values as $scheme => $value) {
                $same = $same && DeriveFit::distance($bases[$scheme], $value) < 0.05;
            }
            if ($same) {
                $skip(sprintf('It\'s the same colour as %s in every mode.', $base));
                continue;
            }

            $fixed = DeriveFit::fixed($bases, $values);
            if ($fixed['worst'] <= DeriveFit::THRESHOLD) {
                $proposals[] = $this->proposal($draft, $name, $base, $fixed['target'], $fixed, null);
                continue;
            }
            if ($multi && $existingTarget !== null) {
                $fit = DeriveFit::fit($bases, $values, $existingTarget);
                if ($fit['worst'] <= DeriveFit::THRESHOLD) {
                    $proposals[] = $this->proposal($draft, $name, $base, '{' . self::MIX_TARGET . '}', $fit, null);
                    continue;
                }
            } elseif ($multi) {
                $fit = DeriveFit::perScheme($bases, $values);
                if ($fit['worst'] <= DeriveFit::THRESHOLD) {
                    $free[$name] = ['base' => $base, 'fit' => $fit, 'bases' => $bases, 'values' => $values];
                    continue;
                }
            }
            $skip($this->whyNot($draft, $bases, $values, $base, $fixed));
        }

        // One mix target token serves every per-scheme rule: the assignment most of them need.
        $mixTarget = null;
        if ($free !== []) {
            $votes = [];
            foreach ($free as $f) {
                $key = (string) json_encode($f['fit']['assignment']);
                $votes[$key] = ($votes[$key] ?? 0) + 1;
            }
            arsort($votes);
            $assignment = json_decode((string) array_key_first($votes), true);
            $targets = [];
            foreach ($assignment as $scheme => $keyword) {
                $targets[$scheme] = DeriveFit::target($keyword);
            }
            $canCreate = ! $draft->set->has('color') && ! $draft->set->has('color.mix');
            foreach ($free as $name => $f) {
                $fit = $f['fit']['assignment'] === $assignment ? $f['fit'] : DeriveFit::fit($f['bases'], $f['values'], $targets);
                if ($canCreate && $fit['worst'] <= DeriveFit::THRESHOLD) {
                    $proposals[] = $this->proposal($draft, $name, $f['base'], '{' . self::MIX_TARGET . '}', $fit, $assignment);
                    $mixTarget = ['name' => self::MIX_TARGET, 'created' => true, 'assignment' => $assignment];
                } else {
                    $notInferred[] = ['kind' => InferenceOptions::DERIVE, 'target' => $name, 'reason' => $canCreate
                        ? sprintf('It needs black and white in different modes from the other state colours, and one %s serves them all (closest: ΔE %.1f).', self::MIX_TARGET, $fit['worst'])
                        : sprintf('It needs a per-scheme mix target, and %s can\'t be added beside an existing token.', self::MIX_TARGET)];
                }
            }
        }
        if ($mixTarget === null && $existingTarget !== null) {
            foreach ($proposals as $p) {
                if (($p->value['mix'] ?? null) === '{' . self::MIX_TARGET . '}') {
                    $mixTarget = ['name' => self::MIX_TARGET, 'created' => false, 'assignment' => []];
                    break;
                }
            }
        }
        // Keep the document order.
        $order = array_flip($draft->names());
        usort($proposals, fn (Proposal $a, Proposal $b) => ($order[$a->target] ?? 0) <=> ($order[$b->target] ?? 0));

        return ['proposals' => $proposals, 'notInferred' => $notInferred, 'mixTarget' => $mixTarget];
    }

    /**
     * @param array{amount: int, space: string, worst: float} $fit
     * @param ?array<string, string> $assignment scheme => black|white, for a mix target inference adds
     */
    private function proposal(Draft $draft, string $name, string $base, string $mix, array $fit, ?array $assignment): Proposal
    {
        $amount = $fit['amount'] / 100;
        $toward = match (true) {
            $mix === 'transparent' => 'toward transparent',
            in_array($mix, DeriveFit::TARGETS, true) => 'toward ' . $mix,
            $assignment !== null => sprintf('toward %s (%s)', self::MIX_TARGET, $this->describe($draft, $assignment)),
            default => sprintf('toward %s', self::MIX_TARGET),
        };
        $reason = sprintf('%d%% of the way from %s %s in every mode, in %s, ΔE ≤ %.1f.', $fit['amount'], $base, $toward, $fit['space'], max(0.1, ceil($fit['worst'] * 10) / 10));
        if ($mix === 'transparent') {
            $reason = sprintf('%s at %d%% opacity in every mode (%d%% toward transparent, in %s), ΔE ≤ %.1f.', $base, 100 - $fit['amount'], $fit['amount'], $fit['space'], max(0.1, ceil($fit['worst'] * 10) / 10));
        }

        return new Proposal(
            InferenceOptions::DERIVE,
            $name,
            ['from' => $base, 'mix' => $mix, 'amount' => $amount, 'space' => $fit['space']],
            $reason,
            [
                'formula' => sprintf('color-mix(in %s, {%s}, %s %d%%)', $fit['space'], $base, $mix, $fit['amount']),
                'deltaE' => round($fit['worst'], 2),
            ],
        );
    }

    /** @param array<string, string> $assignment */
    private function describe(Draft $draft, array $assignment): string
    {
        $by = [];
        foreach ($assignment as $scheme => $keyword) {
            $by[$keyword][] = $draft->label($scheme === '' ? null : $scheme);
        }
        $parts = [];
        foreach ($by as $keyword => $schemes) {
            $parts[] = $keyword . ' in ' . implode(', ', $schemes);
        }

        return implode('; ', $parts);
    }

    /**
     * @param array<string, Color> $bases
     * @param array<string, Color> $values
     * @param array{amount: int, space: string, worst: float, target: string} $fixed
     */
    private function whyNot(Draft $draft, array $bases, array $values, string $base, array $fixed): string
    {
        $each = DeriveFit::eachScheme($bases, $values);
        $fitsAlone = array_filter($each, fn ($f) => $f['worst'] <= DeriveFit::THRESHOLD);
        $amounts = array_unique(array_column($each, 'amount'));
        if (count($values) > 1 && count($fitsAlone) === count($each) && count($amounts) > 1) {
            $parts = [];
            foreach ($each as $scheme => $f) {
                $parts[] = sprintf('%d%% toward %s in %s', $f['amount'], $f['target'], $draft->label($scheme === '' ? null : $scheme));
            }

            return sprintf('The amount differs between modes (%s), so no one rule from %s reproduces it.', implode(', ', $parts), $base);
        }

        return sprintf('No mix of %s toward black, white, transparent or a per-scheme target reproduces it within ΔE %.1f (closest: %d%% toward %s in %s, ΔE %.1f).', $base, DeriveFit::THRESHOLD, $fixed['amount'], $fixed['target'], $fixed['space'], $fixed['worst']);
    }
}
