<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

use BisonDigital\Variflow\Core\Exception\InvalidPatchRequest;
use BisonDigital\Variflow\Core\Exception\UnsupportedSource;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Origin;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;

/**
 * Builds rename and deprecate patches against the one file that defines a token.
 *
 * The token set is the whole picture (base + site) used to check the request; only $fileJson is
 * patched. References in the other file keep working through the rename alias.
 */
final class PatchBuilder
{
    private const VARIFLOW = ['$extensions', 'variflow'];

    public function __construct(private readonly JsonSplicer $splicer = new JsonSplicer())
    {
    }

    public function rename(TokenSet $set, string $fileJson, string $from, string $to): JsonPatch
    {
        [$doc, $fromPath] = $this->prepare($set, $fileJson, $from);
        $this->checkNewName($set, $from, $to);
        $toPath = Naming::segments($to);

        $ops = [];
        $raw = [];

        // 1. Add the token at its new path, creating missing groups. Reuse its original text.
        $node = JsonPointer::get($doc, JsonPointer::build($fromPath));
        $existing = $this->deepestExisting($doc, $toPath);
        if ($existing === count($toPath) - 2) {
            // Every parent group exists.
            $index = JsonText::index($fileJson);
            $at = $index->nodes[JsonPointer::build($fromPath)];
            $raw[0] = ['text' => substr($fileJson, $at['start'], $at['end'] - $at['start']), 'indent' => $index->lineIndent((int) $at['keyStart'])];
            $ops[] = ['op' => 'add', 'path' => JsonPointer::build($toPath), 'value' => $node];
        } else {
            // Add the first missing group, holding the rest of the path.
            $ops[] = ['op' => 'add', 'path' => JsonPointer::build(array_slice($toPath, 0, $existing + 2)), 'value' => $this->wrap($node, array_slice($toPath, $existing + 2))];
        }
        $doc = JsonPointer::apply($doc, [end($ops)]);

        // 2. Remove the old path, and any group it leaves empty.
        $removePath = $fromPath;
        while (count($removePath) > 1) {
            $parent = JsonPointer::get($doc, JsonPointer::build(array_slice($removePath, 0, -1)));
            $others = array_filter(array_keys(get_object_vars($parent)), fn ($k) => $k !== end($removePath) && ! str_starts_with((string) $k, '$'));
            if ($others !== []) {
                break;
            }
            array_pop($removePath);
        }
        $ops[] = ['op' => 'remove', 'path' => JsonPointer::build($removePath)];
        $doc = JsonPointer::apply($doc, [end($ops)]);

        // 3. Record the rename, creating $extensions.variflow.renames as needed.
        $renamesPath = [...self::VARIFLOW, 'renames'];
        $existing = $this->deepestExisting($doc, $renamesPath);
        if ($existing === count($renamesPath) - 1) {
            $ops[] = ['op' => 'add', 'path' => JsonPointer::build([...$renamesPath, $from]), 'value' => $to];
        } else {
            $ops[] = ['op' => 'add', 'path' => JsonPointer::build(array_slice($renamesPath, 0, $existing + 2)), 'value' => $this->wrap($to, [...array_slice($renamesPath, $existing + 2), $from])];
        }
        $doc = JsonPointer::apply($doc, [end($ops)]);

        // 4. Rewrite every reference to the old name in this file.
        foreach ($this->referenceRewrites($doc, $from, $to) as $op) {
            $ops[] = $op;
            $doc = JsonPointer::apply($doc, [$op]);
        }

        return $this->patch($set, $fileJson, $from, $ops, $raw);
    }

    public function deprecate(TokenSet $set, string $fileJson, string $name, ?string $replacement): JsonPatch
    {
        [$doc, $path] = $this->prepare($set, $fileJson, $name);
        if ($replacement !== null) {
            if ($replacement === $name || ! $set->has($replacement)) {
                throw new InvalidPatchRequest(sprintf('The replacement "%s" must be another token that exists.', $replacement));
            }
        }
        $pointer = JsonPointer::build([...$path, '$deprecated']);
        $op = JsonPointer::has($doc, $pointer) ? 'replace' : 'add';

        return $this->patch($set, $fileJson, $name, [['op' => $op, 'path' => $pointer, 'value' => $replacement === null ? true : 'Use ' . $replacement . '.']], []);
    }

