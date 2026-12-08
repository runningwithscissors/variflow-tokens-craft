<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

/**
 * A build's tokens as a Tailwind CSS v4 theme: one `@theme inline` block whose variables point at
 * Variflow's, so `bg-action-primary`, `p-md` or `text-lg` follow schemes, variants and rebuilds.
 * Written beside the build when a site sets a Tailwind file; the site's stylesheet imports it
 * after Tailwind.
 *
 * Pure: give it a manifest (the build's tokens.<hash>.json). The output has no build hash, so it
 * only changes when tokens are added, renamed or removed: a new value needs no Tailwind rebuild.
 *
 * Which Tailwind namespace a token goes in comes from its type and the start of its name:
 *
 *   color                                     --color-*        color.action.primary → --color-action-primary
 *   dimension space.* / spacing.*             --spacing-*
 *   dimension font.size.* / font-size.* / …   --text-*
 *   dimension radius.* / border.radius.* / …  --radius-*
 *   dimension breakpoint.* / screen.*         --breakpoint-*   (the value itself: media queries can't use var())
 *   dimension container.* / grid.container.*  --container-*
 *   dimension letter-spacing.* / tracking.*   --tracking-*
 *   dimension blur.*                          --blur-*
 *   number    line-height.* / leading.*       --leading-*
 *   fontFamily                                --font-*
 *   fontWeight                                --font-weight-*
 *   shadow                                    --shadow-*
 *   cubicBezier                               --ease-*
 *   typography                                --text-* with --line-height, --font-weight and --letter-spacing
 *
 * The matched start is dropped (font.size.lg → --text-lg). Component-tier, hidden and skipped
 * tokens are left out; so is a token whose Tailwind name another token already took, with a note.
 *
 * With $replaceDefaults, each namespace that has tokens starts with `--<namespace>-*: initial`,
 * which removes Tailwind's own values there (bg-red-500, p-4 if spacing tokens exist), so only
 * tokens get utilities.
 */
final class TailwindTheme
{
    /** Name starts, longest first within a kind, and the namespace they go in. */
    private const DIMENSIONS = [
        ['spacing', ['space', 'spacing', 'spacer', 'spacers']],
        ['text', ['font.size', 'font-size', 'fontsize', 'typography.size', 'text.size', 'size.font', 'size.text']],
        ['radius', ['border.radius', 'border-radius', 'radius', 'radii', 'rounded', 'corner', 'corners']],
        ['breakpoint', ['breakpoint', 'breakpoints', 'screen', 'screens']],
        ['container', ['grid.container', 'size.container', 'container', 'containers']],
        ['tracking', ['font.letter-spacing', 'font.tracking', 'letter-spacing', 'letterspacing', 'tracking']],
        ['blur', ['blur']],
    ];

    private const NUMBERS = [
        ['leading', ['font.line-height', 'font.leading', 'line-height', 'lineheight', 'leading']],
    ];

    private const STRIP = [
        'color' => ['color', 'colors', 'colour', 'colours'],
        'font' => ['font.family', 'font-family', 'fontfamily', 'font.families', 'family', 'font'],
        'font-weight' => ['font.weight', 'font-weight', 'fontweight', 'weight'],
        'shadow' => ['box-shadow', 'shadow', 'shadows', 'elevation'],
        'ease' => ['motion.easing', 'motion.ease', 'transition.easing', 'easing', 'ease'],
        'text' => ['typography', 'type', 'text'],
    ];

    /** Typography field => Tailwind's sub-variable suffix on --text-<name>. */
    private const TYPOGRAPHY = [
        'fontSize' => '',
        'lineHeight' => '--line-height',
        'fontWeight' => '--font-weight',
        'letterSpacing' => '--letter-spacing',
    ];

    /** Namespaces in the order the file lists them. */
    private const ORDER = ['color', 'font', 'text', 'font-weight', 'tracking', 'leading', 'breakpoint', 'container', 'spacing', 'radius', 'shadow', 'blur', 'ease'];

    private const LENGTH = '/^-?\d*\.?\d+(px|rem|em)$/';

    /** @var list<string> */
    private array $notes = [];

    /** @param array<string, mixed> $manifest */
    public function __construct(private readonly array $manifest)
    {
    }

    /** The file's contents. */
    public function css(bool $replaceDefaults = false): string
    {
        $this->notes = [];
        $groups = array_fill_keys(self::ORDER, []);
        $taken = [];
        foreach ($this->tokens() as $token) {
            $declarations = $this->declarations($token);
            foreach ($declarations as [, $property]) {
                if (isset($taken[$property])) {
                    $this->notes[] = sprintf('%s left out: %s is already %s.', $token['name'], $property, $taken[$property]);
                    continue 2;
                }
            }
            foreach ($declarations as [$namespace, $property, $value]) {
                $taken[$property] = $token['name'];
                $groups[$namespace][$property] = $value;
            }
        }

        $lines = [
            '/*',
            ' * Variflow Tokens for Tailwind CSS v4. Written by every build: don\'t edit it.',
            ' *',
            ' * In your stylesheet, after Tailwind:',
            ' *   @import "tailwindcss";',
            ' *   @import "./variflow.css";   (this file, from wherever your stylesheet is)',
            ' *',
            ' * The utilities use Variflow\'s CSS variables, so pages load the Variflow stylesheet as well.',
            ' * Token values and schemes change without a Tailwind rebuild; this file changes only when',
            ' * tokens are added, renamed or removed.',
        ];
        foreach ($this->notes as $note) {
            $lines[] = ' * ' . $note;
        }
        $lines[] = ' */';
        $lines[] = '';

        $literal = [];
        $blocks = [];
        foreach ($groups as $namespace => $declarations) {
            if ($declarations === []) {
                continue;
            }
            $block = [];
            if ($replaceDefaults) {
                $block[] = '  --' . $namespace . '-*: initial;';
            }
            foreach ($declarations as $property => $value) {
                $block[] = '  ' . $property . ': ' . $value . ';';
            }
            if ($namespace === 'breakpoint') {
                $literal = $block;
            } else {
                $blocks[] = $block;
            }
        }
        $inline = [];
        foreach ($blocks as $i => $block) {
            $inline = [...$inline, ...($i === 0 ? [] : ['']), ...$block];
        }

        if ($inline === [] && $literal === []) {
            $lines[] = '/* No tokens map to a Tailwind namespace yet. */';
        }
        if ($inline !== []) {
            $lines[] = '@theme inline {';
            $lines = [...$lines, ...$inline];
            $lines[] = '}';
        }
        if ($literal !== []) {
            if ($inline !== []) {
                $lines[] = '';
            }
            $lines[] = '/* Breakpoints are values, not var(): media queries can\'t read variables. */';
            $lines[] = '@theme {';
            $lines = [...$lines, ...$literal];
            $lines[] = '}';
        }

        return implode("\n", $lines) . "\n";
    }

