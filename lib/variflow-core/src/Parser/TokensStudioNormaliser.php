<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

use BisonDigital\Variflow\Core\Model\Reference;

/**
 * Converts a Tokens Studio export into DTCG before parsing.
 *
 * - value/type/description → $value/$type/$description
 * - token sets flattened in $metadata.tokenSetOrder (later sets win)
 * - Tokens Studio types mapped to DTCG types; values converted to DTCG object forms where
 *   that's lossless (unitless sizes are px, "150%" line heights are 1.5, named weights are numbers)
 * - math expressions are marked so the parser loads them as Unknown with a warning
 */
final class TokensStudioNormaliser
{
    /** Marker the parser reads on tokens holding a math expression. */
    public const EXPRESSION_MARKER = '$variflowExpression';

    public const TYPE_MAP = [
        'spacing' => 'dimension',
        'sizing' => 'dimension',
        'borderRadius' => 'dimension',
        'borderWidth' => 'dimension',
        'dimension' => 'dimension',
        'fontSizes' => 'dimension',
        'letterSpacing' => 'dimension',
        'paragraphSpacing' => 'dimension',
        'fontFamilies' => 'fontFamily',
        'fontWeights' => 'fontWeight',
        'lineHeights' => 'number',
        'opacity' => 'number',
        'number' => 'number',
        'boxShadow' => 'shadow',
        'typography' => 'typography',
        'color' => 'color',
        // Motion (1.4.0): the DTCG names map directly.
        'cubicBezier' => 'cubicBezier',
        'transition' => 'transition',
    ];

    public const WEIGHT_NAMES = [
        'thin' => 100, 'hairline' => 100,
        'extralight' => 200, 'ultralight' => 200,
        'light' => 300,
        'regular' => 400, 'normal' => 400, 'book' => 400,
        'medium' => 500,
        'semibold' => 600, 'demibold' => 600,
        'bold' => 700,
        'extrabold' => 800, 'ultrabold' => 800,
        'black' => 900, 'heavy' => 900,
    ];

    /** convertSet() also converts "$value"/"$type" tokens: Tokens Studio's DTCG format keeps its own type names. */
    private bool $dtcgShaped = false;

    /** True when the file looks like a Tokens Studio export rather than DTCG. */
    public function detect(\stdClass $root): bool
    {
        if (property_exists($root, '$themes') || property_exists($root, '$metadata')) {
            return true;
        }

        return $this->hasLegacyToken($root, 0);
    }

    public function normalise(\stdClass $root): NormalisedFile
    {
        $notes = [];
        if (property_exists($root, '$themes')) {
            $notes[] = [
                'code' => 'feature_unsupported',
                'message' => 'Tokens Studio themes ($themes) aren\'t read from a token file; variflow:import:tokens turns them into schemes.',
                'params' => ['feature' => '$themes'],
                'pointer' => '/$themes',
            ];
        }

        $out = new \stdClass();
        $pointers = [];

        foreach ($this->sets($root) as [$node, $basePointer]) {
            $converted = $this->convertGroup($node, [], $basePointer, $pointers);
            $this->mergeInto($out, $converted);
        }

        return new NormalisedFile($out, $pointers, $notes);
    }

    /**
     * One token set (or any Tokens Studio group) converted to DTCG, for the mode importer.
     * Tokens holding a math expression keep EXPRESSION_MARKER.
     */
    public function convertSet(\stdClass $set): \stdClass
    {
        $pointers = [];
        $this->dtcgShaped = true;
        try {
            return $this->convertGroup($set, [], '', $pointers);
        } finally {
            $this->dtcgShaped = false;
        }
    }

    /**
     * Token sets to flatten, in order: [node, pointer prefix].
     *
     * @return list<array{0: \stdClass, 1: string}>
     */
    private function sets(\stdClass $root): array
    {
        $order = $root->{'$metadata'}->tokenSetOrder ?? null;
        if (is_array($order)) {
            $sets = [];
            foreach ($order as $name) {
                if (is_string($name) && isset($root->$name) && $root->$name instanceof \stdClass) {
                    $sets[] = [$root->$name, JsonLineMap::pointer($name)];
                }
            }

            return $sets;
        }

        if (property_exists($root, '$themes')) {
            $sets = [];
            foreach (get_object_vars($root) as $name => $node) {
                if (! str_starts_with((string) $name, '$') && $node instanceof \stdClass) {
                    $sets[] = [$node, JsonLineMap::pointer((string) $name)];
                }
            }

            return $sets;
        }

        return [[$root, '']];
    }

