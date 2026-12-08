<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * What a picker may offer, from settings validated exactly as a Tokens field's settings form
 * validates them. Get one from Integration::options(). Public API (1.2.0), stable until 2.0.
 *
 * - `mode`: "scheme" (the picker offers schemes; values are "scheme:<name>"), "token", or
 *   (1.3.0, API 3) "variant" (values are variant references, "button:outline").
 * - `schemes`: the schemes a scheme picker offers, or null for all of them.
 * - `tiers`, `types`, `groups`: a token picker's filters (all must match; empty = any).
 *   Groups are name prefixes: "color.surface" offers color.surface.*.
 * - `explicit`: when not empty, exactly these tokens, in this order (the filters are ignored).
 * - `default`: what an empty value outputs ("" for nothing).
 * - `display`: "cards", "swatches" or "dropdown".
 * - `hideDeprecated`: leave deprecated tokens out of the choices (a saved one still shows).
 * - `component` (1.3.0, API 3): for a variant picker, the component group whose variants it
 *   offers ("component.button"); "" otherwise.
 * - `motionKind` (1.5.0, API 7): for a motion picker (mode "motion", values "motion:rise"),
 *   "entrance", "interaction" or "" for both; "" otherwise.
 * - `problems`: why these settings don't fit the live build (a scheme or token that isn't
 *   there, a default that isn't one of the choices). Empty when they're fine, or when there's
 *   no live build yet.
 */
final class FieldOptions
{
    /**
     * @internal Use Integration::options().
     *
     * @param list<string>|null $schemes
     * @param list<string>      $tiers
     * @param list<string>      $types
     * @param list<string>      $groups
     * @param list<string>      $explicit
     * @param list<string>      $problems
     */
    public function __construct(
        public readonly int $siteId,
        public readonly string $mode,
        public readonly ?array $schemes,
        public readonly array $tiers,
        public readonly array $types,
        public readonly array $groups,
        public readonly array $explicit,
        public readonly string $default,
        public readonly string $display,
        public readonly bool $hideDeprecated,
        public readonly array $problems = [],
        public readonly string $component = '',
        public readonly string $motionKind = '',
    ) {
    }

    public function valid(): bool
    {
        return $this->problems === [];
    }

    /**
     * The settings to store. Pass them back to Integration::options() to get these options again.
     * Every scheme ticked is stored as "all" ([]), so a scheme added later is offered too. A
     * variant picker's also has `component`, and a motion picker's `motion_kind` (API 7).
     *
     * @return array{mode: string, allowed_schemes: list<string>, tiers: list<string>, types: list<string>, groups: list<string>, explicit: list<string>, default: string, display: string, hide_deprecated: string, component?: string, motion_kind?: string}
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode,
            'allowed_schemes' => $this->schemes ?? [],
            'tiers' => $this->tiers,
            'types' => $this->types,
            'groups' => $this->groups,
            'explicit' => $this->explicit,
            'default' => $this->default,
            'display' => $this->display,
            'hide_deprecated' => $this->hideDeprecated ? 'y' : 'n',
        ] + ($this->mode === 'variant' ? ['component' => $this->component] : []) + ($this->mode === 'motion' ? ['motion_kind' => $this->motionKind] : []);
    }
}
