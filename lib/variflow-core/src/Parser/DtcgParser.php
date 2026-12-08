<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Parser;

use BisonDigital\Variflow\Core\Exception\InvalidTokenFile;
use BisonDigital\Variflow\Core\Model\Asset;
use BisonDigital\Variflow\Core\Model\AssetOverride;
use BisonDigital\Variflow\Core\Model\ContrastPair;
use BisonDigital\Variflow\Core\Model\LayoutPresets;
use BisonDigital\Variflow\Core\Model\MotionPresets;
use BisonDigital\Variflow\Core\Model\MetaLocation;
use BisonDigital\Variflow\Core\Model\Naming;
use BisonDigital\Variflow\Core\Model\Origin;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\Rename;
use BisonDigital\Variflow\Core\Model\Scheme;
use BisonDigital\Variflow\Core\Model\SchemeOverride;
use BisonDigital\Variflow\Core\Model\Tier;
use BisonDigital\Variflow\Core\Model\Token;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Model\TokenType;
use BisonDigital\Variflow\Core\Model\Variant;
use BisonDigital\Variflow\Core\Model\VariantGroup;
use BisonDigital\Variflow\Core\Model\Value\Alias;
use BisonDigital\Variflow\Core\Model\Value\Derive;
use BisonDigital\Variflow\Core\Model\Value\Raw;
use BisonDigital\Variflow\Core\Validate\Issue;
use BisonDigital\Variflow\Core\Validate\ValidationReport;

/**
 * Parses one DTCG (or Tokens Studio) JSON string into a TokenSet.
 *
 * Throws InvalidTokenFile only for invalid JSON or a root that isn't an object. Every other
 * problem becomes an issue on the TokenSet, and the bad node is skipped.
 */
final class DtcgParser
{
    private const VARIFLOW = 'variflow';

    private ValueParser $values;
    private TokensStudioNormaliser $tokensStudio;

    // Per-parse state.
    private Origin $origin;
    private JsonLineMap $lines;
    /** @var array<string, string> */
    private array $pointerMap = [];
    /** @var list<Issue> */
    private array $issues = [];
    /** @var array<string, Token> */
    private array $tokens = [];
    /** @var array<string, list<array{name: string, pointer: string, line: ?int}>> type => tokens using string forms */
    private array $legacy = [];
    private ?LayoutPresets $presets = null;
    private ?MotionPresets $motion = null;
    /** @var array<string, VariantGroup> */
    private array $variantGroups = [];
    /** @var array<string, array{label: ?string, description: ?string}> group path => label and description, in file order */
    private array $groups = [];

    public function __construct(?ValueParser $values = null, ?TokensStudioNormaliser $tokensStudio = null)
    {
        $this->values = $values ?? new ValueParser();
        $this->tokensStudio = $tokensStudio ?? new TokensStudioNormaliser();
    }

    /**
     * @throws InvalidTokenFile
     */
    public function parse(string $json, Origin $origin = Origin::Site): TokenSet
    {
        $this->origin = $origin;
        $this->issues = [];
        $this->tokens = [];
        $this->legacy = [];
        $this->pointerMap = [];
        $this->presets = null;
        $this->motion = null;
        $this->variantGroups = [];
        $this->groups = [];

        try {
            $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $line = JsonLineMap::errorLine($json);
            throw new InvalidTokenFile(new ValidationReport([Issue::error(
                'json_invalid',
                sprintf('The token file isn\'t valid JSON%s: %s.', $line === null ? '' : " (line {$line})", $e->getMessage()),
                ['detail' => $e->getMessage()],
                file: $origin,
                line: $line,
            )]));
        }

        if (! $root instanceof \stdClass) {
            throw new InvalidTokenFile(new ValidationReport([Issue::error(
                'structure_invalid',
                'The token file must contain a JSON object at the top level.',
                file: $origin,
                line: 1,
            )]));
        }

        $this->lines = JsonLineMap::build($json);

        $format = TokenSet::FORMAT_DTCG;
        if ($this->tokensStudio->detect($root)) {
            $format = TokenSet::FORMAT_TOKENS_STUDIO;
            $normalised = $this->tokensStudio->normalise($root);
            foreach ($normalised->notes as $note) {
                $this->warn($note['code'], $note['message'], $note['params'], null, $note['pointer']);
            }
            $this->pointerMap = $normalised->pointers;
            $metaSource = $root;
            $root = $normalised->root;
        } else {
            $metaSource = $root;
        }

        $this->walkGroup($root, [], null, null, '');
        [$schemes, $default, $defaultLocation, $pairs, $renames, $assets] = $this->rootMetadata($metaSource);
        $this->flushLegacy();

        return new TokenSet(
            $this->tokens,
            $schemes,
            $default,
            $defaultLocation,
            $pairs,
            $renames,
            $format,
            $this->issues,
            $this->presets,
            $this->variantGroups,
            $this->groups,
            $assets,
            $this->motion,
        );
    }

