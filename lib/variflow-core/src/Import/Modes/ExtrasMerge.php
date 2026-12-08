<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Change\JsonPrinter;
use BisonDigital\Variflow\Core\Contrast\ContrastChecker;
use BisonDigital\Variflow\Core\Contrast\ContrastResult;
use BisonDigital\Variflow\Core\Variflow;

/**
 * Writes an extras file into an imported draft and says, line by line, what it added.
 *
 * - the file's description, scheme labels and descriptions, group and token descriptions, and
 *   group and token $extensions.variflow (presets, variants, defaultVariant, hidden, labels…),
 *   merged over what the import wrote;
 * - a spring easing's Bézier fallback, which ModeImport has already put in the draft: its line says
 *   whether the curve is the extras file's, the export's own or the nearest fit;
 * - contrast pairs, when the extras file has them: exactly those, each checked in every scheme.
 *
 * An entry naming a scheme, group or token the draft doesn't have is a conflict: it's left out and
 * its line says why. So is an entry that would stop the draft validating. The draft always
 * validates afterwards.
 */
final class ExtrasMerge
{
    public const ADDED = 'added';
    public const CONFLICT = 'conflict';

    public function __construct(private readonly Variflow $core = new Variflow())
    {
    }

    /**
     * @param array<string, string> $modes scheme name => its mode's name, for matching and messages
     * @param array{tokens?: array<string, string>, schemes?: array<string, array<string, string>>} $fallbacks where each spring's Bézier came from: extras, fitted or export
     * @return array{json: string, lines: list<array<string, mixed>>}
     */
    public function apply(string $json, Extras $extras, array $modes = [], array $fallbacks = []): array
    {
        $doc = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $lines = [];
        $steps = [];
        $seq = 0;

        if ($extras->description !== null) {
            $steps[] = [['kind' => 'file', 'target' => '', 'added' => ['description'], 'seq' => $seq++], function (\stdClass $d) use ($extras): ?string {
                self::first($d, '$description', $extras->description);

                return null;
            }];
        }
        foreach ($extras->schemes as $name => $fields) {
            $slug = self::scheme($doc, $name, $modes);
            $line = ['kind' => 'scheme', 'target' => $slug ?? $name, 'added' => array_keys($fields), 'detail' => $fields['label'] ?? null, 'seq' => $seq++];
            if ($slug === null) {
                $lines[] = self::conflict($line, sprintf('The import has no scheme "%s" (it has %s), so this was left out.', $name, implode(', ', array_keys(get_object_vars($doc->{'$extensions'}->variflow->schemes ?? new \stdClass()))) ?: 'none'));
                continue;
            }
            foreach ($extras->schemeFallbacks[$name] ?? [] as $token => $curve) {
                $source = $fallbacks['schemes'][$slug][$token] ?? null;
                if ($source === null) {
                    $lines[] = self::conflict(['kind' => 'scheme', 'target' => $slug, 'added' => ['fallback for ' . $token], 'seq' => $seq++], sprintf('%s isn\'t a spring easing in %s, so its fallback was left out.', $token, $slug));
                } else {
                    $line['added'][] = sprintf('%s for %s', self::fallback($source, $curve), $token);
                }
            }
            if ($line['added'] === [] && isset($extras->schemeFallbacks[$name])) {
                continue; // only fallbacks, and none was used
            }
            $steps[] = [$line, function (\stdClass $d) use ($slug, $fields): ?string {
                foreach ($fields as $k => $v) {
                    $d->{'$extensions'}->variflow->schemes->$slug->$k = $v;
                }

                return null;
            }];
        }
        foreach (['group' => $extras->groups, 'token' => $extras->tokens] as $kind => $entries) {
            foreach ($entries as $name => $entry) {
                $added = [];
                if (isset($entry['description'])) {
                    $added[] = 'description';
                }
                foreach (get_object_vars($entry['variflow'] ?? new \stdClass()) as $k => $v) {
                    $added[] = self::describe((string) $k, json_decode((string) json_encode($v), true));
                }
                $line = ['kind' => $kind, 'target' => $name, 'added' => $added, 'seq' => $seq++];
                $node = self::find($doc, $name);
                if ($node === null || TokenTree::isToken($node) !== ($kind === 'token')) {
                    $other = $node === null ? null : ($kind === 'token' ? 'a group' : 'a token');
                    $lines[] = self::conflict($line, $other === null
                        ? sprintf('The import has no %s %s, so this was left out.', $kind, $name)
                        : sprintf('%s is %s in the import, not a %s, so this was left out.', $name, $other, $kind));
                    continue;
                }
                $curve = $kind === 'token' ? $extras->fallbacks[$name] ?? null : null;
                $springHere = $kind === 'token' && isset($entry['variflow']->spring);
                if ($curve !== null || $springHere) {
                    $source = $fallbacks['tokens'][$name] ?? null;
                    if ($source === null && $springHere && ($node->{'$type'} ?? null) === 'cubicBezier' && is_array($node->{'$value'})) {
                        $source = 'export'; // the extras file's spring on the export's own curve
                    }
                    if ($source === null && $curve !== null) {
                        $lines[] = self::conflict(['added' => ['fallback'], 'seq' => $seq++] + $line, sprintf('%s isn\'t a spring easing in the import, so its fallback was left out.', $name));
                    } elseif ($source === 'fitted' || ($source !== null && $curve !== null)) {
                        $line['added'][] = self::fallback($source, $curve);
                    }
                }
                if ($line['added'] === [] && $curve !== null) {
                    continue; // only a fallback, and it wasn't used
                }
                $steps[] = [$line, function (\stdClass $d) use ($name, $entry, $kind, $curve): ?string {
                    $node = self::find($d, $name);
                    if (isset($entry['description'])) {
                        self::first($node, '$description', $entry['description']);
                    }
                    if (isset($entry['variflow']) && ($curve === null || get_object_vars($entry['variflow']) !== [])) {
                        $meta = self::meta($node, $kind === 'group');
                        foreach (get_object_vars($entry['variflow']) as $k => $v) {
                            $meta->$k = json_decode((string) json_encode($v, JSON_PRESERVE_ZERO_FRACTION), false);
                        }
                    }

                    return null;
                }];
            }
        }

        $pairs = [];
        if ($extras->contrastPairs !== null) {
            $seen = [];
            foreach ($extras->contrastPairs as $p) {
                $line = ['kind' => 'pair', 'target' => $p['fg'] . '|' . $p['bg'], 'added' => [$p['rule']], 'fg' => $p['fg'], 'bg' => $p['bg'], 'rule' => $p['rule'], 'seq' => $seq++];
                $missing = array_values(array_filter([$p['fg'], $p['bg']], fn ($n) => ! (($t = self::find($doc, $n)) !== null && TokenTree::isToken($t))));
                if ($missing !== []) {
                    $lines[] = self::conflict($line, sprintf('The import has no token %s, so this pair was left out.', implode(' or ', $missing)));
                    continue;
                }
                if (isset($seen[$line['target'] . '|' . $p['rule']])) {
                    continue;
                }
                $seen[$line['target'] . '|' . $p['rule']] = true;
                $pairs[] = $line;
            }
            $steps[] = [['kind' => 'pairs', 'target' => '', 'added' => []], function (\stdClass $d) use (&$pairs): ?string {
                $d->{'$extensions'}->variflow->contrastPairs = array_map(fn ($p) => (object) ['fg' => $p['fg'], 'bg' => $p['bg'], 'rule' => $p['rule']], $pairs);

                return null;
            }];
        }

        // All at once; when that adds a validation error, one at a time, leaving out what breaks it.
        $before = $this->errors($json);
        $all = TokenTree::copy($doc);
        foreach ($steps as [, $step]) {
            $step($all);
        }
        $merged = JsonPrinter::pretty($all) . "\n";
        $added = array_diff($this->errors($merged), $before);
        if ($added === []) {
            foreach ($steps as [$line]) {
                if ($line['kind'] !== 'pairs') {
                    $lines[] = $line + ['status' => self::ADDED, 'message' => ''];
                }
            }
        } else {
            $current = TokenTree::copy($doc);
            foreach ($steps as [$line, $step]) {
                $trial = TokenTree::copy($current);
                $step($trial);
                $errors = array_diff($this->errors(JsonPrinter::pretty($trial)), $before);
                if ($errors === []) {
                    $current = $trial;
                    if ($line['kind'] !== 'pairs') {
                        $lines[] = $line + ['status' => self::ADDED, 'message' => ''];
                    }
                } elseif ($line['kind'] === 'pairs') {
                    foreach ($pairs as $i => $p) {
                        $pairs[$i] = self::conflict($p, 'The draft wouldn\'t validate with the extras file\'s pairs (' . reset($errors) . '), so none was written.');
                    }
                    $lines = [...$lines, ...$pairs];
                    $pairs = [];
                } else {
                    $lines[] = self::conflict($line, 'Left out: the draft wouldn\'t validate with it (' . reset($errors) . ').');
                }
            }
            $merged = JsonPrinter::pretty($current) . "\n";
        }

        if ($pairs !== []) {
            $lines = [...$lines, ...$this->checked($merged, $pairs)];
        }
        $merged = $this->note($merged, $extras->file);

        return ['json' => $merged, 'lines' => self::sorted($lines)];
    }

