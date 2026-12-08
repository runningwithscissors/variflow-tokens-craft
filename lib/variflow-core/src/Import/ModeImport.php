<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import;

use BisonDigital\Variflow\Core\Change\JsonPrinter;
use BisonDigital\Variflow\Core\Import\Modes\Extras;
use BisonDigital\Variflow\Core\Import\Modes\ExtrasMerge;
use BisonDigital\Variflow\Core\Import\Modes\FigmaMotion;
use BisonDigital\Variflow\Core\Import\Modes\Inference\Inference;
use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceOptions;
use BisonDigital\Variflow\Core\Import\Modes\ModeCatalog;
use BisonDigital\Variflow\Core\Import\Modes\ModeOptions;
use BisonDigital\Variflow\Core\Import\Modes\ModeReview;
use BisonDigital\Variflow\Core\Import\Modes\TokenTree;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Value\Typography;
use BisonDigital\Variflow\Core\Parser\DtcgParser;
use BisonDigital\Variflow\Core\Parser\TokensStudioNormaliser;
use BisonDigital\Variflow\Core\Variflow;

/**
 * Turns a design-token export with modes (Figma, Tokens Studio, a DTCG resolver) into one
 * Variflow token file: the default mode is the base, every other mode of the chosen group is a
 * scheme holding only the tokens whose value differs, references kept as references.
 *
 * - a token only some modes have joins the base from the first mode that has it (warned);
 * - a token whose $type differs between modes is skipped (reported);
 * - types and values Variflow can't read are skipped with the parser's own warnings;
 * - anything the draft still can't validate (a reference to a skipped token, say) is skipped
 *   and reported, so the draft always validates.
 *
 * A mode named like "Reduced" ("Reduced motion", "Reduce") on motion variables (1.5.0) isn't a
 * scheme: its values become the reduced-motion values (`motion.$extensions.variflow.reduced`),
 * used under prefers-reduced-motion, and the review says so.
 *
 * Then inference (Phase 8g, Modes\Inference) adds labels, tiers, contrast pairs and derive rules,
 * as the options allow. $description and every $extensions block (Figma's included) are kept.
 * Last, an extras file (Modes\Extras), when given, adds what the export can't carry: presets,
 * variants, scheme labels, descriptions, flags such as hidden, and the real contrast pairs.
 */
final class ModeImport
{
    private const SKIP_CODES = ['type_unsupported', 'expression_unsupported', 'feature_unsupported', 'value_invalid', 'structure_invalid', 'bezier_invalid', 'spring_invalid', 'transition_invalid'];
    private const FIGMA_ALIAS = 'com.figma.aliasData';
    private const FIGMA_TYPE = 'com.figma.type';
    /** The entries key the reduced-motion mode is read under, beside the real modes. */
    private const REDUCED_KEY = "\0reduced";
    /** Token types a reduced-motion mode may change. */
    private const MOTION_TYPES = ['duration', 'cubicBezier', 'transition'];

    /** @var list<array{code: string, message: string, token: ?string}> */
    private array $warnings = [];
    /** @var array<string, array{code: string, message: string, token: string}> */
    private array $skipped = [];

    public function __construct(private readonly Variflow $core = new Variflow())
    {
    }