    // -- groups and tokens ------------------------------------------------------------

    /** @param list<string> $path */
    private function walkGroup(\stdClass $node, array $path, ?string $type, ?Tier $tier, string $pointer, ?string $variantAncestor = null, bool $hidden = false): void
    {
        $name = $path === [] ? null : implode('.', $path);

        if (property_exists($node, '$type')) {
            if (is_string($node->{'$type'})) {
                $type = $node->{'$type'};
            } else {
                $this->error('structure_invalid', sprintf('Group "%s" has a $type that isn\'t a string.', $name ?? '(root)'), [], $name, $pointer . '/$type');
            }
        }
        if (property_exists($node, '$extends')) {
            $this->warn('feature_unsupported', sprintf('Group "%s" uses $extends, which Variflow doesn\'t support yet; it is ignored.', $name ?? '(root)'), ['feature' => '$extends'], $name, $pointer . '/$extends');
        }
        $groupTier = $this->tierFrom($node, $name, $pointer);
        if ($groupTier !== null && $path !== []) {
            $tier = $groupTier;
        }
        $hidden = $this->hiddenFrom($node, $name, $pointer) ?? $hidden;
        if ($path !== []) {
            $this->groupMeta($node, (string) $name);
        }
        if ($path === ['grid'] && property_exists($this->variflowMeta($node), 'presets')) {
            $this->presets = $this->presets($this->variflowMeta($node)->presets, $pointer . '/$extensions/variflow/presets');
        }
        if ($path === ['motion']) {
            $this->motion = $this->motionPresets($this->variflowMeta($node), $pointer . '/$extensions/variflow');
        }
        $meta = $this->variflowMeta($node);
        if (property_exists($meta, 'variants') || property_exists($meta, 'defaultVariant')) {
            if ($this->variantGroup($meta, $path, $pointer, $variantAncestor)) {
                $variantAncestor = (string) $name;
            }
        }

        foreach (get_object_vars($node) as $key => $child) {
            $key = (string) $key;
            if (str_starts_with($key, '$')) {
                continue;
            }
            $childPath = [...$path, $key];
            $childName = implode('.', $childPath);
            $childPointer = $pointer . '/' . JsonLineMap::escape($key);

            if (! $child instanceof \stdClass) {
                $this->error('structure_invalid', sprintf('"%s" must be a group or a token (an object), not %s.', $childName, gettype($child)), [], $childName, $childPointer);
                continue;
            }
            if (property_exists($child, '$value')) {
                $this->token($child, $childPath, $type, $tier, $childPointer, $hidden);
            } else {
                $this->walkGroup($child, $childPath, $type, $tier, $childPointer, $variantAncestor, $hidden);
            }
        }
    }