    /** The extras file's name, in $extensions.variflow.import beside the export's. */
    private function note(string $json, string $file): string
    {
        $doc = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $import = $doc->{'$extensions'}->variflow->import ?? null;
        if ($import instanceof \stdClass) {
            $import->extras = basename($file);
        }

        return JsonPrinter::pretty($doc) . "\n";
    }

    /**
     * Each supplied pair's worst ratio and scheme.
     *
     * @param list<array<string, mixed>> $pairs
     * @return list<array<string, mixed>>
     */
    private function checked(string $json, array $pairs): array
    {
        $results = [];
        foreach ((new ContrastChecker())->check($this->core->load($json)) as $r) {
            $results[$r->pair->fg . '|' . $r->pair->bg . '|' . $r->pair->rule][] = $r;
        }
        $out = [];
        foreach ($pairs as $p) {
            $worst = null;
            $pass = true;
            foreach ($results[$p['target'] . '|' . $p['rule']] ?? [] as $r) {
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
            $out[] = $p + [
                'status' => self::ADDED,
                'message' => '',
                'ratio' => $worst?->ratio,
                'required' => ContrastChecker::required($p['rule']),
                'scheme' => $worst?->scheme,
                'pass' => $pass && $worst !== null,
            ];
        }

        return $out;
    }

    /** @return list<string> the draft's validation errors, as text */
    private function errors(string $json): array
    {
        try {
            return array_map(fn ($i) => $i->message, $this->core->validate($this->core->load($json))->errors());
        } catch (\Throwable $e) {
            return [$e->getMessage()];
        }
    }

    /** @param array<string, string> $modes */
    private static function scheme(\stdClass $doc, string $name, array $modes): ?string
    {
        $schemes = $doc->{'$extensions'}->variflow->schemes ?? null;
        if (! $schemes instanceof \stdClass) {
            return null;
        }
        foreach (array_keys(get_object_vars($schemes)) as $slug) {
            if (strcasecmp((string) $slug, $name) === 0 || strcasecmp($modes[$slug] ?? '', $name) === 0) {
                return (string) $slug;
            }
        }

        return null;
    }

    private static function find(\stdClass $doc, string $name): ?\stdClass
    {
        $node = $doc;
        foreach (explode('.', $name) as $segment) {
            if (str_starts_with($segment, '$')) {
                return null;
            }
            $next = $node->$segment ?? null;
            if (! $next instanceof \stdClass) {
                return null;
            }
            $node = $next;
        }

        return $node === $doc ? null : $node;
    }

    /** Sets a key, as the node's first member when it's new (where a hand-written file has it). */
    private static function first(\stdClass $node, string $key, mixed $value): void
    {
        if (property_exists($node, $key)) {
            $node->$key = $value;

            return;
        }
        $rest = get_object_vars($node);
        foreach (array_keys($rest) as $k) {
            unset($node->$k);
        }
        $node->$key = $value;
        foreach ($rest as $k => $v) {
            $node->$k = $v;
        }
    }

    /** $extensions.variflow of a node, made when missing (on a group, before its tokens). */
    private static function meta(\stdClass $node, bool $group): \stdClass
    {
        if (! ($node->{'$extensions'} ?? null) instanceof \stdClass) {
            if ($group) {
                $rest = get_object_vars($node);
                $description = $rest['$description'] ?? null;
                foreach (array_keys($rest) as $k) {
                    unset($node->$k);
                }
                if ($description !== null) {
                    $node->{'$description'} = $description;
                    unset($rest['$description']);
                }
                $node->{'$extensions'} = new \stdClass();
                foreach ($rest as $k => $v) {
                    $node->$k = $v;
                }
            } else {
                $node->{'$extensions'} = new \stdClass();
            }
        }
        if (! ($node->{'$extensions'}->variflow ?? null) instanceof \stdClass) {
            $node->{'$extensions'}->variflow = new \stdClass();
        }

        return $node->{'$extensions'}->variflow;
    }

    /** Where a spring's Bézier fallback came from, in words. @param ?list<int|float> $curve the extras file's */
    private static function fallback(string $source, ?array $curve): string
    {
        return match ($source) {
            'extras' => sprintf('fallback cubic-bezier(%s)', implode(', ', $curve ?? [])),
            'export' => 'fallback not needed (the export has its own curve)',
            default => 'fallback fitted to the spring (the file gives none)',
        };
    }

    /** What a $extensions.variflow key adds, in words. */
    public static function describe(string $key, mixed $value): string
    {
        return match (true) {
            $key === 'presets' && is_array($value) => sprintf('%d layout preset%s (%s)', count($value), count($value) === 1 ? '' : 's', implode(', ', array_filter(array_map(fn ($p) => is_array($p) ? (string) ($p['name'] ?? '') : '', $value)))),
            $key === 'variants' && is_array($value) => sprintf('%d variant%s (%s)', count($value), count($value) === 1 ? '' : 's', implode(', ', array_map('strval', array_keys($value)))),
            $key === 'defaultVariant' && is_scalar($value) => 'default variant ' . $value,
            $key === 'hidden' => $value === true ? 'hidden' : 'hidden: ' . json_encode($value),
            in_array($key, ['label', 'tier'], true) && is_scalar($value) => sprintf('%s "%s"', $key, $value),
            default => $key,
        };
    }

    /** @param array<string, mixed> $line @return array<string, mixed> */
    private static function conflict(array $line, string $message): array
    {
        return ['status' => self::CONFLICT, 'message' => $message] + $line;
    }

    /**
     * File, schemes, groups, tokens, pairs; the extras file's own order within each.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $lines): array
    {
        $rank = ['file' => 0, 'scheme' => 1, 'group' => 2, 'token' => 3, 'pair' => 4];
        usort($lines, fn ($a, $b) => [$rank[$a['kind']] ?? 5, $a['seq'] ?? 0] <=> [$rank[$b['kind']] ?? 5, $b['seq'] ?? 0]);

        return array_map(function ($l) {
            unset($l['seq']);

            return $l;
        }, $lines);
    }
}
