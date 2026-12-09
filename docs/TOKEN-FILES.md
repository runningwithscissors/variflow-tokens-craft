# Token files

Your tokens live in one JSON file per site, in the W3C Design Tokens (DTCG) format. Anything
Variflow-specific goes under `$extensions.variflow`, so other DTCG tools read the file unchanged.
The file is the source of truth: the control panel reads it but never writes it.

## Where it lives

`config/tokens/site.tokens.json` by default. Set another location in `config/variflow.php`:

```php
return [
    'tokensFile' => '@config/tokens/site.tokens.json',
];
```

A path may start with an alias (`@config`, `@root`), be relative to the project root, or be
absolute, and any value may be an environment variable (`'$VARIFLOW_TOKENS_FILE'`). Keep the file
in your repository.

## Tokens and groups

```json
{
  "color": {
    "$type": "color",
    "stone": {
      "50": { "$value": "#f8f6f2" },
      "950": { "$value": "#1f1c19" }
    },
    "surface": {
      "default": {
        "$value": "{color.stone.50}",
        "$description": "Page background.",
        "$extensions": { "variflow": { "label": "Page background" } }
      }
    }
  },
  "space": {
    "$type": "dimension",
    "md": { "$value": { "value": 1, "unit": "rem" } }
  }
}
```

- **Names and references:** a token's name is its path, `color.surface.default`. A reference
  points at another token: `{color.stone.50}`.
