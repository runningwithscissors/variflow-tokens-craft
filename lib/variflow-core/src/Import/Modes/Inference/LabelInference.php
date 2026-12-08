<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

use BisonDigital\Variflow\Core\Model\Naming;

/**
 * Editor labels, written into the draft so they're easy to edit later. The label is Variflow's
 * readable name, the one the fieldtype falls back to (the last two segments: "Surface default"),
 * made from the name as exported when that reads better: a name with spaces or capitals ("Brand
 * Name", "primaryHover") keeps its words. A label the export already has is never replaced.
 */
final class LabelInference
{
    /** @return array{proposals: list<Proposal>, notInferred: list<array{kind: string, target: string, reason: string}>} */
    public function run(Draft $draft): array
    {
        $proposals = [];
        foreach ($draft->names() as $name) {
            $existing = $draft->meta($name, 'label');
            if (is_string($existing) && trim($existing) !== '') {
                continue;
            }
            [$label, $reason] = self::labelFor($name, $draft->originals[$name] ?? null);
            $proposals[] = new Proposal(InferenceOptions::LABEL, $name, $label, $reason);
        }

        return ['proposals' => $proposals, 'notInferred' => []];
    }

    /**
     * @param ?list<string> $original the name's segments as exported, when they changed
     * @return array{0: string, 1: string} label, reason
     */
    public static function labelFor(string $name, ?array $original = null): array
    {
        $segments = $original ?? explode('.', $name);
        $words = array_slice($segments, -2);
        $readable = implode(' ', array_map([self::class, 'words'], $words));
        $readable = trim((string) preg_replace('/\s+/', ' ', $readable));
        if ($original !== null && $readable !== '') {
            return [self::upperFirst($readable), sprintf('From the exported name "%s".', implode('/', $original))];
        }
        if (preg_match('/[a-z][A-Z]/', implode('', $words)) === 1) {
            return [self::upperFirst(strtolower($readable)), sprintf('Readable name from %s, its words split.', $name)];
        }

        return [Naming::label($name), sprintf('Readable name from %s.', $name)];
    }

    /** "primaryHover" → "primary Hover", "on-primary" → "on primary". */
    private static function words(string $segment): string
    {
        $s = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $segment);

        return (string) preg_replace('/[\s_-]+/', ' ', $s);
    }

    private static function upperFirst(string $s): string
    {
        return function_exists('mb_strtoupper')
            ? mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1)
            : ucfirst($s);
    }
}