    /** @param list<string> $path */
    private function token(\stdClass $node, array $path, ?string $inheritedType, ?Tier $inheritedTier, string $pointer, bool $inheritedHidden = false): void
    {
        $name = implode('.', $path);
        $pointer = $this->pointerMap[$name] ?? $pointer;

        foreach (get_object_vars($node) as $key => $child) {
            if (! str_starts_with((string) $key, '$') && $child instanceof \stdClass) {
                $this->error('structure_invalid', sprintf('Token "%s" has $value and also contains "%s"; a token can\'t contain other tokens.', $name, $key), [], $name, $pointer);
                break;
            }
        }

        $typeName = $inheritedType;
        if (property_exists($node, '$type')) {
            if (is_string($node->{'$type'})) {
                $typeName = $node->{'$type'};
            } else {
                $this->error('structure_invalid', sprintf('Token "%s" has a $type that isn\'t a string.', $name), [], $name, $pointer);
            }
        }
        $type = $typeName === null ? null : TokenType::fromDtcg($typeName);
        $raw = $node->{'$value'};
        $valid = true;

        if (! empty($node->{TokensStudioNormaliser::EXPRESSION_MARKER})) {
            $type = TokenType::Unknown;
            $value = new Raw($raw);
            $this->warn('expression_unsupported', sprintf('Token "%s" uses a Tokens Studio math expression, which Variflow can\'t evaluate; it is skipped.', $name), ['expression' => is_string($raw) ? $raw : null], $name, $pointer);
        } elseif ($this->containsRef($raw)) {
            $type = TokenType::Unknown;
            $value = new Raw($raw);
            $this->warn('feature_unsupported', sprintf('Token "%s" uses a $ref reference, which Variflow doesn\'t support yet; it is skipped.', $name), ['feature' => '$ref'], $name, $pointer);
        } elseif (is_string($raw) && ($target = Reference::aliasTarget($raw)) !== null) {
            $value = new Alias($target);
        } elseif ($type === null) {
            $value = new Raw($raw);
        } elseif ($type === TokenType::Unknown) {
            $value = new Raw($raw);
            $this->warn('type_unsupported', sprintf('Token "%s" has type "%s", which Variflow doesn\'t support; it is skipped.', $name, $typeName), ['type' => $typeName], $name, $pointer);
        } else {
            $parsed = $this->values->parse($type, $this->withMotionExtensions($type, $raw, $node));
            foreach ($parsed->warnings as $w) {
                $this->warn($w['code'], sprintf('Token "%s": %s.', $name, $w['message']), [], $name, $pointer . $w['at']);
            }
            if ($parsed->isValid()) {
                $value = $parsed->value;
                if ($parsed->legacy) {
                    $this->legacy[$type->value][] = ['name' => $name, 'pointer' => $pointer, 'line' => $this->lines->lineOf($pointer)];
                }
                foreach ($parsed->nonstandardUnits as $unit) {
                    $this->warn('unit_nonstandard', sprintf('Token "%s" uses the unit "%s". DTCG dimensions use px or rem; the value is passed through unchanged.', $name, $unit), ['unit' => $unit], $name, $pointer);
                }
            } else {
                $valid = false;
                $value = new Raw($raw);
                $this->error($parsed->code ?? 'value_invalid', sprintf('Token "%s" has an invalid %s value: %s.', $name, $type->value, $parsed->error), ['type' => $type->value, 'reason' => $parsed->error], $name, $pointer . ($parsed->at ?? ''));
            }
        }

        $meta = $this->variflowMeta($node);
        $derive = property_exists($meta, 'derive') ? Derive::fromRaw($meta->derive) : null;

        // A derived token is semantic by default: its value comes from another token.
        $tier = $this->tierFrom($node, $name, $pointer)
            ?? $inheritedTier
            ?? (($value instanceof Alias || $derive !== null) ? Tier::Semantic : Tier::Primitive);

        $label = is_string($meta->label ?? null) && trim($meta->label) !== '' ? trim($meta->label) : Naming::label($name);

        $deprecated = false;
        if (property_exists($node, '$deprecated')) {
            if (is_bool($node->{'$deprecated'}) || is_string($node->{'$deprecated'})) {
                $deprecated = $node->{'$deprecated'};
            } else {
                $this->error('structure_invalid', sprintf('Token "%s" has a $deprecated that isn\'t true, false or a message.', $name), [], $name, $pointer);
            }
        }

        $this->tokens[$name] = new Token(
            $name,
            $type,
            $value,
            $tier,
            $label,
            is_string($node->{'$description'} ?? null) ? $node->{'$description'} : null,
            $deprecated,
            self::toArray($node->{'$extensions'} ?? []),
            $this->origin,
            $pointer,
            $this->lines->lineOf($pointer),
            $valid,
            $derive,
            $this->hiddenFrom($node, $name, $pointer) ?? $inheritedHidden,
        );
    }