- **`$type` is inherited** from the group.
- **Supported types:**
  - `color`, `dimension`, `fontFamily`, `fontWeight`, `number`, `duration`, `shadow`;
  - `cubicBezier` (an easing) and `transition` (see [Motion](#motion));
  - `typography` (a composite: `fontFamily`, `fontSize`, `fontWeight`, `lineHeight`,
    `letterSpacing`).

  Other types are reported as warnings and skipped; they never stop a build.
- **Value forms:** both DTCG 2025.10 objects (`{ "value": 1, "unit": "rem" }`, colour objects
  with `colorSpace`) and the older string forms (`"1rem"`, `"#f8f6f2"`) are accepted.
- **Tokens Studio exports** are read too. Their themes aren't read from a token file;
  `variflow/import-tokens` (or **Import › Design tokens**) turns themes, and Figma's modes, into
  schemes, and infers labels, tiers, contrast pairs and hover rules from your naming. See
  [From Figma, Tokens Studio or Sketch](IMPORTING-DESIGN-TOKENS.md).

Each token compiles to a CSS custom property: `color.surface.default` becomes
`--vf-color-surface-default`. Change the prefix with `'prefix'` in `config/variflow.php`.

## What editors see: labels

Editors never see token names. They see `$extensions.variflow.label`, or a readable version of
the name ("Surface default") when there's none. Give the tokens editors pick from proper labels.

## Hiding tokens from editors

Some tokens are only for templates: the colours that draw placeholder art, a mix target, an
internal shade. Mark them hidden and no picker offers them:

```json
"illustration": {
  "$description": "Placeholder art. Not offered to editors.",
  "$extensions": { "variflow": { "hidden": true } },
  "fog": { "top": { "$value": "{color.mist.300}" } }
}
```

- **Where:** on a token, or on a group, which hides every token in it, at any depth. A token
  (or a group) inside a hidden group can say `"hidden": false` to be offered again.
- **The value** is `true` or `false`; anything else stops the build, with its line.
- **Still a token:** a hidden token compiles to its CSS custom property, resolves, can be
  referenced, and appears in the control panel, as before.
- **Content that already uses one** keeps working: the picker shows it as the current value,
  and it saves unchanged. Editors just can't choose it anew.

## Groups in pickers

A picker with many choices groups them by the file's structure: with choices from `color`,
`color.action.*` is one group and `color.surface.*` another. Each group is headed by its
`$extensions.variflow.label` when it has one ("Actions"), or its name ("Action"); its
`$description` is the heading's tooltip. Numbered ramps (`color.bark.50` … `color.bark.950`)
become a **Palette** group, one strip per hue, in step order. Within a group, choices keep the
order of the file. See [What editors see](FIELD.md#what-editors-see).

```json
"action": {
  "$description": "Buttons and links.",
  "$extensions": { "variflow": { "label": "Actions" } },
  "primary": { "$value": "{color.fern.700}" }
}
```

## Tiers

Each token is a **primitive** (a raw value: `color.stone.50`), **semantic** (a role:
`color.surface.default`) or **component** (`button.background`). Fields can be limited to a tier,
so editors pick roles rather than raw palette colours.

- If you don't set a tier: a literal value is primitive, and a reference is semantic.
- Set one with `"$extensions": { "variflow": { "tier": "component" } }` on a token or on a group.
  A token inherits its group's tier.

## Schemes

A scheme is a named set of overrides: the same token names with different values. A section
marked `data-vf-scheme="dark"` takes the Dark values, and so does everything inside it. Schemes
can nest.

```json
"$extensions": {
  "variflow": {
    "defaultScheme": "light",
    "schemes": {
      "light": { "label": "Light", "overrides": {} },
      "dark": {
        "label": "Dark",
        "description": "Dark backgrounds, light text.",
        "overrides": {
          "color.surface.default": "{color.fern.950}",
          "color.text.default": "{color.stone.50}"
        }
      }
    }
  }
}
```

The compiled CSS declares, in each scheme block, every token whose value differs in that scheme,
including tokens that depend on an overridden one. So aliases follow the scheme without any work
on your part.

## Assets

A logo isn't a design token: DTCG has no type for a file. Assets give such files a home in the
token file anyway. Each one is named, can change per scheme, and reaches both templates and CSS.
Declare them under the root's `$extensions.variflow`, beside the schemes. A scheme swaps a file in
its own `assets`:

```json
"$extensions": {
  "variflow": {
    "assets": {
      "logo": {
        "value": "/images/logo.svg",
        "label": "Logo",
        "alt": "Fernhaven",
        "description": "Primary wordmark, header and footer."
      },
      "logo-mark": "/images/mark.svg",
      "og.default": { "value": "https://cdn.example.com/og.png", "label": "Social image", "alt": "" }
    },
    "schemes": {
      "dark": {
        "overrides": { "color.surface.default": "{color.fern.950}" },
        "assets": { "logo": "/images/logo-reversed.svg" }
      }
    }
  }
}
```

- **Names:** lowercase letters, digits and `-`, starting with a letter. Dots group:
  `og.default`.
- **`value`:** a path from the web root, starting with `/`, or an `https://` URL. A plain string
  is shorthand for `{ "value": … }`.
- **`alt`:** the text an `<img>` or inline SVG gets. `""` marks the asset as decorative. Leave it
  out and a labelled asset gets a warning.
- **Schemes** may swap only assets declared at the root. A scheme that doesn't swap one uses the
  asset's own file.
- **A shared base file:** the site file's asset replaces the base's of the same name, and scheme
  swaps merge per asset.

Each asset compiles to a custom property, `--vf-asset-logo: url("/images/logo.svg")`.
A swapped asset is declared again in every scheme block, so it follows `data-vf-scheme` like a
token. `background-image: var(--vf-asset-logo)` shows the reversed logo inside a Dark section.
The CSS keeps the path as written. If the site lives in a subfolder, `/…` in a stylesheet means
the domain root, so use an `https://` URL there. In templates, `variflowAsset('logo')` gives the
URL, an `<img>` or inline SVG (see [Assets in templates](TEMPLATES.md#assets)).

- **Paths are checked:** every `/…` file, and each scheme's, must exist under `@webroot`. Verify
  and build fail with `asset_file_missing` and the file's line otherwise. `https://` URLs aren't
  fetched.

### The assets file

Assets can also live in a file of their own beside the token file, named after it:
`site.tokens.json` gets `site.assets.json`, and `tokens.json` gets `tokens.assets.json`. It's a
token file that holds only assets and schemes' asset swaps, in the same shape as above, so an
entry can be moved into the token file as it is. [Tokens › Assets](CONTROL-PANEL.md#assets)
writes it; you can also write it by hand.

- **Builds lay it over the token file.** Its assets replace the token file's of the same name, and
  its swaps merge per scheme and asset.
- **It only holds assets.** Anything else in it (tokens, overrides, settings) is left out with a
  warning, and so are swaps for a scheme the token file doesn't have.
- **It's part of the build.** Verify and build check it like the token file and name it in errors,
  and a change to it counts as a change for auto-build and for "the file has changed since".
- **Deploying:** commit it with the token file. A site without one builds exactly as from the
  token file alone. It isn't project config, so `php craft up` doesn't apply it: it travels in
  git, like the token file.

## Derived colours

A hover or pressed shade that follows its base colour in every scheme:

```json
"primary-pressed": {
  "$value": "#263f2d",
  "$extensions": { "variflow": { "derive": { "from": "color.action.primary", "mix": "black", "amount": 0.24, "space": "oklab" } } }
}
```

- **What it compiles to:** `color-mix(in oklab, var(--vf-color-action-primary), black 24%)`.
- **`mix`:** `black`, `white`, `transparent`, a hex, or a token reference.
- **`amount`:** from 0 to 1, the share of `mix`.
- **`space`:** `oklch` (the default), `oklab` or `srgb`.
- **`$value`:** a static fallback for other tools; Variflow ignores it.

A scheme may override a derived token, which replaces the mix in that scheme.

**Mixing toward a token.** When `mix` is a reference, the mix follows that token in every
scheme. The demo set darkens buttons in light schemes and lightens them in dark ones with one
token, `color.mix.target` (black in Light, white in Dark), that each scheme overrides:

```json
"primary-hover": {
  "$value": "#2a4832",
  "$extensions": { "variflow": { "derive": { "from": "color.action.primary", "mix": "{color.mix.target}", "amount": 0.12, "space": "oklab" } } }
}
```

That compiles to `color-mix(in oklab, var(--vf-color-action-primary), var(--vf-color-mix-target) 12%)`,
declared again in every scheme block, so a Light card inside a Dark section gets Light's hover.

**Translucent colours.** `"mix": "transparent"` with `amount` 0.9 gives the base colour at 10%
opacity: shadow colours, scrims and tints stay tokens instead of hand-typed `rgba()`.

## Contrast pairs

```json
"contrastPairs": [
  { "fg": "color.text.default", "bg": "color.surface.default", "rule": "text" },
  { "fg": "color.action.primary", "bg": "color.surface.default", "rule": "ui" }
]
```

- **The rules:** `text` needs 4.5:1, and `ui` needs 3:1 (WCAG 2.x).
- **Every scheme:** each pair is checked in each scheme.
- **What a failure does:** a failing pair is a warning, unless you set `'contrastStrict' => true`
  in `config/variflow.php` (or **Contrast checks** on the Settings page); then a failing `text`
  pair blocks the build. A `text` pair below 1.5:1, which can't be read at all, blocks the build
  either way.
- **Translucent colours:** a translucent foreground is mixed over its background first.
- **Component variants:** a pair with a token that [variants](#component-variants) change is
  checked in every scheme × variant combination, and a failure names it ("in scheme "dark" with
  button:ghost").

## Component variants

A variant is a named look for one component: Primary, Outline or Ghost for a button. Editors pick
the name (a [variant field](FIELD.md#variant-mode)), never a colour. A variant is a set of overrides on one component group, applied where an element says
`data-vf-variant="button:outline"`, exactly as a scheme is for the whole set where an element
says `data-vf-scheme="dark"`.

```json
"component": {
  "$extensions": { "variflow": { "tier": "component" } },
  "button": {
    "$type": "color",
    "background": { "$value": "{color.action.primary}" },
    "text":       { "$value": "{color.action.on-primary}" },
    "border":     { "$value": "{color.action.primary}" },
    "background-hover": {
      "$value": "#2a4832",
      "$extensions": { "variflow": { "derive": { "from": "{component.button.background}", "mix": "{color.mix.target}", "amount": 0.12, "space": "oklab" } } }
    },
    "$extensions": { "variflow": {
      "label": "Button",
      "defaultVariant": "primary",
      "variants": {
        "primary": { "label": "Primary", "overrides": {} },
        "outline": { "label": "Outline", "description": "An edge and no fill.", "overrides": {
          "component.button.background": "{color.surface.default}",
          "component.button.text": "{color.action.secondary}",
          "component.button.border": "{color.action.secondary}"
        } }
      }
    } }
  }
}
```

- **Where:** on a group under `component` (`component.button`, `component.nav.link`), not on
  `component` itself, and not inside another group that has variants. Its **key** is the path
  after `component.`: `button`, `nav.link`. The key `scheme` is reserved.
- **Names** are slugs (lower-case letters, digits and `-`), unique in the group. `label` is what
  editors see (the name, capitalised, when there's none); `description` shows under it on the
  picker's cards. The group's own `label` names the component ("Button").
- **`defaultVariant`** must name one of the variants. The default is the group's own values: what
  an element without the attribute shows. So it has no overrides; change the tokens themselves.
- **Overrides** may only change tokens inside the group, and must keep each token's type. Values
  are written as anywhere else: a reference (`{color.surface.default}`) or a literal. A
  reference resolves as usual, so a variant stays a choice between semantic tokens and every
  scheme still applies.
- **Derived colours follow.** A derived token in the group (the hover above) recomputes from the
  variant's values, so Outline's hover is Outline's fill mixed, in every scheme. A variant may
  also override a derived token outright.
- **Schemes set colours; variants choose between them.** A scheme can't override a token a
  variant changes (the build says which); override the semantic token it refers to instead.
- **Not yet:** typography composites (give the group a font-size or font-weight token instead),
  and variants on groups outside `component`.

**In markup,** the attribute names the component and the variant; several components can share
an element, and the tokens are the same variables whatever the variant, so partials need no
change ([Variants in templates](TEMPLATES.md#component-variants)):

```html
<a class="btn" data-vf-variant="button:outline">Book a trip</a>
<li class="card" data-vf-variant="card:flat button:ghost">…</li>
```

**Nesting** works in every order: a variant inside a Dark section takes Dark's colours; a Dark
section inside an Outline element stays Outline, in Dark's colours; a variant inside another
variant of the same component wins, and resets what the outer one changed.

**What it compiles to:** a `variflow.variants` layer after the schemes, with one block per
variant, `[data-vf-variant~="button:outline"]`, re-declaring what the group's variants change.
Values stay `var()` references, so they resolve where they're used. For a scheme section nested
inside a variant, each scheme block carries small "space toggle" helpers for the tokens variants
override, so it evaluates the active variant's value with its own colours. Only tokens a variant
changes get them; a token file without variants compiles exactly as before.

**Renames and content.** Renaming a token rewrites variant overrides that refer to it (and the
override's key, when it's the token a variant overrides). A variant's reference (`button:outline`)
is what fields store: usage counts it, and the build guard refuses a token file
that removes or renames a variant content still uses, as it does for tokens. The failed build's
**Remap** screen then offers the component's other variants.

## Motion

Durations, easings and transitions are tokens like any other. By convention they live under
`motion`: `motion.duration.*`, `motion.easing.*` (`standard`, `enter`, `exit`…), `motion.distance.*`
(dimensions: how far something moves) and `motion.stagger.*` (durations). The names aren't
enforced.

```json
{
  "motion": {
    "duration": {
      "$type": "duration",
      "quick": { "$value": { "value": 150, "unit": "ms" } },
      "gentle": { "$value": { "value": 400, "unit": "ms" } }
    },
    "easing": {
      "$type": "cubicBezier",
      "standard": { "$value": [0.2, 0, 0, 1] },
      "bouncy": {
        "$value": [0.3, 1.4, 0.6, 1],
        "$extensions": {
          "variflow": { "spring": { "duration": { "value": 500, "unit": "ms" }, "bounce": 0.3 } }
        }
      }
    },
    "fade": {
      "$type": "transition",
      "$value": { "duration": "{motion.duration.quick}", "timingFunction": "{motion.easing.standard}" }
    }
  }
}
```

- **`cubicBezier`** is an easing curve, `[x1, y1, x2, y2]`. The x values must be between 0 and 1;
  the y values may go outside that, for curves that pull back or overshoot. It compiles to
  `cubic-bezier(0.2, 0, 0, 1)`.
- **`transition`** has a `duration`, a `timingFunction` and an optional `delay` (0ms when left
  out). Each is a value or a reference, to a `duration` and a `cubicBezier` token. It compiles to
  `150ms cubic-bezier(0.2, 0, 0, 1) 0ms`, with no property, so your CSS says what moves:
  `transition: opacity var(--vf-motion-fade);`.
- **Springs** are a Variflow extension on a `cubicBezier` token, so the file stays valid DTCG and
  other tools read the curve. As in Figma, a spring is either:
  - **time-based:** `{ "duration": "500ms", "bounce": 0.3 }`, with bounce from -1 to 1 (0 is no
    overshoot); or
  - **physics:** `{ "stiffness": 170, "damping": 26, "mass": 1 }`, with stiffness and mass above
    0 and damping 0 or more (mass defaults to 1).

### What a spring compiles to

CSS can't run a spring, but its `linear()` easing can follow one. Variflow solves the spring and
writes it as `linear()` (at most 40 points), with the token's own curve as the fallback for
browsers without `linear()`:

```css
:root {
  --vf-motion-easing-bouncy: linear(0, 0.0192 2%, 0.0859 4.5%, …, 1.0015 72%, 1);
  --vf-motion-easing-bouncy-duration: 983ms;
}
@supports not (transition-timing-function: linear(0, 1)) {
  :root {
    --vf-motion-easing-bouncy: cubic-bezier(0.3, 1.4, 0.6, 1);
  }
}
```

- The `linear()` runs until the spring settles. Its `-duration` property is that settle time, so
  use the two together:
  `transition: transform var(--vf-motion-easing-bouncy-duration) var(--vf-motion-easing-bouncy);`.
  A time-based spring's own duration is how long it takes to look arrived; it settles a little
  later.
- A CSS `linear()` easing imported from a stylesheet is kept the same way: it compiles back as
  written, with the nearest Bézier as its `$value` and fallback.
- **Schemes and variants** override motion tokens like any other token (a calmer scheme with
  longer durations, say). An override can be a spring too, written as the token is:
  `"motion.easing.enter": { "$value": [0.2, 0, 0, 1], "$extensions": { "variflow": { "spring": { … } } } }`.
  Each scheme block gets its own fallback. Where a token is a spring in one scheme but not in
  another, the other scheme's block resets its `-duration` (to the alias target's, or to nothing),
  so a section never borrows another scheme's settle time. Give the `var()` a fallback for that
  case: `var(--vf-motion-easing-enter-duration, 200ms)`.
- **The build warns** when a duration under `motion` is longer than 1s, and when a spring takes
  longer than 1.5s to settle. Motion that long feels slow.
- The Tokens page draws each easing's curve. Hover a row and a dot runs along it for the token's
  duration (none if your system asks for reduced motion).

## Motion presets

From 1.5.0, the `motion` group can name **presets**, built from its own tokens: entrances that
play once as an element scrolls into view, and interactions for hover, keyboard focus and press.
Editors pick a name ("Rise", "Lift on hover") in a Motion field; the file decides the timing.
They sit on the group's `$extensions.variflow`, beside its tokens:

```json
"motion": {
  "duration": { "$type": "duration", "quick": { "$value": "150ms" }, "gentle": { "$value": "400ms" } },
  "easing": {
    "$type": "cubicBezier",
    "standard": { "$value": [0.2, 0, 0, 1] },
    "enter": { "$value": [0.2, 0, 0, 1] },
    "bouncy": { "$value": [0.3, 1.4, 0.6, 1], "$extensions": { "variflow": { "spring": { "duration": "500ms", "bounce": 0.3 } } } }
  },
  "distance": { "$type": "dimension", "short": { "$value": { "value": 16, "unit": "px" } } },
  "stagger": { "$type": "duration", "default": { "$value": "60ms" } },
  "$extensions": { "variflow": {
    "entrances": [
      { "name": "fade", "label": "Fade", "fade": true, "duration": "{motion.duration.gentle}", "easing": "{motion.easing.enter}" },
      { "name": "rise", "label": "Rise", "fade": true, "move": { "from": "below", "distance": "{motion.distance.short}" }, "duration": "{motion.duration.gentle}", "easing": "{motion.easing.enter}" },
      { "name": "pop", "label": "Pop", "fade": true, "scale": { "from": 0.96 }, "duration": "{motion.duration.quick}", "easing": "{motion.easing.bouncy}" }
    ],
    "interactions": [
      { "name": "lift", "label": "Lift on hover", "hover": { "move": { "y": "-{motion.distance.short}" }, "shadow": "{shadow.raised}" }, "duration": "{motion.duration.quick}", "easing": "{motion.easing.standard}" }
    ],
    "stagger": "{motion.stagger.default}",
    "reducedMotion": "soften"
  } }
}
```

- **Every preset** has a `name` (lower-case letters, digits and `-`: it's the attribute value),
  an optional `label` and `description`, a `duration` and an `easing`. Names are unique across
  entrances and interactions. Timings are always references to the file's tokens, never literals.
- **Entrances** combine `fade` (`true`: from transparent), `move` (`from` `below`, `above`,
  `start` or `end`, and a `distance` token) and `scale` (`from`: a number, 1 is full size), and
  may have a `delay` token. They play from that start state to the element's own resting state.
- **Interactions** have a `hover` state (also used for keyboard focus) and a `press` state. Each
  can `move` (`x` and `y`, dimension tokens; `"-{…}"` for the other way), `scale` (a number), or
  change the `shadow`, `background` or `color` to a token.
- **A spring easing** runs over its settle time (its `-duration`), not the preset's `duration`,
  so the curve isn't squeezed. That includes an easing that refers to a spring.
- **`stagger`** is the delay between the children of a staggered container (60ms without one).
  Children revealed together play one after another, up to 8; the rest share the 8th's delay, so
  long lists don't crawl.
- **No keyframes, no exits.** Presets cover page entrances and hover effects; bespoke animation
  stays in your own CSS, which can still use the motion tokens.

Put `{{ variflowMotionCss() }}` in the page's `<head>` (after the token CSS) and the attributes do the rest:

```html
<section data-vf-enter="rise">…</section>
<ul data-vf-stagger>
  <li data-vf-enter="fade">…</li>
  <li data-vf-enter="fade">…</li>
</ul>
<a class="card" data-vf-interact="lift">…</a>
```

**Nothing stays hidden without the script.** Entrances on the first screen play as the page
loads, and the rest as they scroll into view, each once. So that the first screen doesn't flash
its end state first, the stylesheet holds entrances in their start state until the tag's small
deferred script runs, in browsers with JavaScript only. Without JavaScript the page shows
everything at once; if the script fails to load, everything shows after 3 seconds; a script
that arrives late (after 2.5 seconds) shows what was already seen at once. An entrance jumped
past (End, an anchor link) shows rather than staying hidden. Print shows everything. Put `data-vf-interact` on a
different element from `data-vf-enter` (an inner card, say): each sets its own transition.

### Reduced motion

`reducedMotion` says what visitors who ask their system for reduced motion get:

- **`soften`** (the default): entrances become fades of at most 150ms, with no movement, scale,
  delay or stagger; interactions keep their colour and shadow changes and drop movement and scale.
- **`off`**: no start states, no transitions and no movement. Everything is instant.
- **`none`**: no reduced-motion rules. Your own CSS decides.

A site can override the file's setting in `config/variflow.php`, for every site or one (under
`sites`):

```php
return [
    'reducedMotion' => 'off',
];
```

**Reduced-motion values.** A file can also give motion tokens their own reduced-motion values,
under `reduced` beside the presets. A Figma import writes these from a mode named like "Reduced"
on motion variables ([Importing design tokens](IMPORTING-DESIGN-TOKENS.md#motion)). The token
stylesheet then declares them under `prefers-reduced-motion: reduce`, and with `soften` they
replace the computed rules above:

```json
"$extensions": { "variflow": {
  "entrances": [ … ],
  "reduced": { "motion.duration.gentle": "100ms", "motion.distance.short": { "value": 0, "unit": "px" } }
} }
```

### What the build checks

- **Errors:** a preset that isn't an object with a name, a duration and an easing; a name used
  twice; an entrance or interaction that does nothing; a literal where a token belongs; a
  reference that doesn't resolve or names the wrong type (a duration must be a `duration` token,
  an easing a `cubicBezier`, a distance a `dimension`, a shadow a `shadow`, a colour a `color`); a
  `reducedMotion` other than the three above; a reduced-motion value for a token that isn't a
  motion token, or isn't valid; removing a preset content still uses.
- **Warnings:** an entrance longer than 1s, a move of more than 64px, and a spring easing that
  takes longer than 1.5s to settle; a setting Variflow doesn't know.

Without presets nothing changes: the CSS, the manifest and the build's hash are what they were.
With them a build also writes `tokens.<hash>.motion.css` and `tokens.<hash>.motion.js`, and the
manifest lists the presets under `motion`.

## Deprecating and renaming

- **Deprecate:** `"$deprecated": "Use color.text.link."` (or `true`). Editors stop being offered
  the token, and entries that use it keep working.
- **Rename:** use the control panel's **Rename…**, which writes the patch for you. The old name is kept under
  `$extensions.variflow.renames`, so content that stores it keeps resolving:

  ```json
  "renames": { "color.action.secondary": "color.action.accent" }
  ```

See [Changing tokens](CHANGING-TOKENS.md).

## A shared base file

Several sites can share a base file. Each site's file is merged over it:

```php
return [
    'baseTokensFile' => '@config/tokens/base.tokens.json',
];
```

## Multi-site

Each Craft site has its own token file, builds, usage index and settings. Override any setting per
site under `sites`, keyed by the site's handle, with the same keys:

```php
return [
    'sites' => [
        'shop' => ['tokensFile' => '@config/tokens/shop.tokens.json', 'prefix' => 'shop'],
    ],
];
```

A site without an entry under `sites` uses the top-level values, so sites share a token file
unless you say otherwise; each still gets its own build, in its own folder named after its handle.
A field's choices come from the live build of the site being edited.

## Grid and layout presets

A token file can define the site's grid: its columns, gutter, content widths and breakpoints, and
the **layout presets** pages are built from ("full", "8 / 4", "three across"). Editors pick a
preset, never column spans; how it reflows on smaller screens comes from the file too.

```json
"grid": {
  "columns": { "$type": "number", "$value": 12 },
  "minSpan": { "$type": "number", "$value": 3 },
  "gutter": { "$type": "dimension", "$value": "{space.md}" },
  "container": {
    "$type": "dimension",
    "default": { "$value": { "value": 1200, "unit": "px" } },
    "wide": { "$value": { "value": 1440, "unit": "px" } }
  },
  "$extensions": {
    "variflow": {
      "presets": [
        { "name": "full", "label": "Full width", "spans": [12] },
        { "name": "8/4", "label": "8 / 4", "spans": [8, 4], "stackBelow": "md" },
        { "name": "3-across", "label": "3 across", "spans": [4, 4, 4], "tablet": [6, 6, 12] }
      ]
    }
  }
},
"breakpoint": {
  "$type": "dimension",
  "sm": { "$value": { "value": 640, "unit": "px" } },
  "md": { "$value": { "value": 768, "unit": "px" } },
  "lg": { "$value": { "value": 1024, "unit": "px" } }
}
```

- **The tokens** are ordinary number and dimension tokens, found by their names:
  - `grid.columns`: the column count (a whole number);
  - `grid.gutter`: the space between columns, usually a reference to a `space.*` token;
  - `grid.container.default` and `grid.container.wide` (optional): content widths;
  - `grid.minSpan` (optional, default 1): the narrowest an item may be, in columns;
  - `breakpoint.sm`, `.md` and `.lg`, in px or rem, each wider than the last. Add more
    (`breakpoint.xl`) if presets need them.
- **They compile like any token:** `--vf-grid-columns`, `--vf-grid-gutter`,
  `--vf-grid-container-default`, `--vf-breakpoint-md`, …
- **`grid.columns` turns the grid on.** A file without it builds exactly as before. With it but
  without the gutter and the three breakpoints, the build warns and there's no grid yet.
- **Schemes** may change the gutter and the containers (a roomier scheme, say). They can't change
  `grid.columns`, `grid.minSpan` or a breakpoint: those are fixed when the site builds, because
  CSS media and container queries can't read custom properties. Trying is a build error.

**Presets** go in `$extensions.variflow.presets` on the `grid` group:

| Field | |
|---|---|
| `name` | Unique; letters, digits, `-`, `_` and `/` (`8/4`, `3-across`). Templates use it: `data-vf-layout="8/4"`. |
| `label` | What editors see. Defaults to the name. |
| `spans` | One per item, in columns. They must add up to `grid.columns`, and none may be below `grid.minSpan`. |
| `stackBelow` | A breakpoint name (default `md`). Below it, the items stack, one per row. |
| `tablet` | Optional spans used from `sm` until `stackBelow`, one per item. They wrap into rows, and each row must add up to `grid.columns`: `[6, 6, 12]` is two side by side, then one full width. |

So a 3-across with `"tablet": [6, 6, 12]` stacks below `sm`, shows two and one from `sm`, and three
across from `md`.

- **No presets?** You get the defaults for your column count: with 12, `full`, `6/6`, `8/4`, `4/8`,
  `3-across` and `4-across` (both wrapping two to a row on tablets), leaving out any with a span
  below `grid.minSpan`. The build report says when you're on the defaults.
- **Fit:** each preset gets a fit width, the narrowest slot (in columns) it fits in when it's
  nested, so that no item is narrower than `grid.minSpan`. With 12 columns and `minSpan` 3, an
  8/4 needs 9 columns and a 4-across needs all 12.
- **Errors** name the preset and its line: spans that don't add up, a span below `minSpan`, a
  duplicate name, a `stackBelow` that isn't a breakpoint, tablet spans that don't fill whole rows.

To use the presets in templates, see [Layouts](TEMPLATES.md#layouts).

## What a build checks

- **Errors stop the build:**
  - invalid JSON or structure;
  - a reference to a token that doesn't exist;
  - a reference loop;
  - two tokens that compile to the same CSS name;
  - removing a token content still uses (unless `renames` points it somewhere);
  - an invalid easing (an x value outside 0–1), spring or transition, or a transition that refers
    to the wrong type;
  - an invalid grid token or layout preset, or a scheme that changes the column count or a
    breakpoint;
  - an invalid component variant: an override outside its group, of the wrong type or to a token
    that doesn't exist, a missing default, a scheme that overrides what a variant changes, or
    removing a variant content still uses;
  - an invalid motion preset, or removing one content still uses
    ([Motion presets](#what-the-build-checks));
  - a `hidden` that isn't `true` or `false`;
  - an asset with an invalid name or value, a file that isn't there under the web root, or a
    scheme that swaps an asset that isn't declared.
- **Warnings don't stop it:**
  - contrast failures;
  - deprecated tokens still in use;
  - unsupported types;
  - a motion duration over 1s, or a spring that takes over 1.5s to settle;
  - an entrance over 1s, a move over 64px, or a preset's spring that takes over 1.5s to settle;
  - a labelled asset without `alt`.

`php craft variflow/verify` runs the same checks without publishing.

## Related

- [Getting started](GETTING-STARTED.md)
- [Templates](TEMPLATES.md)
- [Deploying](DEPLOYING.md)
