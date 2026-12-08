<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

/**
 * Applies RFC 6902 add/remove/replace operations to JSON text by splicing only the bytes that
 * change. Everything else (inline objects, number formatting, key order, blank lines, the
 * trailing newline) stays byte-identical.
 *
 * New members match their siblings: multi-line containers get a new line at the siblings'
 * indent, single-line containers stay on one line. If the result doesn't decode to exactly what
 * the operations should produce, apply() falls back to a full re-encode and reports it.
 */
final class JsonSplicer
{
    /**
     * @param list<array{op: string, path: string, value?: mixed}> $operations
     * @param array<int, array{text: string, indent: string}>     $raw   operation index => original text to insert
     * @return array{json: string, reformatted: bool}
     */
    public function apply(string $json, array $operations, array $raw = []): array
    {
        $expected = JsonPointer::apply(json_decode($json, false, 512, JSON_THROW_ON_ERROR), $operations);

        try {
            $text = $json;
            foreach ($operations as $i => $op) {
                $text = $this->splice($text, $op, $raw[$i] ?? null);
            }
            $decoded = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            if (json_encode($decoded, JsonPrinter::FLAGS) === json_encode($expected, JsonPrinter::FLAGS)) {
                return ['json' => $text, 'reformatted' => false];
            }
        } catch (\Throwable) {
            // fall through to a full re-encode
        }

        $trailing = str_ends_with($json, "\n") ? "\n" : '';

        return ['json' => JsonPrinter::pretty($expected, JsonText::indentUnit($json)) . $trailing, 'reformatted' => true];
    }

    /**
     * @param array{op: string, path: string, value?: mixed} $op
     * @param array{text: string, indent: string}|null      $raw
     */
    private function splice(string $text, array $op, ?array $raw): string
    {
        $index = JsonText::index($text);
        $segments = JsonPointer::parse($op['path']);
        $key = (string) array_pop($segments);
        $parentPointer = JsonPointer::build($segments);
        $parent = $index->nodes[$parentPointer] ?? throw new \OutOfBoundsException("No container at {$parentPointer}");
        if ($parent['kind'] !== 'object') {
            throw new \OutOfBoundsException("Only object members can be spliced: {$op['path']}");
        }
        $members = $index->children[$parentPointer];
        $existing = $index->nodes[$op['path']] ?? null;

        if ($op['op'] === 'remove') {
            if ($existing === null) {
                throw new \OutOfBoundsException("Nothing to remove at {$op['path']}");
            }
            $i = array_search($op['path'], $members, true);
            if (count($members) === 1) {
                return substr_replace($text, '', $parent['start'] + 1, $parent['end'] - $parent['start'] - 2);
            }
            if ($i < count($members) - 1) {
                $next = $index->nodes[$members[$i + 1]];

                return substr_replace($text, '', (int) $existing['keyStart'], (int) $next['keyStart'] - (int) $existing['keyStart']);
            }
            $prev = $index->nodes[$members[$i - 1]];

            return substr_replace($text, '', $prev['end'], $existing['end'] - $prev['end']);
        }

        $multiline = str_contains(substr($text, $parent['start'], $parent['end'] - $parent['start']), "\n");
        $unit = JsonText::indentUnit($text);

        if ($existing !== null) {
            $indent = $index->lineIndent((int) $existing['keyStart']);
            $value = $this->encode($op['value'], $multiline, $unit, $indent, $raw);

            return substr_replace($text, $value, $existing['start'], $existing['end'] - $existing['start']);
        }

        $member = JsonPrinter::scalar($key) . ': ';
        if ($members === []) {
            if (! $multiline && $parent['start'] !== 0 && ! $this->ownsLine($text, $parent['start'])) {
                return substr_replace($text, '{ ' . $member . $this->encode($op['value'], false, $unit, '', $raw) . ' }', $parent['start'], $parent['end'] - $parent['start']);
            }
            $outer = $index->lineIndent($parent['start']);
            $inner = $outer . $unit;

            return substr_replace($text, "{\n" . $inner . $member . $this->encode($op['value'], true, $unit, $inner, $raw) . "\n" . $outer . '}', $parent['start'], $parent['end'] - $parent['start']);
        }

        $last = $index->nodes[end($members)];
        if ($multiline) {
            $inner = $index->lineIndent((int) $index->nodes[$members[0]]['keyStart']);

            return substr_replace($text, ",\n" . $inner . $member . $this->encode($op['value'], true, $unit, $inner, $raw), $last['end'], 0);
        }

        return substr_replace($text, ', ' . $member . $this->encode($op['value'], false, $unit, '', $raw), $last['end'], 0);
    }

    /** @param array{text: string, indent: string}|null $raw */
    private function encode(mixed $value, bool $multiline, string $unit, string $indent, ?array $raw): string
    {
        if ($raw !== null) {
            // Original text moved to a new place: shift its continuation lines to the new indent.
            $lines = explode("\n", $raw['text']);
            foreach ($lines as $n => $line) {
                if ($n > 0 && str_starts_with($line, $raw['indent'])) {
                    $lines[$n] = $indent . substr($line, strlen($raw['indent']));
                }
            }

            return implode("\n", $lines);
        }

        return $multiline ? JsonPrinter::pretty($value, $unit, $indent) : JsonPrinter::inline($value);
    }

    /** True when the container's opening brace is the first thing on its line after "key": */
    private function ownsLine(string $text, int $offset): bool
    {
        $lineStart = strrpos(substr($text, 0, $offset), "\n");
        $before = substr($text, $lineStart === false ? 0 : $lineStart + 1, $offset - ($lineStart === false ? 0 : $lineStart + 1));

        return preg_match('/^\s*("(?:[^"\\\\]|\\\\.)*"\s*:\s*)?$/', $before) === 1;
    }
}