    /**
     * @return array{0: \stdClass, 1: list<string>} the decoded file and the token's path in it
     */
    private function prepare(TokenSet $set, string $fileJson, string $name): array
    {
        if ($set->sourceFormat === TokenSet::FORMAT_TOKENS_STUDIO) {
            throw new UnsupportedSource('This token set comes from Tokens Studio. Make the change in Tokens Studio and export again.');
        }
        if (! $set->has($name)) {
            throw new InvalidPatchRequest(sprintf('"%s" isn\'t a token in this set.', $name));
        }
        try {
            $doc = json_decode($fileJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidPatchRequest('The file isn\'t valid JSON: ' . $e->getMessage());
        }
        $path = Naming::segments($name);
        $node = JsonPointer::has($doc, JsonPointer::build($path)) ? JsonPointer::get($doc, JsonPointer::build($path)) : null;
        if (! $doc instanceof \stdClass || ! $node instanceof \stdClass || ! property_exists($node, '$value')) {
            throw new InvalidPatchRequest(sprintf('"%s" isn\'t defined in this file. Patch the file it comes from (%s).', $name, $set->get($name)?->origin->value));
        }

        return [$doc, $path];
    }

    private function checkNewName(TokenSet $set, string $from, string $to): void
    {
        $refuse = fn (string $why) => throw new InvalidPatchRequest(sprintf('Can\'t rename "%s" to "%s": %s.', $from, $to, $why));
        if ($from === $to) {
            $refuse('the names are the same');
        }
        if (! Naming::isValidName($to)) {
            $refuse('that isn\'t a valid token name');
        }
        if ($set->has($to) || isset($set->renames[$to])) {
            $refuse('that name is already used');
        }
        foreach (array_keys($set->tokens) as $name) {
            if ($name !== $from && (str_starts_with($name, $to . '.') || str_starts_with($to, $name . '.'))) {
                $refuse(sprintf('it would clash with the path of "%s"', $name));
            }
            if ($name !== $from && Naming::cssName($name, 'vf') === Naming::cssName($to, 'vf')) {
                $refuse(sprintf('it compiles to the same CSS name as "%s"', $name));
            }
        }
        // A variant may only override its own group's tokens (1.3.0).
        foreach ($set->variantGroups as $group) {
            if ($group->owns($from) && ! $group->owns($to) && in_array($from, $group->overridden(), true)) {
                $refuse(sprintf('variants of "%s" override it, and it would leave that group', $group->group));
            }
        }
    }

    /**
     * Replace operations for every reference to $from: alias strings in values and composite
     * parts, derive.from/mix, scheme and variant override keys and values, contrast pairs and
     * rename targets.
     *
     * @return list<array{op: string, path: string, value?: mixed}>
     */
    private function referenceRewrites(\stdClass $doc, string $from, string $to): array
    {
        $ops = [];
        $alias = '{' . $from . '}';
        $rewrite = function (mixed $value, array $path) use (&$rewrite, &$ops, $alias, $to): void {
            if (is_string($value) && trim($value) === $alias) {
                $ops[] = ['op' => 'replace', 'path' => JsonPointer::build($path), 'value' => '{' . $to . '}'];
            } elseif ($value instanceof \stdClass || is_array($value)) {
                foreach ($value instanceof \stdClass ? get_object_vars($value) : $value as $k => $v) {
                    $rewrite($v, [...$path, (string) $k]);
                }
            }
        };
        $nameField = function (mixed $value, array $path) use (&$ops, $from, $to): void {
            if (is_string($value) && (trim($value) === $from || trim($value) === '{' . $from . '}')) {
                $ops[] = ['op' => 'replace', 'path' => JsonPointer::build($path), 'value' => str_contains($value, '{') ? '{' . $to . '}' : $to];
            }
        };

        // Variant overrides on a group (1.3.0): values, and the key when it names $from.
        $variants = function (\stdClass $node, array $path) use (&$ops, $rewrite, $doc, $from, $to): void {
            $list = $node->{'$extensions'}->variflow->variants ?? null;
            if (! $list instanceof \stdClass) {
                return;
            }
            foreach (get_object_vars($list) as $name => $variant) {
                $overrides = $variant instanceof \stdClass ? ($variant->overrides ?? null) : null;
                if (! $overrides instanceof \stdClass) {
                    continue;
                }
                $base = [...$path, '$extensions', 'variflow', 'variants', (string) $name, 'overrides'];
                foreach (get_object_vars($overrides) as $token => $raw) {
                    $rewrite($raw, [...$base, (string) $token]);
                }
                if (property_exists($overrides, $from)) {
                    $value = JsonPointer::get(JsonPointer::apply($doc, $ops), JsonPointer::build([...$base, $from]));
                    $ops[] = ['op' => 'remove', 'path' => JsonPointer::build([...$base, $from])];
                    $ops[] = ['op' => 'add', 'path' => JsonPointer::build([...$base, $to]), 'value' => $value];
                }
            }
        };

        // Token values and derive references, anywhere in the token tree.
        $walk = function (\stdClass $node, array $path) use (&$walk, $rewrite, $nameField, $variants): void {
            $variants($node, $path);
            foreach (get_object_vars($node) as $key => $child) {
                $key = (string) $key;
                if (! $child instanceof \stdClass || str_starts_with($key, '$')) {
                    continue;
                }
                $childPath = [...$path, $key];
                if (property_exists($child, '$value')) {
                    $rewrite($child->{'$value'}, [...$childPath, '$value']);
                    $derive = $child->{'$extensions'}->variflow->derive ?? null;
                    if ($derive instanceof \stdClass) {
                        $dp = [...$childPath, '$extensions', 'variflow', 'derive'];
                        $nameField($derive->from ?? null, [...$dp, 'from']);
                        $nameField($derive->mix ?? null, [...$dp, 'mix']);
                    }
                } else {
                    $walk($child, $childPath);
                }
            }
        };
        $walk($doc, []);

        $meta = $doc->{'$extensions'}->variflow ?? null;
        if ($meta instanceof \stdClass) {
            foreach (get_object_vars($meta->schemes ?? new \stdClass()) as $scheme => $def) {
                $overrides = $def->overrides ?? null;
                if (! $overrides instanceof \stdClass) {
                    continue;
                }
                $base = [...self::VARIFLOW, 'schemes', (string) $scheme, 'overrides'];
                foreach (get_object_vars($overrides) as $token => $raw) {
                    $rewrite($raw, [...$base, (string) $token]);
                }
                if (property_exists($overrides, $from)) {
                    $value = JsonPointer::get(JsonPointer::apply($doc, $ops), JsonPointer::build([...$base, $from]));
                    $ops[] = ['op' => 'remove', 'path' => JsonPointer::build([...$base, $from])];
                    $ops[] = ['op' => 'add', 'path' => JsonPointer::build([...$base, $to]), 'value' => $value];
                }
            }
            foreach (is_array($meta->contrastPairs ?? null) ? $meta->contrastPairs : [] as $i => $pair) {
                foreach (['fg', 'bg'] as $side) {
                    $nameField($pair->$side ?? null, [...self::VARIFLOW, 'contrastPairs', (string) $i, $side]);
                }
            }
            foreach (get_object_vars($meta->renames ?? new \stdClass()) as $old => $target) {
                if ((string) $old !== $from) {
                    $nameField($target, [...self::VARIFLOW, 'renames', (string) $old]);
                }
            }
        }

        return $ops;
    }

    /**
     * @param list<array{op: string, path: string, value?: mixed}> $ops
     * @param array<int, array{text: string, indent: string}>     $raw
     */
    private function patch(TokenSet $set, string $fileJson, string $name, array $ops, array $raw): JsonPatch
    {
        $origin = $set->get($name)?->origin ?? Origin::Site;
        $warnings = [];
        if ($origin === Origin::Base) {
            $warnings[] = sprintf('"%s" is defined in the base file, so this patch changes the base: every site using it sees the change.', $name);
        }
        $result = $this->splicer->apply($fileJson, $ops, $raw);
        if ($result['reformatted']) {
            $warnings[] = 'The change couldn\'t be spliced into the file as written, so the whole file was re-encoded. Review the formatting before committing.';
        }

        return new JsonPatch($ops, $origin->value, $warnings, $fileJson, $result['json'], $result['reformatted']);
    }

    /** Index of the deepest existing object along $path (-1 when even the first segment is missing). */
    private function deepestExisting(\stdClass $doc, array $path): int
    {
        $node = $doc;
        foreach ($path as $i => $segment) {
            if (! $node instanceof \stdClass || ! property_exists($node, $segment) || ! $node->$segment instanceof \stdClass) {
                return $i - 1;
            }
            $node = $node->$segment;
        }

        return count($path) - 1;
    }

    /** @param list<string> $path */
    private function wrap(mixed $value, array $path): mixed
    {
        foreach (array_reverse($path) as $segment) {
            $value = (object) [$segment => $value];
        }

        return $value;
    }
}