    /**
     * A group's variants (1.3.0). Only groups under `component` may have them, and not inside
     * another group that has them. True when the group was recorded.
     *
     * @param list<string> $path
     */
    private function variantGroup(\stdClass $meta, array $path, string $pointer, ?string $ancestor): bool
    {
        $name = $path === [] ? '(root)' : implode('.', $path);
        $at = $pointer . '/$extensions/variflow/variants';
        if (count($path) < 2 || $path[0] !== VariantGroup::ROOT) {
            $this->error('variant_group_invalid', sprintf('Group "%s" declares variants. Only groups under "component" can have variants (e.g. component.button).', $name), ['group' => $name], null, $at);

            return false;
        }
        if ($ancestor !== null) {
            $this->error('variant_group_invalid', sprintf('Group "%s" declares variants inside "%s", which has variants too. Declare them on one of the two.', $name, $ancestor), ['group' => $name, 'ancestor' => $ancestor], null, $at);

            return false;
        }

        $variants = [];
        $raw = $meta->variants ?? null;
        if ($raw instanceof \stdClass) {
            foreach (get_object_vars($raw) as $variantName => $variant) {
                $variantName = (string) $variantName;
                $p = $at . '/' . JsonLineMap::escape($variantName);
                if (! $variant instanceof \stdClass) {
                    $this->error('structure_invalid', sprintf('Variant "%s" of "%s" must be an object with a label and overrides.', $variantName, $name), ['group' => $name, 'variant' => $variantName], null, $p);
                    continue;
                }
                $overrides = [];
                if (property_exists($variant, 'overrides')) {
                    if ($variant->overrides instanceof \stdClass) {
                        foreach (get_object_vars($variant->overrides) as $token => $value) {
                            $op = $p . '/overrides/' . JsonLineMap::escape((string) $token);
                            $overrides[self::stripBraces((string) $token)] = new SchemeOverride(self::stripBraces((string) $token), $value, $this->origin, $op, $this->lines->lineOf($op));
                        }
                    } else {
                        $this->error('structure_invalid', sprintf('Variant "%s" of "%s": overrides must be an object of token name => value.', $variantName, $name), ['group' => $name, 'variant' => $variantName], null, $p . '/overrides');
                    }
                }
                $label = is_string($variant->label ?? null) && trim($variant->label) !== '' ? trim($variant->label) : ucfirst(str_replace('-', ' ', $variantName));
                $variants[$variantName] = new Variant(
                    $variantName,
                    $label,
                    is_string($variant->description ?? null) ? $variant->description : null,
                    $overrides,
                    $this->origin,
                    $p,
                    $this->lines->lineOf($p),
                );
            }
        } elseif ($raw !== null) {
            $this->error('structure_invalid', sprintf('Group "%s": variants must be an object of variant name => variant.', $name), ['group' => $name], null, $at);
        }

        $default = null;
        if (property_exists($meta, 'defaultVariant')) {
            if (is_string($meta->defaultVariant)) {
                $default = $meta->defaultVariant;
            } else {
                $this->error('structure_invalid', sprintf('Group "%s": defaultVariant must be a variant name.', $name), ['group' => $name], null, $pointer . '/$extensions/variflow/defaultVariant');
            }
        }
        $label = is_string($meta->label ?? null) && trim($meta->label) !== '' ? trim($meta->label) : ucfirst(str_replace(['-', '_'], ' ', (string) end($path)));
        $defaultPointer = $pointer . '/$extensions/variflow/defaultVariant';

        $this->variantGroups[$name] = new VariantGroup(
            $name,
            $label,
            $default,
            $variants,
            $this->origin,
            $at,
            $this->lineNear($at),
            $this->lines->lineOf($defaultPointer) ?? $this->lineNear($at),
        );

        return true;
    }

