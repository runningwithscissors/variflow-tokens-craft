<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes\Inference;

use BisonDigital\Variflow\Core\Change\JsonPrinter;
use BisonDigital\Variflow\Core\Import\Modes\TokenTree;
use BisonDigital\Variflow\Core\Model\Value\Color;
use BisonDigital\Variflow\Core\Variflow;

/**
 * Phase 8g: after a design-token import has merged the modes into a draft, infer what an export
 * has no place for — editor labels, tiers, contrast pairs and derive rules — and write the
 * proposals the developer kept.
 *
 * Inference only adds metadata and rules that reproduce the imported values: after applying, every
 * token is resolved again in every scheme, and a derive rule that moves any value by more than
 * DeriveFit::THRESHOLD is dropped and listed. Nothing the export already says (a label, a tier, a
 * derive rule) is replaced, and nothing is inferred from colour values without a naming signal.
 */
final class Inference
{
    public function __construct(private readonly Variflow $core = new Variflow())
    {
    }

    /**
     * @param array{labels?: array<string, string>, missing?: array<string, array<string, true>>, layers?: array<string, list<array{0: string, 1: string}>>, originals?: array<string, list<string>>, format?: string} $context
     * @return array{json: string, result: InferenceResult}
     */
    public function run(string $json, InferenceOptions $options, array $context = []): array
    {
        $enabled = [];
        foreach (InferenceOptions::KINDS as $kind) {
            $enabled[$kind] = $options->enabled($kind);
        }
        try {
            return $this->infer($json, $options, $context, $enabled);
        } catch (\Throwable $e) {
            // Never expected; an import without inference is still a good import.
            return ['json' => $json, 'result' => new InferenceResult(array_fill_keys(InferenceOptions::KINDS, false), [], [[
                'kind' => InferenceOptions::LABEL, 'target' => '', 'reason' => 'Inference stopped: ' . $e->getMessage(),
            ]])];
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, bool>  $enabled
     * @return array{json: string, result: InferenceResult}
     */
    private function infer(string $json, InferenceOptions $options, array $context, array $enabled): array
    {
        $doc = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $draft = new Draft(
            $doc,
            $this->core->load($json),
            $this->core,
            $context['labels'] ?? [],
            $context['missing'] ?? [],
            $context['layers'] ?? [],
            $context['originals'] ?? [],
            $context['format'] ?? 'dtcg',
        );
        $accept = fn (Proposal $p) => $p->withAccepted($options->accepts($p->id()));

        $derive = (new DeriveInference())->run($draft);
        $deriveProposals = array_map($accept, $derive['proposals']);
        $notInferred = $derive['notInferred'];
        $mixTarget = $derive['mixTarget'];

        // Derive rules first: a rule that would move a value is dropped before anything else is built on it.
        for ($round = 0; $round < 5; $round++) {
            $active = $enabled[InferenceOptions::DERIVE] ? array_filter($deriveProposals, fn (Proposal $p) => $p->accepted) : [];
            if ($active === []) {
                break;
            }
            $trial = $this->apply($doc, $draft, [], $active, $mixTarget, $enabled);
            $drifted = $this->drift($draft, $trial);
            if ($drifted === []) {
                break;
            }
            $culprits = array_filter($active, fn (Proposal $p) => isset($drifted[$p->target]));
            if ($culprits === []) {
                $culprits = $active;
            }
            foreach ($culprits as $p) {
                $notInferred[] = ['kind' => InferenceOptions::DERIVE, 'target' => $p->target, 'reason' => sprintf('The rule (%s) would change its value: %s.', $p->detail['formula'] ?? '', $drifted[$p->target] ?? 'it moves a value that depends on it')];
            }
            $ids = array_flip(array_map(fn (Proposal $p) => $p->id(), $culprits));
            $deriveProposals = array_values(array_filter($deriveProposals, fn (Proposal $p) => ! isset($ids[$p->id()])));
        }
        $acceptedDerive = $enabled[InferenceOptions::DERIVE] ? array_values(array_filter($deriveProposals, fn (Proposal $p) => $p->accepted)) : [];
        $usesTarget = array_filter($acceptedDerive, fn (Proposal $p) => ($p->value['mix'] ?? null) === '{' . DeriveInference::MIX_TARGET . '}');
        if ($usesTarget === []) {
            $mixTarget = null;
        }

        $derived = [];
        foreach ($acceptedDerive as $p) {
            $derived[$p->target] = (string) $p->value['from'];
        }
        $tiers = (new TierInference())->run($draft, $derived);
        $tierProposals = array_map($accept, $tiers['proposals']);
        $primitive = array_keys(array_filter($tiers['perToken'], fn ($t) => $t['tier'] === 'primitive' && in_array($t['code'], ['collection', 'group'], true)));
        $pairs = (new PairInference($this->core))->run($draft, $primitive);
        $labels = (new LabelInference())->run($draft);

        $all = [
            ...array_map($accept, $labels['proposals']),
            ...$tierProposals,
            ...array_map($accept, $pairs['proposals']),
            ...$deriveProposals,
        ];
        $notInferred = [...$notInferred, ...$tiers['notInferred'], ...$pairs['notInferred']];

        $write = array_values(array_filter($all, fn (Proposal $p) => $p->accepted && $enabled[$p->kind] && $p->kind !== InferenceOptions::DERIVE));
        $out = $this->apply($doc, $draft, $write, $acceptedDerive, $mixTarget, $enabled);
        $outJson = JsonPrinter::pretty($out) . "\n";

        // Belt and braces: the draft must still validate. If it doesn't, write what the export gave.
        $report = $this->core->validate($this->core->load($outJson));
        if ($report->errors() !== []) {
            $notInferred[] = ['kind' => InferenceOptions::LABEL, 'target' => '', 'reason' => 'The inferred draft didn\'t validate, so nothing was inferred: ' . $report->errors()[0]->message];

            return ['json' => $json, 'result' => new InferenceResult(array_fill_keys(InferenceOptions::KINDS, false), $all, $notInferred)];
        }

        $counts = [];
        $reasons = [];
        if ($enabled[InferenceOptions::TIER]) {
            foreach ($tierProposals as $p) {
                if ($p->accepted) {
                    $counts[$p->value] = ($counts[$p->value] ?? 0) + (int) ($p->detail['tokens'] ?? 1);
                    foreach ($p->detail['reasons'] ?? [] as $code => $n) {
                        $reasons[$code] = ($reasons[$code] ?? 0) + $n;
                    }
                }
            }
        }

        return ['json' => $outJson, 'result' => new InferenceResult(
            $enabled,
            $all,
            $notInferred,
            $counts,
            $reasons,
            $mixTarget['name'] ?? null,
            (bool) ($mixTarget['created'] ?? false),
        )];
    }

    /**
     * A copy of the draft with the proposals written in.
     *
     * @param list<Proposal> $write labels, tiers and pairs
     * @param array<Proposal> $derive accepted derive rules
     * @param ?array{name: string, created: bool, assignment: array<string, string>} $mixTarget
     * @param array<string, bool> $enabled
     */
    private function apply(\stdClass $doc, Draft $draft, array $write, array $derive, ?array $mixTarget, array $enabled): \stdClass
    {
        $doc = TokenTree::copy($doc);
        $schemes = $doc->{'$extensions'}->variflow->schemes ?? null;

        foreach ($derive as $p) {
            $node = self::find($doc, $p->target);
            if ($node === null) {
                continue;
            }
            self::meta($node)->derive = (object) $p->value;
            if ($schemes instanceof \stdClass) {
                foreach (get_object_vars($schemes) as $scheme) {
                    if (($scheme->overrides ?? null) instanceof \stdClass) {
                        unset($scheme->overrides->{$p->target});
                    }
                }
            }
        }
        if ($mixTarget !== null && $mixTarget['created'] && $derive !== []) {
            $default = $draft->schemes[0] ?? '';
            $hex = fn (string $k) => $k === 'white' ? '#ffffff' : '#000000';
            $node = (object) ['$type' => 'color', '$value' => $hex($mixTarget['assignment'][$default] ?? 'black')];
            $meta = new \stdClass();
            if ($enabled[InferenceOptions::LABEL]) {
                $meta->label = 'Mix target';
            }
            if ($enabled[InferenceOptions::TIER]) {
                $meta->tier = 'semantic';
            }
            $node->{'$description'} = 'What hover and pressed shades mix toward: black or white per scheme. Added by the import.';
            if (get_object_vars($meta) !== []) {
                $node->{'$extensions'} = (object) ['variflow' => $meta];
            }
            $doc->color ??= new \stdClass();
            $doc->color->mix ??= new \stdClass();
            $doc->color->mix->target = $node;
            if ($schemes instanceof \stdClass) {
                foreach ($mixTarget['assignment'] as $scheme => $keyword) {
                    if ($scheme !== $default && isset($schemes->$scheme) && $keyword !== ($mixTarget['assignment'][$default] ?? 'black')) {
                        $schemes->$scheme->overrides ??= new \stdClass();
                        $schemes->$scheme->overrides->{DeriveInference::MIX_TARGET} = $hex($keyword);
                    }
                }
            }
        }

        $pairs = [];
        foreach ($write as $p) {
            if ($p->kind === InferenceOptions::LABEL) {
                $node = self::find($doc, $p->target);
                if ($node !== null) {
                    self::meta($node)->label = $p->value;
                }
            } elseif ($p->kind === InferenceOptions::TIER) {
                $node = self::find($doc, $p->target, ($p->detail['scope'] ?? 'token') === 'group');
                if ($node !== null) {
                    self::meta($node, ($p->detail['scope'] ?? 'token') === 'group')->tier = $p->value;
                }
            } elseif ($p->kind === InferenceOptions::PAIR) {
                $pairs[] = (object) $p->value;
            }
        }
        if ($pairs !== []) {
            $doc->{'$extensions'} ??= new \stdClass();
            $doc->{'$extensions'}->variflow ??= new \stdClass();
            $doc->{'$extensions'}->variflow->contrastPairs = $pairs;
        }

        return $doc;
    }

    /** A token (or, with $group, a group) node by dotted name. */
    private static function find(\stdClass $doc, string $name, bool $group = false): ?\stdClass
    {
        $node = $doc;
        foreach (explode('.', $name) as $segment) {
            $next = $node->$segment ?? null;
            if (! $next instanceof \stdClass) {
                return null;
            }
            $node = $next;
        }

        return TokenTree::isToken($node) === ! $group ? $node : null;
    }

    /** $extensions.variflow of a node, made when missing; on a group it's written first. */
    private static function meta(\stdClass $node, bool $first = false): \stdClass
    {
        if (! ($node->{'$extensions'} ?? null) instanceof \stdClass) {
            if ($first) {
                $rest = get_object_vars($node);
                foreach (array_keys($rest) as $k) {
                    unset($node->$k);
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

    /**
     * Tokens whose value moves after applying: colours by more than the ΔE threshold, anything
     * else at all.
     *
     * @return array<string, string> token => what changed
     */
    private function drift(Draft $draft, \stdClass $trial): array
    {
        $set = $this->core->load(JsonPrinter::pretty($trial));
        $out = [];
        foreach ($draft->names() as $name) {
            foreach ($draft->schemes as $scheme) {
                $before = $draft->resolved($name, $scheme);
                $r = $this->core->resolve($set, $name, $scheme);
                $after = $r->resolved ? $r->value : null;
                if ($before === null && $after === null) {
                    continue;
                }
                if ($before instanceof Color && $after instanceof Color) {
                    $d = DeriveFit::distance($before, $after);
                    if ($d > DeriveFit::THRESHOLD) {
                        $out[$name] = sprintf('ΔE %s in %s', is_finite($d) ? sprintf('%.1f', $d) : 'over 100 (its opacity changes)', $draft->label($scheme));
                        break;
                    }
                    continue;
                }
                if ($before === null || $after === null || json_encode($before->toArray()) !== json_encode($after->toArray())) {
                    $out[$name] = sprintf('it no longer resolves the same in %s', $draft->label($scheme));
                    break;
                }
            }
        }

        return $out;
    }
}
