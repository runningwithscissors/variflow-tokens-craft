<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

/**
 * A byte-offset index over JSON text: where each value, member and container starts and ends.
 * Used to splice edits into a file without touching the bytes around them.
 */
final class JsonText
{
    /** @var array<string, array{start: int, end: int, keyStart: ?int, kind: string}> pointer => node */
    public array $nodes = [];

    /** @var array<string, list<string>> container pointer => child pointers in order */
    public array $children = [];

    private int $pos = 0;
    private int $length;

    private function __construct(private readonly string $json)
    {
        $this->length = strlen($json);
    }

    /** @throws \UnexpectedValueException on invalid JSON */
    public static function index(string $json): self
    {
        $index = new self($json);
        $index->skip();
        $index->value('', null);

        return $index;
    }

    /** Leading whitespace of the line holding byte $offset. */
    public function lineIndent(int $offset): string
    {
        $lineStart = strrpos(substr($this->json, 0, $offset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        preg_match('/^[ \t]*/', substr($this->json, $lineStart), $m);

        return $m[0];
    }

    /** The file's indent unit: a tab, or the smallest space indent (2 when it can't tell). */
    public static function indentUnit(string $json): string
    {
        $min = null;
        foreach (explode("\n", $json) as $line) {
            if (preg_match('/^(\t+|( +))\S/', $line, $m) === 1) {
                if ($m[1][0] === "\t") {
                    return "\t";
                }
                $min = min($min ?? PHP_INT_MAX, strlen($m[1]));
            }
        }

        return $min === null ? '  ' : str_repeat(' ', $min);
    }

    private function value(string $pointer, ?int $keyStart): void
    {
        $start = $this->pos;
        $c = $this->json[$this->pos] ?? '';
        $kind = 'scalar';
        if ($c === '{') {
            $kind = 'object';
            $this->object($pointer);
        } elseif ($c === '[') {
            $kind = 'array';
            $this->array($pointer);
        } elseif ($c === '"') {
            $this->string();
        } else {
            if (preg_match('/-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null/A', $this->json, $m, 0, $this->pos) !== 1) {
                throw new \UnexpectedValueException('Invalid JSON at byte ' . $this->pos);
            }
            $this->pos += strlen($m[0]);
        }
        $this->nodes[$pointer] = ['start' => $start, 'end' => $this->pos, 'keyStart' => $keyStart, 'kind' => $kind];
    }

    private function object(string $pointer): void
    {
        $this->children[$pointer] = [];
        $this->pos++;
        $this->skip();
        if ($this->peek() === '}') {
            $this->pos++;

            return;
        }
        while (true) {
            $this->skip();
            $keyStart = $this->pos;
            $key = $this->string();
            $this->skip();
            $this->expect(':');
            $this->skip();
            $child = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
            $this->children[$pointer][] = $child;
            $this->value($child, $keyStart);
            $this->skip();
            $c = $this->peek();
            $this->pos++;
            if ($c === '}') {
                return;
            }
            if ($c !== ',') {
                throw new \UnexpectedValueException('Invalid JSON at byte ' . ($this->pos - 1));
            }
        }
    }

    private function array(string $pointer): void
    {
        $this->children[$pointer] = [];
        $this->pos++;
        $this->skip();
        if ($this->peek() === ']') {
            $this->pos++;

            return;
        }
        for ($i = 0; ; $i++) {
            $this->skip();
            $child = $pointer . '/' . $i;
            $this->children[$pointer][] = $child;
            $this->value($child, null);
            $this->skip();
            $c = $this->peek();
            $this->pos++;
            if ($c === ']') {
                return;
            }
            if ($c !== ',') {
                throw new \UnexpectedValueException('Invalid JSON at byte ' . ($this->pos - 1));
            }
        }
    }

    private function string(): string
    {
        if ($this->peek() !== '"') {
            throw new \UnexpectedValueException('Expected a string at byte ' . $this->pos);
        }
        if (preg_match('/"(?:[^"\\\\]|\\\\.)*"/As', $this->json, $m, 0, $this->pos) !== 1) {
            throw new \UnexpectedValueException('Unterminated string at byte ' . $this->pos);
        }
        $this->pos += strlen($m[0]);

        return (string) json_decode($m[0]);
    }

    private function skip(): void
    {
        while ($this->pos < $this->length && str_contains(" \t\r\n", $this->json[$this->pos])) {
            $this->pos++;
        }
    }

    private function peek(): string
    {
        return $this->json[$this->pos] ?? '';
    }

    private function expect(string $c): void
    {
        if ($this->peek() !== $c) {
            throw new \UnexpectedValueException("Expected {$c} at byte {$this->pos}");
        }
        $this->pos++;
    }
}