    /** The grid group's layout presets, kept raw with the line of each part for the grid checks. */
    private function presets(mixed $raw, string $pointer): LayoutPresets
    {
        $lines = [];
        $line = $this->lines->lineOf($pointer);
        if ($line !== null) {
            $lines[$pointer] = $line;
        }
        if (is_array($raw)) {
            foreach ($raw as $i => $preset) {
                $p = $pointer . '/' . $i;
                $lines[$p] = $this->lines->lineOf($p) ?? $line;
                foreach ($preset instanceof \stdClass ? array_keys(get_object_vars($preset)) : [] as $key) {
                    $field = $p . '/' . JsonLineMap::escape((string) $key);
                    if (($l = $this->lines->lineOf($field)) !== null) {
                        $lines[$field] = $l;
                    }
                }
            }
        }
        $lines = array_filter($lines, fn ($l) => $l !== null);

        return new LayoutPresets(json_decode((string) json_encode($raw), true), $this->origin, $pointer, $line, $lines);
    }

    /**
     * The motion group's presets and reduced-motion settings (1.5.0), kept raw with the line of
     * each part. Null when the group sets none of them, so other files parse as before.
     */
    private function motionPresets(\stdClass $meta, string $pointer): ?MotionPresets
    {
        $raw = [];
        $lines = [];
        $reduced = [];
        foreach (MotionPresets::KEYS as $key) {
            if (! property_exists($meta, $key)) {
                continue;
            }
            $at = $pointer . '/' . $key;
            $raw[$key] = json_decode((string) json_encode($meta->$key), true);
            $this->linesUnder($meta->$key, $at, $lines, 3);
            if ($key === 'reduced' && $meta->reduced instanceof \stdClass) {
                foreach (get_object_vars($meta->reduced) as $token => $value) {
                    $p = $at . '/' . JsonLineMap::escape((string) $token);
                    $reduced[(string) $token] = new SchemeOverride((string) $token, $value, $this->origin, $p, $this->lines->lineOf($p));
                }
            }
        }
        if ($raw === []) {
            return null;
        }

        return new MotionPresets($raw, $reduced, $this->origin, $pointer, $this->lineNear($pointer), $lines);
    }

    /**
     * The line of $pointer and of everything under it, $depth levels down.
     *
     * @param array<string, int> $lines
     */
    private function linesUnder(mixed $node, string $pointer, array &$lines, int $depth): void
    {
        $line = $this->lines->lineOf($pointer);
        if ($line !== null) {
            $lines[$pointer] = $line;
        }
        if ($depth <= 0) {
            return;
        }
        $children = $node instanceof \stdClass ? get_object_vars($node) : (is_array($node) ? $node : []);
        foreach ($children as $key => $child) {
            $this->linesUnder($child, $pointer . '/' . JsonLineMap::escape((string) $key), $lines, $depth - 1);
        }
    }

    private function tierFrom(\stdClass $node, ?string $name, string $pointer): ?Tier
    {
        $meta = $this->variflowMeta($node);
        if (! property_exists($meta, 'tier')) {
            return null;
        }
        $tier = is_string($meta->tier) ? Tier::tryFrom($meta->tier) : null;
        if ($tier === null) {
            $this->error('structure_invalid', sprintf('"%s" has tier "%s"; use primitive, semantic or component.', $name ?? '(root)', is_scalar($meta->tier) ? (string) $meta->tier : gettype($meta->tier)), [], $name, $pointer . '/$extensions/variflow/tier');
        }

        return $tier;
    }

    /**
     * `$extensions.variflow.hidden` (1.3.0): true keeps a token, or every token in a group, out of
     * editors' pickers. It still compiles and can still be referenced. A token or group inherits
     * its group's; an explicit false inside a hidden group shows it again.
     */
    private function hiddenFrom(\stdClass $node, ?string $name, string $pointer): ?bool
    {
        $meta = $this->variflowMeta($node);
        if (! property_exists($meta, 'hidden')) {
            return null;
        }
        if (! is_bool($meta->hidden)) {
            $shown = is_scalar($meta->hidden) ? var_export($meta->hidden, true) : gettype($meta->hidden);
            $this->error('structure_invalid', sprintf('"%s" has hidden %s; use true (not offered to editors) or false.', $name ?? '(root)', $shown), [], $name, $pointer . '/$extensions/variflow/hidden');

            return null;
        }

        return $meta->hidden;
    }