    /**
     * @param list<string>          $path
     * @param array<string, string> $pointers token name => original pointer (written)
     */
    private function convertGroup(\stdClass $node, array $path, string $pointer, array &$pointers): \stdClass
    {
        $out = new \stdClass();
        foreach (get_object_vars($node) as $key => $child) {
            $key = (string) $key;
            if (str_starts_with($key, '$')) {
                if ($path === [] && in_array($key, ['$themes', '$metadata'], true)) {
                    continue;
                }
                $out->$key = $child;
                continue;
            }
            $childPointer = $pointer . '/' . JsonLineMap::escape($key);
            if (! $child instanceof \stdClass) {
                $out->$key = $child;
                continue;
            }
            if ($this->isLegacyToken($child)) {
                $pointers[implode('.', [...$path, $key])] = $childPointer;
                $out->$key = $this->convertToken($child);
            } elseif ($this->dtcgShaped && property_exists($child, '$value') && isset(self::TYPE_MAP[$child->{'$type'} ?? ''])) {
                $shim = clone $child;
                $shim->value = $child->{'$value'};
                $shim->type = $child->{'$type'};
                if (is_string($child->{'$description'} ?? null)) {
                    $shim->description = $child->{'$description'};
                }
                $out->$key = $this->convertToken($shim);
            } else {
                $out->$key = $this->convertGroup($child, [...$path, $key], $childPointer, $pointers);
            }
        }

        return $out;
    }

    private function convertToken(\stdClass $token): \stdClass
    {
        $type = is_string($token->type ?? null) ? $token->type : null;
        $mapped = $type === null ? null : (self::TYPE_MAP[$type] ?? $type);
        $value = $token->value;

        $out = new \stdClass();
        if ($this->containsExpression($value)) {
            $out->{'$value'} = $value;
            if ($mapped !== null) {
                $out->{'$type'} = $mapped;
            }
            $out->{self::EXPRESSION_MARKER} = true;
        } else {
            $out->{'$value'} = $this->convertValue($mapped, $value);
            if ($mapped !== null) {
                $out->{'$type'} = $mapped;
            }
        }
        if (is_string($token->description ?? null)) {
            $out->{'$description'} = $token->description;
        }
        foreach (['$extensions', '$deprecated'] as $keep) {
            if (property_exists($token, $keep)) {
                $out->$keep = $token->$keep;
            }
        }

        return $out;
    }

    private function convertValue(?string $type, mixed $value): mixed
    {
        if (is_string($value) && Reference::aliasTarget($value) !== null) {
            return $value;
        }

        return match ($type) {
            'dimension' => $this->dimension($value),
            'number' => $this->number($value),
            'fontWeight' => $this->weight($value),
            'fontFamily' => $this->families($value),
            'shadow' => is_array($value) ? array_map(fn ($s) => $this->shadow($s), $value) : $this->shadow($value),
            'typography' => $this->typography($value),
            'cubicBezier' => $this->cubicBezier($value),
            'transition' => $this->transition($value),
            default => $value,
        };
    }

    /** "0.4, 0, 0.2, 1", "cubic-bezier(…)" or { x1, y1, x2, y2 } → [x1, y1, x2, y2] (1.4.0). */
    private function cubicBezier(mixed $value): mixed
    {
        if ($value instanceof \stdClass && isset($value->x1, $value->y1, $value->x2, $value->y2)) {
            $value = [$value->x1, $value->y1, $value->x2, $value->y2];
        }
        if (is_string($value) && preg_match('/^\s*(?:cubic-bezier\(\s*)?([^()]*?)\s*\)?\s*$/i', $value, $m) === 1) {
            $parts = array_map('trim', explode(',', $m[1]));
            if (count($parts) === 4 && array_filter($parts, fn ($p) => ! is_numeric($p)) === []) {
                $value = $parts;
            }
        }
        if (is_array($value) && count($value) === 4) {
            return array_map(fn ($n) => is_numeric($n) ? $this->num((string) $n) : $n, array_values($value));
        }

        return $value;
    }

    /** A transition's parts: durations as strings stay legacy strings; the easing as above. */
    private function transition(mixed $value): mixed
    {
        if (! $value instanceof \stdClass) {
            return $value;
        }
        $out = clone $value;
        if (property_exists($out, 'timingFunction') && ! (is_string($out->timingFunction) && Reference::aliasTarget($out->timingFunction) !== null)) {
            $out->timingFunction = $this->cubicBezier($out->timingFunction);
        }

        return $out;
    }

    /** "16" / 16 / "16px" → {"value": 16, "unit": "px"}; "1.5rem" → rem; other units kept as strings. */
    private function dimension(mixed $value): mixed
    {
        if (is_int($value) || is_float($value)) {
            return (object) ['value' => $value, 'unit' => 'px'];
        }
        if (is_string($value) && preg_match('/^\s*(-?\d*\.?\d+)\s*(px|rem)?\s*$/i', $value, $m) === 1) {
            return (object) ['value' => $this->num($m[1]), 'unit' => strtolower($m[2] ?? '') ?: 'px'];
        }

        return $value;
    }