    public function import(ModeCatalog $catalog, ModeOptions $options = new ModeOptions()): ModeReview
    {
        $this->warnings = [];
        $this->skipped = [];
        foreach ($catalog->notes as $note) {
            $this->warn('export_note', $note);
        }

        // -- a "Reduced" mode on motion variables: reduced-motion values, not a scheme (1.5.0) --
        $full = $catalog;
        $reducedModes = $this->reducedModes($catalog);
        if ($reducedModes !== []) {
            $groups = $catalog->groups;
            foreach ($reducedModes as $g => $mode) {
                unset($groups[$g][$mode]);
            }
            $catalog = new ModeCatalog($catalog->format, $catalog->layers, $catalog->common, $groups, $catalog->files, $catalog->notes, array_filter($catalog->defaults, fn ($m, $g) => ($reducedModes[$g] ?? null) !== $m, ARRAY_FILTER_USE_BOTH));
        }

        // -- which group becomes schemes, which mode is the default, what the others use ----------
        $candidates = $catalog->modeGroups();
        $group = null;
        if ($options->schemesFrom !== null && trim($options->schemesFrom) !== '' && isset($reducedModes[(string) $full->findGroup($options->schemesFrom)]) && count($catalog->groups[(string) $full->findGroup($options->schemesFrom)]) < 2) {
            // The group's only other mode was the reduced one: no schemes.
            $group = null;
        } elseif ($options->schemesFrom !== null && trim($options->schemesFrom) !== '') {
            $group = $catalog->findGroup($options->schemesFrom);
            if ($group === null || count($catalog->groups[$group]) < 2) {
                return $this->choose($catalog, 'schemes-from', sprintf('There\'s no mode group "%s" with two or more modes. Pick one of: %s.', $options->schemesFrom, $this->list($candidates)));
            }
        } elseif (count($candidates) === 1) {
            $group = $candidates[0];
        } elseif (count($candidates) > 1) {
            return $this->choose($catalog, 'schemes-from', sprintf('The export has %d mode groups (%s), and Variflow\'s schemes are one dimension. Pick the group whose modes become schemes; the others use one mode each.', count($candidates), $this->list($candidates)));
        }

        $default = null;
        if ($group !== null) {
            $modes = array_keys($catalog->groups[$group]);
            if ($options->default !== null && trim($options->default) !== '') {
                $default = $catalog->findMode($group, $options->default);
                if ($default === null) {
                    return $this->choose($catalog, 'default', sprintf('"%s" isn\'t a mode of %s. Pick one of: %s.', $options->default, $group, $this->list($modes)), $group);
                }
            } elseif (isset($catalog->defaults[$group])) {
                $default = $catalog->defaults[$group];
            } else {
                return $this->choose($catalog, 'default', sprintf('Pick the default mode of %s: %s. It becomes the base of the token file and the default scheme.', $group, $this->list($modes)), $group);
            }
        }

        $using = [];
        foreach ($catalog->groups as $name => $modes) {
            if ($name !== $group) {
                $using[$name] = $catalog->defaults[$name] ?? (string) array_key_first($modes);
            }
        }
        foreach ($options->use as $wantGroup => $wantMode) {
            $name = $catalog->findGroup((string) $wantGroup);
            $mode = $name === null ? null : $catalog->findMode($name, (string) $wantMode);
            if ($name === null || $mode === null || $name === $group) {
                return $this->choose($catalog, 'use', sprintf('"%s: %s" doesn\'t name another group and one of its modes.', $wantGroup, $wantMode), $group);
            }
            $using[$name] = $mode;
        }

        // -- each mode's tokens --------------------------------------------------------------
        $modes = $group === null ? [''] : array_keys($catalog->groups[$group]);
        if ($default !== null) {
            // The default scheme first, the others in the export's order.
            $modes = [$default, ...array_values(array_filter($modes, fn ($m) => $m !== $default))];
        }
        $raw = [];
        foreach ($modes as $mode) {
            $choice = $using;
            if ($group !== null) {
                $choice[$group] = $mode;
            }
            $tree = $catalog->tree($choice);
            $raw[$mode] = TokenTree::flatten($tree);
            $this->strays($tree, $mode);
        }
        foreach ($reducedModes as $g => $mode) {
            $choice = $using;
            if ($group !== null) {
                $choice[$group] = $default;
            }
            $choice[$g] = $mode;
            $raw[self::REDUCED_KEY . $g] = TokenTree::flatten($full->tree($choice));
        }
        $default ??= '';
        $exported = $raw;
        $raw = $this->restoreFigmaAliases($raw);
        [$entries, $names] = $this->sanitise($raw);
        $schemeNames = $this->schemeNames($group === null ? [] : $modes);
        [$entries, $fallbacks] = $this->motion($entries, $options->extras, $schemeNames, $default);
        $entries = $this->lineHeights($entries);
        $this->unsupported($entries, $modes);
        $this->typeClashes($entries, $modes);

        // -- the base and the overrides -------------------------------------------------------
        $base = [];
        foreach ($entries[$default] as $name => $entry) {
            if (! isset($this->skipped[$name])) {
                $base[$name] = $entry;
            }
        }
        foreach ($modes as $mode) {
            foreach ($entries[$mode] as $name => $entry) {
                if (! isset($base[$name]) && ! isset($this->skipped[$name])) {
                    $base[$name] = $entry;
                    $this->warn('missing_in_default', sprintf('%s isn\'t in the default mode (%s), so it was added to the base from %s.', $name, $default, $mode), $name);
                }
            }
        }
        // The reduced-motion values: the motion tokens the reduced mode changes.
        $reduced = [];
        foreach ($reducedModes as $g => $mode) {
            $count = 0;
            foreach ($entries[self::REDUCED_KEY . $g] ?? [] as $name => $entry) {
                $mine = $base[$name] ?? null;
                if ($mine === null || ! in_array($mine['type'] ?? null, self::MOTION_TYPES, true) || TokenTree::canonical($entry['value']) === TokenTree::canonical($mine['value'])) {
                    continue;
                }
                $reduced[$name] = $entry['value'];
                $count++;
            }
            unset($entries[self::REDUCED_KEY . $g]);
            $this->warn('reduced_motion_mode', sprintf('The "%s" mode of %s isn\'t a scheme: its %d motion value%s became the reduced-motion values (motion › reduced), used when a visitor asks for reduced motion.', $mode, $g, $count, $count === 1 ? '' : 's'));
        }
        ksort($reduced, SORT_STRING);

        $overrides = [];
        $missingBy = [];
        foreach ($modes as $mode) {
            if ($mode === $default) {
                continue;
            }
            $overrides[$mode] = [];
            $missing = [];
            foreach ($base as $name => $entry) {
                $here = $entries[$mode][$name] ?? null;
                if ($here === null) {
                    $missing[] = $name;
                } elseif (TokenTree::canonical($here['value']) !== TokenTree::canonical($entry['value'])) {
                    $overrides[$mode][$name] = $here['value'];
                }
            }
            $missingBy[$mode] = array_fill_keys($missing, true);
            if ($missing !== []) {
                $this->warn('missing_in_mode', sprintf('%d token%s %s in %s, so that scheme uses the default value%s: %s.', count($missing), count($missing) === 1 ? '' : 's', count($missing) === 1 ? 'isn\'t' : 'aren\'t', $mode, count($missing) === 1 ? '' : 's', $this->list($missing, 5)));
            }
        }

        $meta = [
            'source' => $catalog->format,
            'files' => $catalog->files,
            'schemesFrom' => $group,
            'defaultMode' => $group === null ? null : $default,
            'using' => (object) array_filter($using, fn ($g) => count($catalog->groups[$g]) > 1, ARRAY_FILTER_USE_KEY),
        ];
        [$json, $problems] = $this->settle($base, $overrides, $schemeNames, $group === null ? null : $default, $meta, $reduced);

        // -- labels, tiers, contrast pairs and derive rules (Phase 8g) ------------------------------
        $inference = null;
        if ($problems === []) {
            $missingBySlug = [];
            foreach ($missingBy as $mode => $list) {
                $missingBySlug[$schemeNames[$mode] ?? $mode] = $list;
            }
            $inferenceOptions = $options->inference;
            if ($options->extras?->contrastPairs !== null) {
                // The extras file's pairs are the designer's own: they replace inference.
                $o = $options->inference;
                $inferenceOptions = new InferenceOptions($o->labels, $o->tiers, false, $o->derive, $o->rejected());
            }
            $ran = (new Inference($this->core))->run($json, $inferenceOptions, [
                'labels' => array_flip($schemeNames),
                'missing' => $missingBySlug,
                'layers' => $this->layers($catalog, $names, $group, $group === null ? [] : $modes, $using),
                'originals' => $this->originals($raw, $names),
                'format' => $catalog->format,
            ]);
            $json = $ran['json'];
            $inference = $ran['result'];
            if ($options->extras?->contrastPairs !== null) {
                $inference = $inference->withSupplied(InferenceOptions::PAIR, $options->extras->file);
            }
        }

        // -- what the export can't carry, from the extras file ---------------------------------------
        $extras = null;
        if ($options->extras !== null && $problems === []) {
            $merged = (new ExtrasMerge($this->core))->apply($json, $options->extras, array_flip($schemeNames), $fallbacks);
            $json = $merged['json'];
            $labels = array_flip($schemeNames);
            foreach ($merged['lines'] as $i => $line) {
                if (($line['scheme'] ?? null) !== null) {
                    $merged['lines'][$i]['scheme'] = $labels[$line['scheme']] ?? $line['scheme'];
                }
            }
            $extras = ['file' => $options->extras->file, 'lines' => $merged['lines']];
        }
        $finalSchemes = json_decode($json, true)['$extensions']['variflow']['schemes'] ?? [];

        // -- what the other groups' modes would have changed ----------------------------------
        $leftOut = [];
        foreach ($using as $other => $usingMode) {
            foreach (array_keys($catalog->groups[$other]) as $mode) {
                if ($mode === $usingMode) {
                    continue;
                }
                $choice = [$other => $mode] + $using;
                if ($group !== null) {
                    $choice[$group] = $default;
                }
                $alt = TokenTree::flatten($catalog->tree($choice));
                $differing = 0;
                foreach ($alt as $name => $entry) {
                    $mine = $exported[$default][$name] ?? null;
                    if ($mine === null || TokenTree::canonical($mine['node']->{'$value'}) !== TokenTree::canonical($entry['node']->{'$value'})) {
                        $differing++;
                    }
                }
                $leftOut[] = ['group' => $other, 'using' => $usingMode, 'mode' => $mode, 'differing' => $differing];
            }
        }

        $byType = [];
        foreach ($base as $entry) {
            $t = $entry['type'] ?? 'alias';
            $byType[$t] = ($byType[$t] ?? 0) + 1;
        }
        ksort($byType);
        $schemes = [];
        foreach ($schemeNames as $mode => $slug) {
            $schemes[] = ['name' => $slug, 'label' => (string) ($finalSchemes[$slug]['label'] ?? $mode), 'mode' => $mode, 'overrides' => count($finalSchemes[$slug]['overrides'] ?? []), 'default' => $mode === $default];
        }

        return new ModeReview(
            ModeReview::OK,
            $catalog->format,
            $catalog->files,
            $this->groups($catalog, $group, $using),
            null,
            $group === null ? null : $default,
            $group,
            $schemes,
            count($base),
            $byType,
            $this->warnings,
            array_values($this->skipped),
            $leftOut,
            $json,
            $problems,
            $inference,
            $extras,
        );
    }