    /** A group's editor-facing label and description, for pickers that group their choices. */
    private function groupMeta(\stdClass $node, string $name): void
    {
        $meta = $this->variflowMeta($node);
        $label = is_string($meta->label ?? null) && trim($meta->label) !== '' ? trim($meta->label) : null;
        $description = is_string($node->{'$description'} ?? null) && trim($node->{'$description'}) !== '' ? trim($node->{'$description'}) : null;
        if ($label !== null || $description !== null) {
            $this->groups[$name] = ['label' => $label, 'description' => $description];
        }
    }

    private function variflowMeta(\stdClass $node): \stdClass
    {
        $meta = $node->{'$extensions'}->{self::VARIFLOW} ?? null;

        return $meta instanceof \stdClass ? $meta : new \stdClass();
    }

    /**
     * A cubicBezier token's spring or linear() easing lives in $extensions.variflow (1.4.0). Hand
     * them to the value parser with the value, in the { "$value", "$extensions" } form it reads.
     */
    private function withMotionExtensions(TokenType $type, mixed $raw, \stdClass $node): mixed
    {
        if ($type !== TokenType::CubicBezier) {
            return $raw;
        }
        $meta = $this->variflowMeta($node);
        if (! property_exists($meta, 'spring') && ! property_exists($meta, 'linear')) {
            return $raw;
        }
        $motion = new \stdClass();
        foreach (['spring', 'linear'] as $key) {
            if (property_exists($meta, $key)) {
                $motion->$key = $meta->$key;
            }
        }

        return (object) ['$value' => $raw, '$extensions' => (object) ['variflow' => $motion]];
    }

    private function containsRef(mixed $raw): bool
    {
        if ($raw instanceof \stdClass) {
            if (property_exists($raw, '$ref')) {
                return true;
            }
            $raw = get_object_vars($raw);
        }
        if (is_array($raw)) {
            foreach ($raw as $v) {
                if ($this->containsRef($v)) {
                    return true;
                }
            }
        }

        return false;
    }

    // -- root metadata ------------------------------------------------------------------

