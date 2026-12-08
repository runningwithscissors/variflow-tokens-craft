<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\TokenType;

/**
 * Applies review decisions to a fresh ImportDraft (see ImportDraft::apply()).
 *
 * Order: promote unclassified :root properties, then retype, rename and re-tier, then leave out
 * excluded tokens (aliases to them take their value), then refuse colliding names, then rebuild
 * aliases and scheme overrides under the final names. A decision that can't be carried out is
 * left undone and reported, so the result always validates.
 */
final class DraftEditor
{
    /** @var array<string, string> */
    private array $errors = [];
    /** @var list<string> */
    private array $notes = [];

    public function __construct(private readonly ImportDraft $draft, private readonly ValueGuesser $guesser)
    {
    }

    public function apply(Classification $c): ImportDraft
    {
        $this->errors = [];
        $this->notes = $this->draft->notes;

        // Rows by original property: name, type, tier, value, alias target (original) or null.
        $rows = [];
        $suggested = [];
        foreach ($this->draft->tokens as $t) {
            $rows[$t->originalName] = [
                'token' => $t,
                'name' => $t->suggestedName,
                'type' => $t->type,
                'tier' => $t->tier,
                'value' => $t->value,
                'variflow' => $t->variflow,
                'alias' => $t->references[0] ?? null,
                'confidence' => $t->confidence,
                'custom' => false,
                'retyped' => false,
                'include' => ($c->for($t->originalName)['include'] ?? true) === true,
            ];
            $suggested[$t->suggestedName] = $t->originalName;
        }

        // 1. Promote unclassified :root properties a person included and gave a type.
        $unclassified = [];
        $onRoot = [];
        foreach ($this->draft->unclassified as $u) {
            if ($u['context'] === ':root') {
                $onRoot[$u['original']] = true;
            }
        }
        foreach ($this->draft->unclassified as $u) {
            $o = $u['original'];
            if (($c->for($o)['include'] ?? false) !== true || isset($rows[$o])) {
                $unclassified[] = $u;
                continue;
            }
            if ($u['context'] !== ':root') {
                if (! isset($onRoot[$o])) {
                    $this->errors[$o] = 'Only a property set on :root can become a token; this one is ' . $u['context'] . '.';
                }
                $unclassified[] = $u;
                continue;
            }
            $type = $c->type($o);
            if ($type === null) {
                $this->errors[$o] = 'Pick a type to include it.';
                $unclassified[] = $u;
                continue;
            }
            $guess = $this->guesser->guessAs($type, $o, $u['value']);
            if (isset($guess['reason'])) {
                $this->errors[$o] = ucfirst($guess['reason']) . '.';
                $unclassified[] = $u;
                continue;
            }
            $name = CssImporter::nameFor($o, $this->draft->strippedPrefix);
            $base = $name;
            for ($n = 2; isset($suggested[$name]) || $this->groupClash($name, array_keys($suggested)); $n++) {
                $name = $base . '-' . $n;
            }
            $suggested[$name] = $o;
            $token = new DraftToken($o, $u['value'], $name, $type->value, 'primitive', $guess['value'], [], 'manual', $guess['variflow'] ?? []);
            $rows[$o] = ['token' => $token, 'name' => $name, 'type' => $type->value, 'tier' => 'primitive', 'value' => $guess['value'], 'variflow' => $guess['variflow'] ?? [], 'alias' => null, 'confidence' => 'manual', 'custom' => false, 'retyped' => false, 'include' => true];
        }

        // 2. Retype, rename, re-tier.
        foreach ($rows as $o => &$row) {
            $d = $c->for($o);
            if (isset($d['type']) && $d['type'] !== $row['type']) {
                if ($row['alias'] !== null) {
                    $this->errors[$o] = sprintf('Its type comes from %s, which it refers to.', $row['alias']);
                } else {
                    $guess = $this->guesser->guessAs(TokenType::from($d['type']), $o, $row['token']->rawValue);
                    if (isset($guess['reason'])) {
                        $this->errors[$o] = ucfirst($guess['reason']) . '.';
                    } else {
                        $row['type'] = $d['type'];
                        $row['value'] = $guess['value'];
                        $row['variflow'] = $guess['variflow'] ?? [];
                        $row['confidence'] = 'manual';
                        $row['retyped'] = true;
                    }
                }
            }
            if (isset($d['tier'])) {
                $row['tier'] = $d['tier'];
            }
            if (isset($d['name']) && $d['name'] !== $row['name']) {
                if (! Naming::isValidName($d['name'])) {
                    $this->errors[$o] = sprintf('"%s" isn\'t a valid token name: use letters, digits, "-" and "_", with "." between groups.', $d['name']);
                } else {
                    $row['name'] = $d['name'];
                    $row['custom'] = true;
                }
            }
        }
        unset($row);

        // 3. Leave out excluded tokens; an alias to one takes the value it stood for.
        foreach ($rows as $o => &$row) {
            if (! $row['include'] || $row['alias'] === null) {
                continue;
            }
            $target = $row['alias'];
            $seen = [];
            while (isset($rows[$target]) && ! $rows[$target]['include'] && $rows[$target]['alias'] !== null && ! isset($seen[$target])) {
                $seen[$target] = true;
                $target = $rows[$target]['alias'];
            }
            if (! isset($rows[$target])) {
                continue;
            }
            if ($target !== $row['alias']) {
                $this->notes[] = sprintf('%s now refers to %s, because %s was left out.', $o, $target, $row['alias']);
            }
            if ($rows[$target]['include']) {
                $row['alias'] = $target;
            } else {
                $this->notes[] = sprintf('%s keeps the value of %s, which was left out.', $o, $target);
                $row['alias'] = null;
                $row['value'] = $rows[$target]['value'];
                $row['variflow'] = $rows[$target]['variflow'];
                $row['type'] = $rows[$target]['type'];
                $row['tier'] = $row['tier'] === 'semantic' && ! isset($c->for($o)['tier']) ? 'primitive' : $row['tier'];
            }
        }
        unset($row);

        // 4. Collisions: a person's name that clashes goes back to the suggestion.
        do {
            $changed = false;
            $byCss = [];
            foreach ($rows as $o => $row) {
                if ($row['include']) {
                    $byCss[Naming::cssName($row['name'], 'vf')][] = $o;
                }
            }
            $names = array_map(fn ($o) => $rows[$o]['name'], array_merge(...array_values($byCss ?: [[]])));
            foreach ($rows as $o => &$row) {
                if (! $row['include'] || ! $row['custom']) {
                    continue;
                }
                $same = array_values(array_diff($byCss[Naming::cssName($row['name'], 'vf')] ?? [], [$o]));
                $group = $this->groupClash($row['name'], $names);
                if ($same !== [] || $group) {
                    $this->errors[$o] = $same !== []
                        ? sprintf('"%s" is already used by %s.', $row['name'], $same[0])
                        : sprintf('"%s" can\'t be a token and a group of tokens at the same time.', $row['name']);
                    $row['name'] = $row['token']->suggestedName;
                    $row['custom'] = false;
                    $changed = true;
                    break;
                }
            }
            unset($row);
        } while ($changed);

        // 5. Final types follow alias chains.
        $typeOf = function (string $o) use ($rows): ?string {
            $seen = [];
            while (isset($rows[$o]) && $rows[$o]['alias'] !== null && ! isset($seen[$o])) {
                $seen[$o] = true;
                $o = $rows[$o]['alias'];
            }

            return $rows[$o]['type'] ?? null;
        };

        $tokens = [];
        $excluded = [];
        foreach ($rows as $o => $row) {
            $alias = $row['alias'];
            $token = new DraftToken(
                $o,
                $row['token']->rawValue,
                $row['name'],
                $alias === null ? $row['type'] : (string) $typeOf($o),
                $row['tier'],
                $alias === null ? $row['value'] : '{' . $rows[$alias]['name'] . '}',
                $alias === null ? [] : [$alias],
                $row['confidence'],
                $alias === null ? $row['variflow'] : [],
            );
            if ($row['include']) {
                $tokens[] = $token;
            } else {
                $excluded[] = $token;
                $unclassified[] = ['original' => $o, 'value' => $row['token']->rawValue, 'reason' => 'left out during review', 'context' => ':root'];
            }
        }

        // 6. Scheme overrides under the final names.
        $schemes = [];
        foreach ($this->draft->schemes as $scheme => $overrides) {
            foreach ($overrides as $name => $value) {
                $o = $suggested[$name] ?? null;
                if ($o === null || ! isset($rows[$o])) {
                    continue;
                }
                $row = $rows[$o];
                if (! $row['include']) {
                    $this->notes[] = sprintf('Scheme "%s" no longer overrides %s, which was left out.', $scheme, $o);
                    continue;
                }
                if (is_string($value) && preg_match('/^\{(.+)\}$/', $value, $m) === 1) {
                    $target = $suggested[$m[1]] ?? null;
                    while ($target !== null && isset($rows[$target]) && ! $rows[$target]['include'] && $rows[$target]['alias'] !== null) {
                        $target = $rows[$target]['alias'];
                    }
                    if ($target === null || ! isset($rows[$target]) || $typeOf($target) !== $typeOf($o)) {
                        $this->notes[] = sprintf('Scheme "%s" no longer overrides %s: what it pointed at was left out or changed type.', $scheme, $o);
                        continue;
                    }
                    $schemes[$scheme][$row['name']] = $rows[$target]['include'] ? '{' . $rows[$target]['name'] . '}' : $rows[$target]['value'];
                    continue;
                }
                if ($row['retyped'] || $typeOf($o) !== $this->typeOfOriginal($o)) {
                    $this->notes[] = sprintf('Scheme "%s" no longer overrides %s, because its type changed.', $scheme, $o);
                    continue;
                }
                $schemes[$scheme][$row['name']] = $value;
            }
        }
        ksort($schemes, SORT_STRING);

        return new ImportDraft($tokens, $schemes, $unclassified, $this->draft->strippedPrefix, array_values(array_unique($this->notes)), $excluded, $this->errors);
    }

    private function typeOfOriginal(string $original): ?string
    {
        foreach ($this->draft->tokens as $t) {
            if ($t->originalName === $original) {
                return $t->type;
            }
        }

        return null;
    }

    /** @param list<string> $names whether $name is a group of another name, or the other way round */
    private function groupClash(string $name, array $names): bool
    {
        $lower = strtolower($name);
        foreach ($names as $other) {
            $other = strtolower($other);
            if ($other !== $lower && (str_starts_with($other, $lower . '.') || str_starts_with($lower, $other . '.'))) {
                return true;
            }
        }

        return false;
    }
}
