<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

/**
 * Pulls custom property declarations out of CSS, with the selector and at-rules around each.
 * Handles comments, strings, escapes and nested @media / @supports / @layer / @container blocks.
 * Other at-rule blocks (@keyframes, @font-face, …) and nested style rules are skipped.
 */
final class CssTokenizer
{
    private const GROUPING = ['media', 'supports', 'layer', 'container', 'scope', 'document'];

    private string $css;
    private int $pos = 0;
    private int $length;
    /** @var list<array{name: string, value: string, selectors: list<string>, atRules: list<string>, important: bool}> */
    private array $out = [];

    /**
     * @return list<array{name: string, value: string, selectors: list<string>, atRules: list<string>, important: bool}>
     */
    public function declarations(string $css): array
    {
        $this->css = $this->stripComments($css);
        $this->length = strlen($this->css);
        $this->pos = 0;
        $this->out = [];
        $this->rules([]);

        return $this->out;
    }

    /** @param list<string> $atRules */
    private function rules(array $atRules): void
    {
        while ($this->pos < $this->length) {
            [$prelude, $end] = $this->readUntil(['{', ';', '}']);
            $prelude = trim($prelude);
            if ($end === '}' || $end === '') {
                return;
            }
            if ($end === ';') {
                continue; // @import, @charset, stray semicolons
            }
            if (str_starts_with($prelude, '@')) {
                preg_match('/^@([\w-]+)/', $prelude, $m);
                if (in_array(strtolower($m[1] ?? ''), self::GROUPING, true)) {
                    $this->rules([...$atRules, $prelude]);
                } else {
                    $this->skipBlock();
                }
                continue;
            }
            $this->declarationBlock($this->splitTopLevel($prelude, ','), $atRules);
        }
    }

    /**
     * @param list<string> $selectors
     * @param list<string> $atRules
     */
    private function declarationBlock(array $selectors, array $atRules): void
    {
        while ($this->pos < $this->length) {
            [$text, $end] = $this->readUntil([';', '}', '{']);
            if ($end === '{') {
                $this->skipBlock(); // nested rule
                continue;
            }
            $colon = strpos($text, ':');
            if ($colon !== false) {
                $name = trim(substr($text, 0, $colon));
                $value = trim(substr($text, $colon + 1));
                if (str_starts_with($name, '--') && $value !== '') {
                    $important = preg_match('/\s*!\s*important\s*$/i', $value) === 1;
                    $this->out[] = [
                        'name' => $name,
                        'value' => trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value)),
                        'selectors' => array_map(fn ($s) => trim((string) preg_replace('/\s+/', ' ', $s)), $selectors),
                        'atRules' => $atRules,
                        'important' => $important,
                    ];
                }
            }
            if ($end !== ';') {
                return;
            }
        }
    }

    /**
     * Read up to one of $stops at bracket depth 0, outside strings. Consumes the stop.
     *
     * @param list<string> $stops
     * @return array{0: string, 1: string} text and the stop found ('' at end of input)
     */
    private function readUntil(array $stops): array
    {
        $start = $this->pos;
        $depth = 0;
        while ($this->pos < $this->length) {
            $c = $this->css[$this->pos];
            if ($c === '\\') {
                $this->pos += 2;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $this->skipString($c);
                continue;
            }
            if ($c === '(' || $c === '[') {
                $depth++;
            } elseif (($c === ')' || $c === ']') && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && in_array($c, $stops, true)) {
                $this->pos++;

                return [substr($this->css, $start, $this->pos - 1 - $start), $c];
            }
            $this->pos++;
        }

        return [substr($this->css, $start), ''];
    }

    private function skipBlock(): void
    {
        $depth = 1;
        while ($this->pos < $this->length && $depth > 0) {
            $c = $this->css[$this->pos];
            if ($c === '"' || $c === "'") {
                $this->skipString($c);
                continue;
            }
            $depth += $c === '{' ? 1 : ($c === '}' ? -1 : 0);
            $this->pos++;
        }
    }

    private function skipString(string $quote): void
    {
        $this->pos++;
        while ($this->pos < $this->length && $this->css[$this->pos] !== $quote) {
            $this->pos += $this->css[$this->pos] === '\\' ? 2 : 1;
        }
        $this->pos++;
    }

    private function stripComments(string $css): string
    {
        $out = '';
        $len = strlen($css);
        for ($i = 0; $i < $len; $i++) {
            $c = $css[$i];
            if ($c === '"' || $c === "'") {
                $end = $i + 1;
                while ($end < $len && $css[$end] !== $c) {
                    $end += $css[$end] === '\\' ? 2 : 1;
                }
                $out .= substr($css, $i, $end - $i + 1);
                $i = $end;
            } elseif ($c === '/' && ($css[$i + 1] ?? '') === '*') {
                $close = strpos($css, '*/', $i + 2);
                $i = $close === false ? $len : $close + 1;
                $out .= ' ';
            } else {
                $out .= $c;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function splitTopLevel(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                $current .= $c;
                if ($c === '\\' && $i + 1 < $len) {
                    $current .= $text[++$i];
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                $depth--;
            } elseif ($c === $separator && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $c;
        }
        $parts[] = trim($current);

        return array_values(array_filter($parts, fn ($p) => $p !== ''));
    }
}