    /**
     * @return array{0: array<string, Scheme>, 1: ?string, 2: ?MetaLocation, 3: list<ContrastPair>, 4: array<string, Rename>}
     */
    private function rootMetadata(\stdClass $root): array
    {
        $base = '/$extensions/variflow';
        $extensions = $root->{'$extensions'} ?? null;
        $meta = $extensions instanceof \stdClass ? ($extensions->{self::VARIFLOW} ?? null) : null;
        if ($meta === null) {
            return [[], null, null, [], [], []];
        }
        if (! $meta instanceof \stdClass) {
            $this->error('structure_invalid', '$extensions.variflow must be an object.', [], null, $base);

            return [[], null, null, [], [], []];
        }

        $schemes = [];
        if (property_exists($meta, 'schemes')) {
            if ($meta->schemes instanceof \stdClass) {
                foreach (get_object_vars($meta->schemes) as $schemeName => $scheme) {
                    $scheme = $this->scheme((string) $schemeName, $scheme, $base . '/schemes/' . JsonLineMap::escape((string) $schemeName));
                    if ($scheme !== null) {
                        $schemes[$scheme->name] = $scheme;
                    }
                }
            } else {
                $this->error('structure_invalid', 'schemes must be an object of scheme name => scheme.', [], null, $base . '/schemes');
            }
        }

        $default = null;
        $defaultLocation = null;
        if (property_exists($meta, 'defaultScheme')) {
            $pointer = $base . '/defaultScheme';
            if (is_string($meta->defaultScheme)) {
                $default = $meta->defaultScheme;
                $defaultLocation = new MetaLocation($this->origin, $pointer, $this->lines->lineOf($pointer));
            } else {
                $this->error('structure_invalid', 'defaultScheme must be a scheme name.', [], null, $pointer);
            }
        }

        $pairs = [];
        if (property_exists($meta, 'contrastPairs')) {
            if (is_array($meta->contrastPairs)) {
                foreach ($meta->contrastPairs as $i => $pair) {
                    $pointer = $base . '/contrastPairs/' . $i;
                    $fg = is_string($pair->fg ?? null) ? self::stripBraces($pair->fg) : null;
                    $bg = is_string($pair->bg ?? null) ? self::stripBraces($pair->bg) : null;
                    $rule = $pair->rule ?? null;
                    if (! $pair instanceof \stdClass || $fg === null || $bg === null || ! in_array($rule, [ContrastPair::RULE_TEXT, ContrastPair::RULE_UI], true)) {
                        $this->error('structure_invalid', sprintf('Contrast pair %d needs "fg", "bg" and a "rule" of text or ui.', $i), [], null, $pointer);
                        continue;
                    }
                    $pairs[] = new ContrastPair($fg, $bg, $rule, $this->origin, $pointer, $this->lines->lineOf($pointer));
                }
            } else {
                $this->error('structure_invalid', 'contrastPairs must be a list.', [], null, $base . '/contrastPairs');
            }
        }

        $renames = [];
        if (property_exists($meta, 'renames')) {
            if ($meta->renames instanceof \stdClass) {
                foreach (get_object_vars($meta->renames) as $from => $to) {
                    $pointer = $base . '/renames/' . JsonLineMap::escape((string) $from);
                    if (! is_string($to)) {
                        $this->error('structure_invalid', sprintf('Rename "%s" must map to a token name.', $from), [], (string) $from, $pointer);
                        continue;
                    }
                    $from = self::stripBraces((string) $from);
                    $renames[$from] = new Rename($from, self::stripBraces($to), $this->origin, $pointer, $this->lines->lineOf($pointer));
                }
            } else {
                $this->error('structure_invalid', 'renames must be an object of old name => new name.', [], null, $base . '/renames');
            }
        }

        $assets = [];
        if (property_exists($meta, 'assets')) {
            if ($meta->assets instanceof \stdClass) {
                foreach (get_object_vars($meta->assets) as $assetName => $node) {
                    $asset = $this->asset((string) $assetName, $node, $base . '/assets/' . JsonLineMap::escape((string) $assetName));
                    if ($asset !== null) {
                        $assets[$asset->name] = $asset;
                    }
                }
            } else {
                $this->error('structure_invalid', 'assets must be an object of asset name => asset.', [], null, $base . '/assets');
            }
        }

        return [$schemes, $default, $defaultLocation, $pairs, $renames, $assets];
    }

    /**
     * One asset (1.4.0): { "value": "/…", "label", "alt", "description" }, or a bare string as
     * shorthand for { "value": … }. The name and value forms are the validator's to check.
     */
    private function asset(string $name, mixed $node, string $pointer): ?Asset
    {
        $line = $this->lines->lineOf($pointer);
        if (is_string($node)) {
            return new Asset($name, $node, null, null, null, $this->origin, $pointer, $line);
        }
        if (! $node instanceof \stdClass || ! property_exists($node, 'value')) {
            $this->error('structure_invalid', sprintf('Asset "%s" must be a path or URL, or an object with a "value".', $name), ['asset' => $name], null, $pointer);

            return null;
        }
        $text = [];
        foreach (['label', 'alt', 'description'] as $key) {
            $text[$key] = null;
            if (! property_exists($node, $key)) {
                continue;
            }
            if (is_string($node->{$key})) {
                $text[$key] = $node->{$key};
            } else {
                $this->error('structure_invalid', sprintf('Asset "%s" has a %s that isn\'t a string.', $name, $key), ['asset' => $name], null, $pointer . '/' . $key);
            }
        }

        return new Asset($name, $node->value, $text['label'], $text['alt'], $text['description'], $this->origin, $pointer, $line);
    }