    /**
     * Each token's collections, files or sets, as words tier inference can read.
     *
     * @param array<string, string> $names raw name => clean name
     * @param list<string> $modes
     * @param array<string, string> $using
     * @return array<string, list<array{0: string, 1: string}>> clean name => [what, name]
     */
    private function layers(ModeCatalog $catalog, array $names, ?string $group, array $modes, array $using): array
    {
        $used = array_fill_keys($catalog->common, true);
        foreach ($modes as $mode) {
            foreach ($catalog->groups[$group][$mode] ?? [] as $layer) {
                $used[$layer] = true;
            }
        }
        foreach ($using as $g => $mode) {
            foreach ($catalog->groups[$g][$mode] ?? [] as $layer) {
                $used[$layer] = true;
            }
        }
        $out = [];
        foreach ($catalog->layers as $layer => $tree) {
            if (! isset($used[$layer])) {
                continue;
            }
            $pieces = $this->layerPieces($catalog->format, (string) $layer);
            if ($pieces === []) {
                continue;
            }
            foreach (array_keys(TokenTree::flatten($tree)) as $raw) {
                $clean = $names[$raw] ?? null;
                if ($clean === null) {
                    continue;
                }
                foreach ($pieces as $piece) {
                    if (! in_array($piece, $out[$clean] ?? [], true)) {
                        $out[$clean][] = $piece;
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}> */
    private function layerPieces(string $format, string $layer): array
    {
        if ($format === ModeCatalog::FORMAT_RESOLVER) {
            if (preg_match('/^set:(.+)#\d+$/', $layer, $m) === 1) {
                return [['set', $m[1]]];
            }
            if (preg_match('/^modifier:(.+?)\/.+#\d+$/', $layer, $m) === 1) {
                return [['modifier', $m[1]]];
            }

            return [];
        }
        if ($format === ModeCatalog::FORMAT_TOKENS_STUDIO) {
            return array_map(fn ($p) => ['token set', $p], array_values(array_filter(explode('/', $layer), fn ($p) => $p !== '')));
        }
        // DTCG files: Figma's collection is the folder; the file's name is its mode.
        $dir = dirname($layer);

        return $dir === '.' || $dir === '' ? [] : array_map(fn ($p) => ['collection', $p], explode('/', $dir));
    }

    /**
     * The exported segments of each token whose name had to change.
     *
     * @param array<string, array<string, array{segments: list<string>, type: ?string, node: \stdClass}>> $raw
     * @param array<string, string> $names
     * @return array<string, list<string>>
     */
    private function originals(array $raw, array $names): array
    {
        $out = [];
        foreach ($raw as $entries) {
            foreach ($entries as $name => $entry) {
                $clean = $names[$name] ?? null;
                if ($clean !== null && $clean !== $name && ! isset($out[$clean])) {
                    $out[$clean] = $entry['segments'];
                }
            }
        }

        return $out;
    }

    // -- steps ------------------------------------------------------------------------------------

    /**
     * Figma writes an alias to another collection as the resolved value plus
     * com.figma.aliasData; when the target is in the import, put the reference back.
     *
     * @param array<string, array<string, array{segments: list<string>, type: ?string, node: \stdClass}>> $raw
     * @return array<string, array<string, array{segments: list<string>, type: ?string, node: \stdClass}>>
     */
    private function restoreFigmaAliases(array $raw): array
    {
        $all = [];
        foreach ($raw as $entries) {
            $all += $entries;
        }
        $restored = 0;
        foreach ($raw as $mode => $entries) {
            foreach ($entries as $name => $entry) {
                $value = $entry['node']->{'$value'};
                if (is_string($value) && Reference::aliasTarget($value) !== null) {
                    continue;
                }
                $alias = $this->figma($entry['node'], self::FIGMA_ALIAS);
                $target = $alias instanceof \stdClass ? $this->prop($alias, 'targetVariableName') : null;
                if (! is_string($target)) {
                    continue;
                }
                $target = str_replace('/', '.', trim($target, '/'));
                if ($target !== $name && isset($all[$target])) {
                    $node = clone $entry['node'];
                    $node->{'$value'} = '{' . $target . '}';
                    $raw[$mode][$name]['node'] = $node;
                    $restored++;
                }
            }
        }
        if ($restored > 0) {
            $this->warn('figma_alias_restored', sprintf('%d value%s Figma exported as a literal with an alias to another collection %s written as references again.', $restored, $restored === 1 ? '' : 's', $restored === 1 ? 'was' : 'were'));
        }

        return $raw;
    }

    /**
     * Valid token names, references rewritten to match; per mode: name => type, value, node.
     *
     * @param array<string, array<string, array{segments: list<string>, type: ?string, node: \stdClass}>> $raw
     * @return array{0: array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>>, 1: array<string, string>}
     */
    private function sanitise(array $raw): array
    {
        $names = [];
        $taken = [];
        foreach ($raw as $entries) {
            foreach ($entries as $name => $entry) {
                if (isset($names[$name]) || isset($this->skipped[$name])) {
                    continue;
                }
                $segments = array_map(fn ($s) => TokenTree::segment($s), $entry['segments']);
                if (in_array(null, $segments, true)) {
                    $this->skip($name, 'name_invalid', sprintf('"%s" has a name part Variflow can\'t use, so it was skipped.', $name));
                    continue;
                }
                $clean = implode('.', $segments);
                if (isset($taken[strtolower($clean)])) {
                    $this->skip($name, 'name_collision', sprintf('"%s" becomes %s, which "%s" already is, so it was skipped.', $name, $clean, $taken[strtolower($clean)]));
                    continue;
                }
                $taken[strtolower($clean)] = $name;
                $names[$name] = $clean;
                if ($clean !== $name) {
                    $this->warn('name_changed', sprintf('"%s" is named %s: Variflow names use letters, digits, "-" and "_".', $name, $clean), $clean);
                }
            }
        }
        $renames = array_filter($names, fn ($clean, $name) => $clean !== $name, ARRAY_FILTER_USE_BOTH);

        $out = [];
        foreach ($raw as $mode => $entries) {
            $out[$mode] = [];
            foreach ($entries as $name => $entry) {
                if (! isset($names[$name])) {
                    continue;
                }
                $type = $entry['type'];
                if ($this->figma($entry['node'], self::FIGMA_TYPE) === 'boolean') {
                    $type = 'boolean';
                }
                $out[$mode][$names[$name]] = [
                    'type' => $type,
                    'value' => TokenTree::renameReferences($entry['node']->{'$value'}, $renames),
                    'node' => $entry['node'],
                ];
            }
        }

        return [$out, $names];
    }

    /**
     * Figma's Timing and Easing variables (1.4.0): durations, Bézier curves and springs. See
     * Modes\FigmaMotion.
     *
     * A spring whose curve had to be fitted takes the extras file's fallback instead. That happens
     * here, before modes are compared with the base: later, every mode's fitted curve would differ
     * from the base's authored one and become an override. A token's fallback belongs to the
     * default mode's spring, so it's used in each mode that has that spring (the reduced-motion
     * mode included); a mode with another spring uses its scheme's own, or stays fitted.
     *
     * @param array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>> $entries
     * @param array<string, string> $schemeNames mode => scheme name
     * @return array{0: array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>>, 1: array{tokens: array<string, string>, schemes: array<string, array<string, string>>}} the entries, and where each spring's fallback came from (extras, fitted or export)
     */
    private function motion(array $entries, ?Extras $extras, array $schemeNames, string $default): array
    {
        $figma = new FigmaMotion();
        $entries = $figma->convert($entries);
        foreach ($figma->skipped as $name => $message) {
            $this->skip((string) $name, 'easing_unsupported', $message);
        }
        foreach ($figma->warnings as $w) {
            $this->warn($w['code'], $w['message'], $w['token']);
        }

        // A curve whose spring (or linear() easing) is in its own $extensions.variflow, as Tokens
        // Studio keeps it, travels in the value like Figma's springs: an override is only a value,
        // so a mode's own spring would be lost otherwise (1.5.1).
        foreach ($entries as $mode => $tokens) {
            foreach ($tokens as $name => $entry) {
                $meta = $entry['node']->{'$extensions'}->variflow ?? null;
                if ($entry['type'] !== 'cubicBezier' || ! is_array($entry['value']) || ! $meta instanceof \stdClass) {
                    continue;
                }
                $own = array_intersect_key(get_object_vars($meta), ['spring' => 1, 'linear' => 1]);
                if ($own !== []) {
                    $entries[$mode][$name]['value'] = (object) ['$value' => $entry['value'], '$extensions' => (object) ['variflow' => (object) $own]];
                }
            }
        }

        $sources = ['tokens' => [], 'schemes' => []];
        if ($extras === null) {
            return [$entries, $sources];
        }
        $own = [];
        foreach ($extras->schemeFallbacks as $scheme => $curves) {
            foreach ($schemeNames as $mode => $slug) {
                if (strcasecmp($slug, (string) $scheme) === 0 || strcasecmp((string) $mode, (string) $scheme) === 0) {
                    $own[$mode] = ($own[$mode] ?? []) + $curves;
                    break;
                }
            }
        }
        $springs = [];
        foreach ([$default, ...array_keys($entries)] as $mode) {
            foreach ($entries[$mode] as $name => $entry) {
                $springs[$name] ??= $this->spring($entry);
            }
        }
        foreach ($entries as $mode => $tokens) {
            $slug = $schemeNames[$mode] ?? null;
            foreach ($tokens as $name => $entry) {
                $spring = $this->spring($entry);
                if ($spring === null) {
                    continue;
                }
                $fitted = isset($figma->fitted[$mode][$name]);
                $sameSpring = $spring === $springs[$name];
                $curve = $own[$mode][$name] ?? ($sameSpring ? $extras->fallbacks[$name] ?? null : null);
                if ($fitted && $curve !== null) {
                    $value = clone $entry['value'];
                    $value->{'$value'} = $curve;
                    $entries[$mode][$name]['value'] = $value;
                }
                $source = ! $fitted ? 'export' : ($curve !== null ? 'extras' : 'fitted');
                if (isset($own[$mode][$name]) && $slug !== null) {
                    $sources['schemes'][$slug][$name] = $source;
                }
                if ($mode === $default || ! isset($sources['tokens'][$name])) {
                    $sources['tokens'][$name] = $source;
                }
            }
        }

        return [$entries, $sources];
    }

    /** An easing's spring as comparable text; null when it has none. @param array{type: ?string, value: mixed, node: \stdClass} $entry */
    private function spring(array $entry): ?string
    {
        $value = $entry['value'];
        $spring = $entry['type'] === 'cubicBezier' && $value instanceof \stdClass && property_exists($value, '$value')
            ? $value->{'$extensions'}->variflow->spring ?? null
            : null;

        return $spring === null ? null : TokenTree::canonical($spring);
    }

    /**
     * Reports what flatten() passed over: groups holding plain values, usually a style written
     * with its fields but no "value". Without this they vanished without a word.
     */
    private function strays(\stdClass $tree, string $mode): void
    {
        foreach (TokenTree::strays($tree) as $path => $keys) {
            $where = $path === '' ? 'The top level' : sprintf('"%s"', $path);
            $hint = $path !== '' && preg_match('/^[a-z]/i', (string) ($this->prop($this->node($tree, $path), 'type') ?? '')) === 1
                ? ' Put its fields under "$value" to import it.'
                : '';
            $this->skip($path === '' ? '(top level)' : $path, 'not_a_token', sprintf(
                '%s has %s but no "$value", so it isn\'t a token and was left out.%s%s',
                $where,
                $this->list($keys, 5),
                $hint,
                $mode !== '' ? " (in {$mode})" : '',
            ));
        }
    }

    private function node(\stdClass $tree, string $path): \stdClass
    {
        $node = $tree;
        foreach (explode('.', $path) as $segment) {
            $next = $node->$segment ?? null;
            if (! $next instanceof \stdClass) {
                return new \stdClass();
            }
            $node = $next;
        }

        return $node;
    }

    /**
     * Typography line heights in the export's units become the unitless ratio DTCG and CSS
     * expect. Sketch, Tokens Studio and Figma write pixels (40 for 40px) and Sketch writes 0 for
     * Auto; passed through, 40 would be 40 times the font size and 0 would overlap the lines.
     *
     * - a percentage becomes a ratio ("150%" → 1.5);
     * - pixels ("40px", {value: 40, unit: px}, or a bare number above 3) are divided by the
     *   font size when that's in pixels (40 / 32 → 1.25), otherwise left out;
     * - 0 is Auto: left out, so the browser's normal line height applies;
     * - references and plain ratios are kept.
     *
     * Fields typography has no place for (color, textTransform…) are left out with a warning.
     *
     * @param array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>> $entries
     * @return array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>>
     */
    private function lineHeights(array $entries): array
    {
        $told = [];
        $toldExtra = [];
        foreach ($entries as $mode => $tokens) {
            foreach ($tokens as $name => $entry) {
                $value = $entry['value'];
                if ($entry['type'] !== 'typography' || ! $value instanceof \stdClass) {
                    continue;
                }
                $extra = array_values(array_diff(array_map('strval', array_keys(get_object_vars($value))), array_keys(Typography::FIELDS)));
                if ($extra !== []) {
                    $value = clone $value;
                    foreach ($extra as $key) {
                        unset($value->$key);
                    }
                    $entries[$mode][$name]['value'] = $value;
                    if (! isset($toldExtra[$name])) {
                        $toldExtra[$name] = true;
                        $this->warn('typography_fields_left_out', sprintf('%s: %s %s no place in a Variflow typography token, so %s left out. Make a separate token for a colour.', $name, $this->list($extra, 5), count($extra) === 1 ? 'has' : 'have', count($extra) === 1 ? 'it was' : 'they were'), $name);
                    }
                }
                if (! property_exists($value, 'lineHeight')) {
                    continue;
                }
                [$ratio, $code, $message] = $this->lineHeight($value->lineHeight, $value->fontSize ?? null);
                if ($code === null) {
                    continue;
                }
                $value = clone $value;
                if ($ratio === null) {
                    unset($value->lineHeight);
                } else {
                    $value->lineHeight = $ratio;
                }
                $entries[$mode][$name]['value'] = $value;
                if (! isset($told[$name])) {
                    $told[$name] = true;
                    $this->warn($code, sprintf('%s: %s', $name, $message), $name);
                }
            }
        }

        return $entries;
    }

    /** @return array{0: int|float|null, 1: ?string, 2: string} the new line height (null: left out), a warning code (null: unchanged), the message */
    private function lineHeight(mixed $lh, mixed $fontSize): array
    {
        $unchanged = [null, null, ''];
        [$n, $unit] = $this->measure($lh);
        if ($n === null) {
            return $unchanged;
        }
        if ($n == 0) {
            return [null, 'line_height_auto', 'a line height of 0 is Auto in Sketch, so it was left out and the browser\'s normal line height applies.'];
        }
        if ($unit === '%') {
            $r = round($n / 100, 4);

            return [$r, 'line_height_converted', sprintf('line height %s%% is %s.', $this->num($n), $this->num($r))];
        }
        if ($unit === '' && $n <= 3) {
            return $unchanged;
        }
        if ($unit !== '' && $unit !== 'px') {
            return [null, 'line_height_left_out', sprintf('line height %s%s can\'t be turned into a ratio, so it was left out.', $this->num($n), $unit)];
        }
        [$size, $sizeUnit] = $this->measure($fontSize);
        if ($size === null || $size <= 0 || ($sizeUnit !== '' && $sizeUnit !== 'px')) {
            return [null, 'line_height_left_out', sprintf('line height %spx can\'t be turned into a ratio without a font size in pixels, so it was left out.', $this->num($n))];
        }
        $r = round($n / $size, 4);

        return [$r, 'line_height_converted', sprintf('line height %spx on a %spx font is %s.', $this->num($n), $this->num($size), $this->num($r))];
    }

    /** @return array{0: int|float|null, 1: string} a number and its unit ("" for none), or null for a reference or anything else */
    private function measure(mixed $v): array
    {
        if (is_int($v) || is_float($v)) {
            return [$v, ''];
        }
        if ($v instanceof \stdClass && (is_int($v->value ?? null) || is_float($v->value ?? null))) {
            return [$v->value, is_string($v->unit ?? null) ? strtolower($v->unit) : ''];
        }
        if (is_string($v) && preg_match('/^\s*(-?\d*\.?\d+)\s*(px|%|rem|em)?\s*$/i', $v, $m) === 1) {
            return [str_contains($m[1], '.') ? (float) $m[1] : (int) $m[1], strtolower($m[2] ?? '')];
        }

        return [null, ''];
    }

    private function num(int|float $n): string
    {
        return rtrim(rtrim(sprintf('%.4F', $n), '0'), '.');
    }

    /**
     * Skips what the parser warns about or rejects, with its own message.
     *
     * @param array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>> $entries
     * @param list<string> $modes
     */
    private function unsupported(array $entries, array $modes): void
    {
        foreach ($modes as $mode) {
            $doc = $this->tree($entries[$mode], true);
            $set = (new DtcgParser())->parse(JsonPrinter::pretty($doc));
            foreach ($set->parseIssues as $issue) {
                if ($issue->token !== null && in_array($issue->code, self::SKIP_CODES, true)) {
                    $this->skip($issue->token, $issue->code, $issue->message . ($mode !== '' ? " (in {$mode})" : ''));
                }
            }
        }
    }

    /**
     * @param array<string, array<string, array{type: ?string, value: mixed, node: \stdClass}>> $entries
     * @param list<string> $modes
     */
    private function typeClashes(array $entries, array $modes): void
    {
        $types = [];
        foreach ($modes as $mode) {
            foreach ($entries[$mode] as $name => $entry) {
                if ($entry['type'] !== null) {
                    $types[$name][$entry['type']] ??= $mode;
                }
            }
        }
        foreach ($types as $name => $seen) {
            if (count($seen) > 1 && ! isset($this->skipped[$name])) {
                $parts = array_map(fn ($t, $m) => $m === '' ? $t : "{$t} in {$m}", array_keys($seen), $seen);
                $this->skip($name, 'type_mismatch', sprintf('%s has a different $type in different modes (%s), so it was skipped.', $name, implode(', ', $parts)));
            }
        }
    }

    /**
     * Writes the draft, then drops whatever validation still rejects until it validates.
     *
     * @param array<string, array{type: ?string, value: mixed, node: \stdClass}> $base
     * @param array<string, array<string, mixed>> $overrides
     * @param array<string, string> $schemeNames mode => scheme name
     * @param array<string, mixed> $meta
     * @return array{0: string, 1: list<string>}
     */
    private function settle(array $base, array $overrides, array $schemeNames, ?string $default, array $meta, array $reduced = []): array
    {
        $bySlug = array_flip($schemeNames);
        for ($round = 0; $round < 50; $round++) {
            $json = $this->render($base, $overrides, $schemeNames, $default, $meta, $reduced);
            $problems = [];
            $progress = false;
            try {
                $report = $this->core->validate($this->core->load($json));
            } catch (\Throwable $e) {
                return [$json, [$e->getMessage()]];
            }
            foreach ($report->errors() as $issue) {
                $mode = $issue->scheme === null ? null : ($bySlug[$issue->scheme] ?? null);
                if ($issue->code === 'motion_reduced_invalid' && $issue->token !== null && array_key_exists($issue->token, $reduced)) {
                    unset($reduced[$issue->token]);
                    $this->warn($issue->code, $issue->message . ' The reduced-motion value was left out.', $issue->token);
                    $progress = true;
                } elseif ($issue->token !== null && $mode !== null && array_key_exists($issue->token, $overrides[$mode] ?? [])) {
                    unset($overrides[$mode][$issue->token]);
                    $this->warn($issue->code, $issue->message . ' The override was left out.', $issue->token);
                    $progress = true;
                } elseif ($issue->token !== null && isset($base[$issue->token])) {
                    unset($base[$issue->token], $reduced[$issue->token]);
                    foreach ($overrides as $m => $values) {
                        unset($overrides[$m][$issue->token]);
                    }
                    $this->skip($issue->token, $issue->code, $issue->message);
                    $progress = true;
                } else {
                    $problems[] = $issue->message;
                }
            }
            if (! $progress) {
                return [$json, $problems];
            }
        }

        return [$json, ['The draft still has errors after skipping the tokens that caused them.']];
    }

    /**
     * @param array<string, array{type: ?string, value: mixed, node: \stdClass}> $base
     * @param array<string, array<string, mixed>> $overrides
     * @param array<string, string> $schemeNames
     * @param array<string, mixed> $meta
     */
    private function render(array $base, array $overrides, array $schemeNames, ?string $default, array $meta, array $reduced = []): string
    {
        $doc = $this->tree($base, false);
        if ($reduced !== []) {
            // The reduced-motion values (1.5.0) sit on the motion group, beside the presets.
            $values = new \stdClass();
            foreach ($reduced as $name => $value) {
                $values->$name = $value;
            }
            $motion = $doc->motion ?? null;
            if (! $motion instanceof \stdClass) {
                $motion = $doc->motion = new \stdClass();
            }
            $extensions = $motion->{'$extensions'} ?? null;
            if (! $extensions instanceof \stdClass) {
                $extensions = $motion->{'$extensions'} = new \stdClass();
            }
            $mine = $extensions->variflow ?? null;
            if (! $mine instanceof \stdClass) {
                $mine = $extensions->variflow = new \stdClass();
            }
            $mine->reduced = $values;
        }
        $variflow = new \stdClass();
        if ($default !== null) {
            $variflow->defaultScheme = $schemeNames[$default];
            $schemes = new \stdClass();
            foreach ($schemeNames as $mode => $slug) {
                $values = new \stdClass();
                foreach ($overrides[$mode] ?? [] as $name => $value) {
                    $values->$name = $value;
                }
                $schemes->$slug = (object) ['label' => $mode, 'overrides' => $values];
            }
            $variflow->schemes = $schemes;
        }
        $variflow->import = (object) array_filter($meta, fn ($v) => $v !== null && $v !== [] && $v != new \stdClass());
        $doc->{'$extensions'} = (object) ['variflow' => $variflow];

        return JsonPrinter::pretty($doc) . "\n";
    }

    /**
     * @param array<string, array{type: ?string, value: mixed, node: \stdClass}> $entries
     */
    private function tree(array $entries, bool $forParser): \stdClass
    {
        $doc = new \stdClass();
        foreach ($entries as $name => $entry) {
            $node = new \stdClass();
            if ($entry['type'] !== null) {
                $node->{'$type'} = $entry['type'];
            }
            $node->{'$value'} = $entry['value'];
            foreach (['$description', '$deprecated', '$extensions'] as $key) {
                if (property_exists($entry['node'], $key)) {
                    $node->$key = $entry['node']->$key;
                }
            }
            // A spring travels in the value ({ "$value", "$extensions" }, see FigmaMotion): in the
            // token itself it goes back into $extensions.variflow.
            $value = $entry['value'];
            if ($entry['type'] === 'cubicBezier' && $value instanceof \stdClass && property_exists($value, '$value')) {
                $node->{'$value'} = $value->{'$value'};
                $extensions = isset($node->{'$extensions'}) && $node->{'$extensions'} instanceof \stdClass ? clone $node->{'$extensions'} : new \stdClass();
                $variflow = isset($extensions->variflow) && $extensions->variflow instanceof \stdClass ? clone $extensions->variflow : new \stdClass();
                foreach (get_object_vars($value->{'$extensions'}->variflow ?? new \stdClass()) as $k => $v) {
                    $variflow->$k = $v;
                }
                $extensions->variflow = $variflow;
                $node->{'$extensions'} = $extensions;
            }
            if ($forParser && property_exists($entry['node'], TokensStudioNormaliser::EXPRESSION_MARKER)) {
                $node->{TokensStudioNormaliser::EXPRESSION_MARKER} = true;
            }
            $group = $doc;
            $segments = explode('.', $name);
            $last = array_pop($segments);
            foreach ($segments as $segment) {
                if (! isset($group->$segment) || TokenTree::isToken($group->$segment)) {
                    $group->$segment = new \stdClass();
                }
                $group = $group->$segment;
            }
            $group->$last = $node;
        }

        return $doc;
    }

    /**
     * @param list<string> $modes
     * @return array<string, string> mode => scheme name
     */
    private function schemeNames(array $modes): array
    {
        $out = [];
        foreach ($modes as $i => $mode) {
            $slug = TokenTree::slug($mode);
            if ($slug === '') {
                $slug = 'mode-' . ($i + 1);
            }
            $base = $slug;
            for ($n = 2; in_array($slug, $out, true); $n++) {
                $slug = "{$base}-{$n}";
            }
            $out[$mode] = $slug;
        }

        return $out;
    }

    // -- helpers ----------------------------------------------------------------------------------

    private function choose(ModeCatalog $catalog, string $question, string $message, ?string $group = null): ModeReview
    {
        return new ModeReview(ModeReview::CHOOSE, $catalog->format, $catalog->files, $this->groups($catalog, $group, []), $question, null, $group, warnings: $this->warnings, problems: [$message]);
    }

    /**
     * @param array<string, string> $using
     * @return list<array{name: string, modes: list<string>, role: string, using: ?string}>
     */
    private function groups(ModeCatalog $catalog, ?string $schemes, array $using): array
    {
        $out = [];
        foreach ($catalog->groups as $name => $modes) {
            $out[] = [
                'name' => (string) $name,
                'modes' => array_map('strval', array_keys($modes)),
                'role' => $name === $schemes ? 'schemes' : (isset($using[$name]) ? 'fixed' : 'undecided'),
                'using' => $using[$name] ?? null,
                'default' => $catalog->defaults[$name] ?? null,
            ];
        }

        return $out;
    }

    private function figma(\stdClass $node, string $key): mixed
    {
        $ext = $node->{'$extensions'} ?? null;

        return $ext instanceof \stdClass ? ($ext->$key ?? null) : null;
    }

    /** Figma's own files and its docs disagree on the case of targetVariableID. */
    private function prop(\stdClass $node, string $key): mixed
    {
        foreach (get_object_vars($node) as $k => $v) {
            if (strcasecmp((string) $k, $key) === 0) {
                return $v;
            }
        }

        return null;
    }

    private function skip(string $token, string $code, string $message): void
    {
        $this->skipped[$token] ??= ['code' => $code, 'message' => $message, 'token' => $token];
    }

    /**
     * Mode groups with a mode named like "Reduced" whose tokens are all motion variables
     * (durations, easings, transitions; Figma's Timing and Easing): group => that mode. A group
     * whose only mode it is isn't counted.
     *
     * @return array<string, string>
     */
    private function reducedModes(ModeCatalog $catalog): array
    {
        $out = [];
        foreach ($catalog->groups as $group => $modes) {
            if (count($modes) < 2) {
                continue;
            }
            foreach ($modes as $mode => $layers) {
                if (preg_match('/^(prefers-)?(motion-)?reduced?(-motion)?$/', TokenTree::slug((string) $mode)) !== 1) {
                    continue;
                }
                $tokens = 0;
                $motion = true;
                foreach ($layers as $layer) {
                    foreach (TokenTree::flatten($catalog->layers[$layer] ?? new \stdClass()) as $name => $entry) {
                        $tokens++;
                        $node = $entry['node'];
                        $ext = $node->{'$extensions'} ?? null;
                        $figma = $ext instanceof \stdClass ? ($ext->{self::FIGMA_TYPE} ?? $ext->figmaType ?? null) : null;
                        $type = $node->{'$type'} ?? ($entry['type'] ?? null);
                        if (! in_array($type, self::MOTION_TYPES, true) && ! in_array($figma, ['TIMING', 'EASING'], true)) {
                            $motion = false;
                            break 2;
                        }
                    }
                }
                if ($motion && $tokens > 0) {
                    $out[(string) $group] = (string) $mode;
                    break;
                }
            }
        }

        return $out;
    }

    private function warn(string $code, string $message, ?string $token = null): void
    {
        $this->warnings[] = ['code' => $code, 'message' => $message, 'token' => $token];
    }

    /** @param list<string> $items */
    private function list(array $items, int $max = 12): string
    {
        $shown = array_slice($items, 0, $max);

        return implode(', ', $shown) . (count($items) > $max ? sprintf(' and %d more', count($items) - $max) : '');
    }
}