    /** @return list<string> tokens left out of the last css(), and why */
    public function notes(): array
    {
        return $this->notes;
    }

    /** @return list<array<string, mixed>> */
    private function tokens(): array
    {
        $tokens = is_array($this->manifest['tokens'] ?? null) ? $this->manifest['tokens'] : [];
        $out = array_values(array_filter($tokens, static fn (mixed $t): bool => is_array($t)
            && is_string($t['name'] ?? null)
            && is_string($t['cssName'] ?? null)
            && ($t['tier'] ?? '') !== 'component'
            && ($t['hidden'] ?? false) !== true));
        usort($out, static fn (array $a, array $b): int => [(int) ($a['position'] ?? 0), $a['name']] <=> [(int) ($b['position'] ?? 0), $b['name']]);

        return $out;
    }

    /**
     * @param array<string, mixed> $token
     * @return list<array{0: string, 1: string, 2: string}> namespace, Tailwind variable, value
     */
    private function declarations(array $token): array
    {
        $name = strtolower((string) $token['name']);
        $css = (string) $token['cssName'];
        $var = 'var(' . $css . ')';
        $one = static fn (string $ns, ?string $rest, string $value): array => $rest === null ? [] : [[$ns, '--' . $ns . '-' . $rest, $value]];

        switch ($token['type'] ?? null) {
            case 'color':
                return $one('color', self::rest($name, self::STRIP['color'], true), $var);
            case 'fontFamily':
                return $one('font', self::rest($name, self::STRIP['font'], true), $var);
            case 'fontWeight':
                return $one('font-weight', self::rest($name, self::STRIP['font-weight'], true), $var);
            case 'shadow':
                return $one('shadow', self::rest($name, self::STRIP['shadow'], true), $var);
            case 'cubicBezier':
                return $one('ease', self::rest($name, self::STRIP['ease'], true), $var);
            case 'dimension':
                foreach (self::DIMENSIONS as [$ns, $starts]) {
                    $rest = self::rest($name, $starts, false);
                    if ($rest === null) {
                        continue;
                    }
                    if ($ns !== 'breakpoint') {
                        return $one($ns, $rest, $var);
                    }
                    $value = $token['values']['root'] ?? $token['values']['base'] ?? null;
                    if (! is_string($value) || preg_match(self::LENGTH, trim($value)) !== 1) {
                        $this->notes[] = sprintf('%s left out: a breakpoint needs a plain length (px, rem or em).', $token['name']);

                        return [];
                    }

                    return $one($ns, $rest, trim($value));
                }

                return [];
            case 'number':
                foreach (self::NUMBERS as [$ns, $starts]) {
                    $rest = self::rest($name, $starts, false);
                    if ($rest !== null) {
                        return $one($ns, $rest, $var);
                    }
                }

                return [];
            case 'typography':
                $rest = self::rest($name, self::STRIP['text'], true);
                $value = $token['values']['root'] ?? $token['values']['base'] ?? null;
                if ($rest === null || ! is_array($value) || ! isset($value['fontSize'])) {
                    return [];
                }
                $out = [];
                foreach (self::TYPOGRAPHY as $field => $suffix) {
                    if (array_key_exists($field, $value)) {
                        $out[] = ['text', '--text-' . $rest . $suffix, 'var(' . $css . \BisonDigital\Variflow\Core\Model\Naming::TYPOGRAPHY_SUFFIXES[$field] . ')'];
                    }
                }

                return $out;
        }

        return [];
    }

    /**
     * The token's name after the first matching start, dashed: "font.size.lg" with "font.size"
     * gives "lg". When $optional, a name that matches none keeps all its segments; otherwise null.
     *
     * @param list<string> $starts
     */
    private static function rest(string $name, array $starts, bool $optional): ?string
    {
        $segments = explode('.', $name);
        foreach ($starts as $start) {
            $prefix = explode('.', $start);
            if (count($segments) > count($prefix) && array_slice($segments, 0, count($prefix)) === $prefix) {
                return self::dashed(array_slice($segments, count($prefix)));
            }
        }

        return $optional ? self::dashed($segments) : null;
    }

    /** @param list<string> $segments */
    private static function dashed(array $segments): ?string
    {
        $rest = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', implode('-', $segments)), '-');

        return $rest === '' ? null : $rest;
    }
}