    private function scheme(string $name, mixed $node, string $pointer): ?Scheme
    {
        if (! $node instanceof \stdClass) {
            $this->error('structure_invalid', sprintf('Scheme "%s" must be an object.', $name), [], null, $pointer, $name);

            return null;
        }
        if (! Naming::isValidSegment($name)) {
            $this->error('structure_invalid', sprintf('"%s" isn\'t a valid scheme name; use letters, digits, "-" and "_".', $name), [], null, $pointer, $name);

            return null;
        }

        $overrides = [];
        if (property_exists($node, 'overrides')) {
            if ($node->overrides instanceof \stdClass) {
                foreach (get_object_vars($node->overrides) as $token => $raw) {
                    $p = $pointer . '/overrides/' . JsonLineMap::escape((string) $token);
                    $overrides[(string) $token] = new SchemeOverride((string) $token, $raw, $this->origin, $p, $this->lines->lineOf($p));
                }
            } else {
                $this->error('structure_invalid', sprintf('Scheme "%s" overrides must be an object of token name => value.', $name), [], null, $pointer . '/overrides', $name);
            }
        }

        // A scheme's own files for assets (1.4.0): asset name => path or URL.
        $assets = [];
        if (property_exists($node, 'assets')) {
            if ($node->assets instanceof \stdClass) {
                foreach (get_object_vars($node->assets) as $asset => $value) {
                    $p = $pointer . '/assets/' . JsonLineMap::escape((string) $asset);
                    $assets[(string) $asset] = new AssetOverride((string) $asset, $value, $this->origin, $p, $this->lines->lineOf($p));
                }
            } else {
                $this->error('structure_invalid', sprintf('Scheme "%s" assets must be an object of asset name => path or URL.', $name), [], null, $pointer . '/assets', $name);
            }
        }

        return new Scheme(
            $name,
            is_string($node->label ?? null) ? $node->label : ucfirst($name),
            is_string($node->description ?? null) ? $node->description : null,
            $overrides,
            $this->origin,
            $pointer,
            $this->lines->lineOf($pointer),
            $assets,
        );
    }

    // -- issues -----------------------------------------------------------------------------

    private function flushLegacy(): void
    {
        ksort($this->legacy);
        foreach ($this->legacy as $type => $uses) {
            $names = array_column($uses, 'name');
            $this->issues[] = Issue::warning(
                'legacy_value_format',
                sprintf('%d %s token%s use%s string values (e.g. "%s"). DTCG 2025.10 uses object forms; strings still work.', count($uses), $type, count($uses) === 1 ? '' : 's', count($uses) === 1 ? 's' : '', $names[0]),
                ['type' => $type, 'count' => count($uses), 'tokens' => $names],
                null,
                null,
                $this->origin,
                $uses[0]['pointer'],
                $uses[0]['line'],
            );
        }
    }

    /** @param array<string, mixed> $params */
    private function error(string $code, string $message, array $params, ?string $token, string $pointer, ?string $scheme = null): void
    {
        $this->issues[] = Issue::error($code, $message, $params, $token, $scheme, $this->origin, $pointer, $this->lineNear($pointer));
    }

    /** @param array<string, mixed> $params */
    private function warn(string $code, string $message, array $params, ?string $token, string $pointer): void
    {
        $this->issues[] = Issue::warning($code, $message, $params, $token, null, $this->origin, $pointer, $this->lineNear($pointer));
    }

    /** Line of the pointer, or of its nearest mapped parent. */
    private function lineNear(string $pointer): ?int
    {
        while (true) {
            $line = $this->lines->lineOf($pointer);
            if ($line !== null || $pointer === '') {
                return $line;
            }
            $pointer = substr($pointer, 0, (int) strrpos($pointer, '/'));
        }
    }

    private static function stripBraces(string $name): string
    {
        return Reference::aliasTarget($name) ?? trim($name);
    }

    /** @return array<string, mixed> */
    private static function toArray(mixed $value): array
    {
        $decoded = json_decode((string) json_encode($value), true);

        return is_array($decoded) ? $decoded : [];
    }
}