    /** "Inter, \"Segoe UI\", sans-serif" → ["Inter", "Segoe UI", "sans-serif"]; one name stays a string. */
    private function families(mixed $value): mixed
    {
        if (! is_string($value) || ! str_contains($value, ',')) {
            return $value;
        }
        preg_match_all('/\s*("[^"]*"|\'[^\']*\'|[^,]+)\s*(?:,|$)/', $value, $m);
        $names = array_values(array_filter(array_map(fn ($n) => trim(trim($n), '"\''), $m[1]), fn ($n) => $n !== ''));

        return $names === [] ? $value : $names;
    }

    /** "150%" → 1.5; "1.5" → 1.5. */
    private function number(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^\s*(-?\d*\.?\d+)\s*(%)?\s*$/', $value, $m) === 1) {
            $n = $this->num($m[1]);

            return isset($m[2]) ? $n / 100 : $n;
        }

        return $value;
    }

    /** "Bold" → 700; "600" → 600. */
    private function weight(mixed $value): mixed
    {
        if (is_string($value)) {
            if (preg_match('/^\s*\d+\s*$/', $value) === 1) {
                return (int) $value;
            }
            $key = strtolower((string) preg_replace('/[\s_-]+/', '', $value));
            if (isset(self::WEIGHT_NAMES[$key])) {
                return self::WEIGHT_NAMES[$key];
            }
        }

        return $value;
    }

    private function shadow(mixed $value): mixed
    {
        if (! $value instanceof \stdClass) {
            return $value;
        }
        $out = new \stdClass();
        $out->color = $value->color ?? null;
        $out->offsetX = $this->field('dimension', $value->x ?? 0);
        $out->offsetY = $this->field('dimension', $value->y ?? 0);
        $out->blur = $this->field('dimension', $value->blur ?? 0);
        $out->spread = $this->field('dimension', $value->spread ?? 0);
        $out->inset = ($value->type ?? null) === 'innerShadow';

        return $out;
    }

    private function typography(mixed $value): mixed
    {
        if (! $value instanceof \stdClass) {
            return $value;
        }
        $fields = [
            'fontFamily' => 'fontFamily',
            'fontSize' => 'dimension',
            'fontWeight' => 'fontWeight',
            'lineHeight' => 'number',
            'letterSpacing' => 'dimension',
        ];
        $out = new \stdClass();
        foreach ($fields as $key => $type) {
            if (property_exists($value, $key)) {
                $out->$key = $this->field($type, $value->$key);
            }
        }
        // Fields Variflow's typography has no place for (textCase, color…) stay, so Import can
        // name them; the parser ignores them.
        foreach (get_object_vars($value) as $key => $v) {
            if (! isset($fields[$key])) {
                $out->$key = $v;
            }
        }

        return $out;
    }

    private function field(string $type, mixed $value): mixed
    {
        return $this->convertValue($type, $value);
    }

    private function num(string $s): int|float
    {
        return str_contains($s, '.') ? (float) $s : (int) $s;
    }

    private function containsExpression(mixed $value): bool
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                if ($this->containsExpression($v)) {
                    return true;
                }
            }

            return false;
        }
        if (! is_string($value) || Reference::aliasTarget($value) !== null) {
            return false;
        }
        if (str_contains($value, '{')) {
            return true;
        }
        if (preg_match('/^\s*(rgba?|hsla?|oklch)\(/i', $value) === 1) {
            return false;
        }

        return preg_match('/[\d)]\s*[*\/+]\s*[\d(.]|[\d)]\s+-\s+[\d(.]/', $value) === 1;
    }

    private function isLegacyToken(\stdClass $node): bool
    {
        return property_exists($node, 'value') && ! property_exists($node, '$value') && property_exists($node, 'type');
    }

    private function hasLegacyToken(\stdClass $node, int $depth): bool
    {
        if ($depth > 32) {
            return false;
        }
        foreach (get_object_vars($node) as $child) {
            if ($child instanceof \stdClass) {
                if ($this->isLegacyToken($child) || $this->hasLegacyToken($child, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function mergeInto(\stdClass $target, \stdClass $source): void
    {
        foreach (get_object_vars($source) as $key => $child) {
            $existing = $target->$key ?? null;
            $childIsGroup = $child instanceof \stdClass && ! property_exists($child, '$value');
            $existingIsGroup = $existing instanceof \stdClass && ! property_exists($existing, '$value');
            if ($childIsGroup && $existingIsGroup) {
                $this->mergeInto($existing, $child);
            } else {
                $target->$key = $child;
            }
        }
    }
}
