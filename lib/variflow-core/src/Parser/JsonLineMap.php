<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

/**
 * JSON pointer → line number, from a small scanner over the raw JSON.
 *
 * The line for a pointer is the line of its key (or of the value, for array items and the
 * root). Best effort: lineOf() returns null when it can't tell. errorLine() finds the line of
 * the first syntax error, since json_decode() doesn't report positions.
 */
final class JsonLineMap
{
    /** @var array<string, int> */
    private array $lines = [];

    private string $json;
    private int $pos = 0;
    private int $line = 1;
    private int $length;

    private function __construct(string $json)
    {
        $this->json = $json;
        $this->length = strlen($json);
    }

    public static function build(string $json): self
    {
        $map = new self($json);
        try {
            $map->scanDocument();
        } catch (\UnexpectedValueException) {
            // Keep whatever was mapped before the error.
        }

        return $map;
    }

    /** Line of the first syntax error, or null if the scanner finds none. */
    public static function errorLine(string $json): ?int
    {
        $map = new self($json);
        try {
            $map->scanDocument();
        } catch (\UnexpectedValueException) {
            return $map->line;
        }

        return null;
    }

    public function lineOf(string $pointer): ?int
    {
        return $this->lines[$pointer] ?? null;
    }

    /** Build a pointer from path segments (escapes "~" and "/"). */
    public static function pointer(string ...$segments): string
    {
        return implode('', array_map(fn ($s) => '/' . self::escape($s), $segments));
    }

    public static function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    // -- scanner -----------------------------------------------------------------------

    private function scanDocument(): void
    {
        if (str_starts_with($this->json, "\xEF\xBB\xBF")) {
            $this->pos = 3;
        }
        $this->skipWhitespace();
        $this->scanValue('');
        $this->skipWhitespace();
        if ($this->pos < $this->length) {
            $this->fail();
        }
    }

    private function scanValue(string $pointer): void
    {
        $this->skipWhitespace();
        $this->lines[$pointer] ??= $this->line;
        $c = $this->json[$this->pos] ?? '';

        match (true) {
            $c === '{' => $this->scanObject($pointer),
            $c === '[' => $this->scanArray($pointer),
            $c === '"' => $this->scanString(),
            $c === '-' || ctype_digit($c) => $this->scanNumber(),
            default => $this->scanLiteral(),
        };
    }

    private function scanObject(string $pointer): void
    {
        $this->pos++;
        $this->skipWhitespace();
        if ($this->peek() === '}') {
            $this->pos++;

            return;
        }
        while (true) {
            $this->skipWhitespace();
            if ($this->peek() !== '"') {
                $this->fail();
            }
            $keyLine = $this->line;
            $key = $this->scanString();
            $child = $pointer . '/' . self::escape($key);
            $this->lines[$child] = $keyLine;
            $this->skipWhitespace();
            $this->expect(':');
            $this->scanValue($child);
            $this->skipWhitespace();
            $c = $this->peek();
            $this->pos++;
            if ($c === '}') {
                return;
            }
            if ($c !== ',') {
                $this->pos--;
                $this->fail();
            }
        }
    }

    private function scanArray(string $pointer): void
    {
        $this->pos++;
        $this->skipWhitespace();
        if ($this->peek() === ']') {
            $this->pos++;

            return;
        }
        for ($i = 0; ; $i++) {
            $this->scanValue($pointer . '/' . $i);
            $this->skipWhitespace();
            $c = $this->peek();
            $this->pos++;
            if ($c === ']') {
                return;
            }
            if ($c !== ',') {
                $this->pos--;
                $this->fail();
            }
        }
    }

    private function scanString(): string
    {
        $start = $this->pos;
        $this->pos++;
        while ($this->pos < $this->length) {
            $c = $this->json[$this->pos];
            if ($c === '\\') {
                $this->pos += 2;
                continue;
            }
            if ($c === "\n") {
                $this->fail();
            }
            $this->pos++;
            if ($c === '"') {
                $decoded = json_decode(substr($this->json, $start, $this->pos - $start));

                return is_string($decoded) ? $decoded : $this->fail();
            }
        }

        return $this->fail();
    }

    private function scanNumber(): void
    {
        if (preg_match('/-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?/A', $this->json, $m, 0, $this->pos) !== 1) {
            $this->fail();
        }
        $this->pos += strlen($m[0]);
    }

    private function scanLiteral(): void
    {
        foreach (['true', 'false', 'null'] as $literal) {
            if (substr($this->json, $this->pos, strlen($literal)) === $literal) {
                $this->pos += strlen($literal);

                return;
            }
        }
        $this->fail();
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->length) {
            $c = $this->json[$this->pos];
            if ($c === "\n") {
                $this->line++;
            } elseif ($c !== ' ' && $c !== "\t" && $c !== "\r") {
                return;
            }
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
            $this->fail();
        }
        $this->pos++;
    }

    private function fail(): never
    {
        throw new \UnexpectedValueException('JSON syntax error');
    }
}
