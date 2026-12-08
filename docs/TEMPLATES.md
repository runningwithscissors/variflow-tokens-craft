# Twig and GraphQL

Three things go into templates: the stylesheet, the values of individual tokens, and the output
of Variflow Token fields. All of them point at the live build, so a new build restyles every page
without changing a template. Each function works for the current site, outputs nothing when
there's no live build, and never throws on the front end: a problem goes to Craft's log, under the
`variflow` category.

The functions are also on `craft.variflow`: `{{ craft.variflow.css() }}`,
`{{ craft.variflow.layoutCss() }}` and `{{ craft.variflow.value('…') }}` are the same as the ones
below.

## The stylesheet

```twig
{{ variflowCss() }}
```

This outputs `<link rel="stylesheet" href="…/tokens.<hash>.css">`, the live build's CSS. Put it in
your layout's `<head>`, after any framework CSS that a framework map sets (Bootstrap, say).

- `{{ variflowCss({inline: true}) }}` outputs the CSS in a `<style>` tag instead.
- The file name changes with every build, so browsers and CDNs never serve a stale copy.
- The previous five builds' files are kept, so a page cached with an older link keeps working.

The stylesheet declares every token on `:root`, then one block per scheme. Each block matches
`[data-vf-scheme="<name>"]` and the class `.vf-scheme-<name>`, and is wrapped in cascade layers
(`variflow.tokens`, `variflow.schemes`, and `variflow.variants` when the token file has
[component variants](#component-variants)), so your own CSS wins without fighting specificity.

## Tailwind CSS

Variflow can give Tailwind CSS v4 your tokens as its theme, so `bg-action-primary`, `p-md`,
`text-lg` and `rounded-pill` are utilities. Set a file in `config/variflow.php`:

```php
return [
    'tailwindFile' => '@root/src/css/variflow.css',
];
```

Every build writes the theme there. Import it after Tailwind in your stylesheet:

```css
@import "tailwindcss";
@import "./variflow.css";
```

Keep `{{ variflowCss() }}` in your layout: the utilities use Variflow's CSS variables
(`bg-action-primary` is `background-color: var(--vf-color-action-primary)`).

- **Schemes and variants work.** A utility inside `data-vf-scheme="dark"` takes the dark value,
  because the variable changes, not the class.
- **New values need no Tailwind build.** The file changes only when tokens are added, renamed or
  removed, so commit it and let your front-end build pick it up like any other source file. A
  build with the same tokens leaves it alone.
- **Tailwind's own values stay** (`bg-red-500`, `p-4`). To keep to your tokens, set
  `'tailwindDefaults' => 'replace'`: then only tokens get utilities wherever you have tokens of
  that kind (colours, spacing, font sizes and so on), and Tailwind keeps its own everywhere else.
- **Several sites:** `{site}` in the path is the site's handle
  (`'@root/src/css/{site}.variflow.css'`), or set `tailwindFile` per site under `sites`.

| Tokens | Tailwind | Example utility |
|---|---|---|
| Colours | `--color-*` | `color.action.primary` → `bg-action-primary` |
| `space.*`, `spacing.*` | `--spacing-*` | `space.md` → `p-md`, `gap-md` |
| `font.size.*` | `--text-*` | `font.size.lg` → `text-lg` |
| Typography tokens | `--text-*`, with line height, weight and letter spacing | `typography.body` → `text-body` |
| Font families, weights | `--font-*`, `--font-weight-*` | `font-body`, `font-bold` |
| `line-height.*`, `letter-spacing.*` | `--leading-*`, `--tracking-*` | `leading-tight` |
| `radius.*`, `shadow.*` | `--radius-*`, `--shadow-*` | `rounded-pill`, `shadow-md` |
| `breakpoint.*` | `--breakpoint-*` | `md:p-xl` |
| `container.*`, `grid.container.*` | `--container-*` | `max-w-wide` |
| Easing | `--ease-*` | `ease-out` |

The start of the name is dropped (`font.size.lg` is `text-lg`). Component-tier tokens stay out:
they belong in your components' CSS. A breakpoint is written as its value, because media queries
can't read variables, so it needs a plain length (`760px`, `48rem`). A token that would take a name
another token already has is left out, and the file's opening comment says which.

## Layouts

When the token file has a [grid and layout presets](TOKEN-FILES.md#grid-and-layout-presets), a
second, opt-in stylesheet renders them:

```twig
{{ variflowCss() }}
{{ variflowLayoutCss() }}
```

`{{ variflowLayoutCss() }}` outputs a `<link>` to the live build's layout stylesheet
(`{inline: true}` for a `<style>` tag). It's a separate function so each outputs one stylesheet,
and only pages that want layouts load it. With no grid in the token file it outputs nothing. It's
small (a few KB), and cached and versioned with the build like the token CSS.

Three attributes do the rest; there are no classes to learn:

```html
<div data-vf-container="default">
  <div data-vf-layout="8/4" data-vf-order="reverse">
    <article>…main…</article>
    <aside>…sidebar…</aside>
  </div>
</div>
```

| Attribute | |
|---|---|
| `data-vf-layout="<preset>"` | A CSS grid on `--vf-grid-columns` with `--vf-grid-gutter` between columns. Its children take the preset's spans, its tablet spans from `sm`, and stack below. With more children than spans the pattern repeats, so eight items in a `4-across` make two rows. |
| `data-vf-container="default"`, `"wide"`, `"full"` | Centred, at most `grid.container.default` or `.wide` wide, with the gutter as side padding. `full` is edge to edge, without padding. |
| `data-vf-order="reverse"` | While the items are stacked, the last comes first. Put a sidebar or image after the main content in the markup, and it still leads on phones. |
| `data-vf-layout="custom"` | Widths that aren't a preset: each child gives its own span in whole grid columns, `<div style="--vf-span: 7">`. They stack below `md` and take their spans from there. |

- **Nesting:** layouts nest, and each one reflows by **its own width**, not the screen's: they're
  CSS container queries, so a 6/6 inside the narrow column of an 8/4 stacks as it would on a
  phone. A layout needs a width from its parent (a block, or a grid cell, as here); inside a flex
  row, give it `flex: 1`.
- **Breakpoints** are written in as the build's values, since queries can't read CSS variables.
  Change a breakpoint in the token file and rebuild.
- **Browsers:** container queries work in every current browser (Chrome and Edge 105, Safari 16,
  Firefox 110, all from 2022–23). An older browser shows every layout stacked, which still reads.
- **Schemes:** the layout stylesheet sets no colours, and a scheme that changes the gutter or a
  container width changes the layouts inside it.
- **Your CSS wins:** the rules are in the `variflow.layout` cascade layer. Override the gap of the
  rows with `row-gap`, or align items with `align-items`, in your own CSS. Don't change `gap` or
  `column-gap`: that's the gutter between every column.

## Motion

When the token file has [motion presets](TOKEN-FILES.md#motion-presets), a third opt-in tag
outputs the motion stylesheet and a small script (about 1 KB) that plays them:

```twig
{{ variflowCss() }}
{{ variflowMotionCss() }}
```

`{{ variflowMotionCss() }}` (also `craft.variflow.motionCss()`) outputs a `<link>` to the live build's motion stylesheet and a `<script defer>`
(`{inline: true}` for both in the page). Only pages that want motion load them; with no presets in the
token file it outputs nothing. Both are cached and versioned with the build. Three attributes do
the rest:

| Attribute | |
|---|---|
| `data-vf-enter="<entrance>"` | Plays the entrance once: as the page loads for elements on the first screen, and as it scrolls into view for the rest |
| `data-vf-stagger` | On a container: its children with `data-vf-enter` that come into view together play one after another, the stagger token apart, up to 8 |
| `data-vf-interact="<interaction>"` | The interaction's hover (and keyboard focus) and press states |

```html
<section data-vf-enter="rise">…</section>
<ul class="cards" data-vf-stagger>
  <li data-vf-enter="fade"><a class="card" data-vf-interact="lift" href="…">…</a></li>
  …
</ul>
```

- **Nothing stays hidden without the script.** The stylesheet holds entrances in their start state
  until the script runs, so the first screen doesn't flash its end state first. Without JavaScript
  and in print, everything shows at once; if the script fails to load, everything shows after
  3 seconds.
- **The resting state is the element's own.** An entrance plays from its start state (faded,
  moved, scaled) to how your CSS draws the element, so screenshots and editors see the end state.
- **Reduced motion:** visitors who ask for it get the file's `reducedMotion` (soften: short fades,
  nothing moves; off: nothing animates; none: your CSS decides). See
  [Reduced motion](TOKEN-FILES.md#reduced-motion).
- **One transition per element:** put `data-vf-interact` on a different element from
  `data-vf-enter` (the card inside the list item, as above).
- **Your CSS wins:** the rules are in the `variflow.motion` cascade layer, and they use the
  `translate` and `scale` properties, so your own `transform` is left alone.

For a **motion field**, `entrance` ([Motion mode](FIELD.md#motion-mode)):

| Twig | Output |
|---|---|
| `{{ entry.entrance }}` | `rise`: the attribute's value |
| `{{ entry.entrance.attribute }}` | `data-vf-enter="rise"` (an interaction: `data-vf-interact="lift"`) |
| `{{ entry.entrance.kind }}` | `entrance` or `interaction` |
| `{{ entry.entrance.name }}` | `motion:rise` |
| `{{ entry.entrance.label }}` | `Rise` |

```twig
<section data-vf-enter="{{ entry.entrance }}">…</section>
<section {{ entry.entrance.attribute }}>…</section>
```

## A single token

```twig
{{ variflowValue('color.action.primary') }}
→ var(--vf-color-action-primary)

{{ variflowValue('typography.body', {part: 'font-size'}) }}
→ var(--vf-typography-body-font-size)

{{ variflowValue('color.action.primary', {format: 'raw', scheme: 'dark'}) }}
→ #93b89a
```

- **`format: 'raw'`** gives the resolved value, without `scheme` as `:root` has it. Use it where
  CSS variables don't work: an email, a `<meta name="theme-color">`.
- **Renamed tokens:** old names keep working through the token file's `renames`.
- **Nothing to show:** with no live build, or a name that doesn't exist, the function outputs
  nothing and logs why.

## Assets

A logo or other file from the token file's [assets](TOKEN-FILES.md#assets), or one added on
[Tokens › Assets](CONTROL-PANEL.md#assets):

```twig
{{ variflowAsset('logo') }}
→ https://example.com/images/logo.svg

{{ variflowAsset('logo', {as: 'img', class: 'site-logo', width: 160, height: 40}) }}
→ <img src="https://example.com/images/logo.svg" alt="Fernhaven" class="site-logo" width="160" height="40">

{{ variflowAsset('logo', {scheme: 'dark'}) }}
→ https://example.com/images/logo-reversed.svg

{{ variflowAsset('logo', {as: 'inline', class: 'site-logo'}) }}
→ <svg role="img" aria-label="Fernhaven" class="site-logo" …>…</svg>

{% set logo = craft.variflow.namedAsset('logo') %}
<a href="/"><img src="{{ logo.url }}" alt="{{ logo.alt }}"></a>
```

- **`as`:** `url` (the default), `img` or `inline`. The URL is plain text, so Twig escapes it as
  usual; `img` and `inline` output HTML.
- **Paths:** a value starting with `/` is a path from the web root (`@webroot`), and its URL is
  that path on the site's domain. A site at `https://example.com/de/` still gets
  `https://example.com/images/logo.svg`, where the file is. `https://` values are used as they
  are.
- **`img`:** takes `class`, `width`, `height` and `loading`. `alt` replaces the asset's alt text
  (`{alt: ''}` for none).
- **`inline`:** prints an `.svg` file's markup, so `fill="currentColor"` takes the text colour
  around it. It works only for `/…` files under `@webroot`. Variflow adds `role="img"` and
  `aria-label` from the alt text, or `aria-hidden="true"` for a decorative asset. A file with
  script, event attributes, or links or `url()`s to anything outside itself is refused: the
  function outputs nothing, and in dev mode Craft's log says why.
- **`scheme`:** that scheme's file. Without it, the default scheme's, as `:root` has it. An
  inline or `<img>` logo doesn't follow `data-vf-scheme` the way CSS does. Use the CSS variable
  for that, or output one per scheme.
- **Your own markup:** `craft.variflow.namedAsset('logo')` gives `url`, `alt` (`""` decorative,
  null none), `label`, `value` (as written in the file), `cssName`, `description` and `schemes`
  (scheme handle → URL, for schemes that swap the file). `craft.variflow.namedAssets()` lists
  them all.
- **Also:** `craft.variflow.asset('logo', {…})` is the same function.
- **Nothing to show:** with no live build or an unknown name, the function outputs nothing and
  the log says why. `variflowValue()` never answers for an asset.

Assets compile to custom properties too, so CSS uses them like any token, and they follow
`data-vf-scheme`:

```css
.site-logo { background-image: var(--vf-asset-logo); }
```

## Token fields

For a token field, `sectionBackground`:

| Twig | Output |
|---|---|
| `{{ entry.sectionBackground }}` | `var(--vf-color-surface-inverse)` |
| `{{ entry.sectionBackground.render({part: 'font-size'}) }}` | For a typography token: `var(--vf-typography-body-font-size)`. A typography token needs `part`: font-family, font-size, font-weight, line-height or letter-spacing. |
| `{{ entry.sectionBackground.value }}` | `#112017`, the resolved value (`.value({part: …})` for typography). It's fixed when the page renders, so prefer the `var()` in cached templates |
| `{{ entry.sectionBackground.name }}` | `color.surface.inverse` (renames followed) |
| `{{ entry.sectionBackground.label }}` | `Surface inverse` |

```twig
<section style="background: {{ entry.sectionBackground }}; padding-block: {{ entry.sectionSpace }}">
```

## Scheme fields

For a scheme field, `sectionLook`:

| Twig | Output |
|---|---|
| `{{ entry.sectionLook }}` | `data-vf-scheme="dark"`: put it inside an element's opening tag |
| `{{ entry.sectionLook.class }}` | `vf-scheme-dark` (the CSS matches this class too) |
| `{{ entry.sectionLook.handle }}` | `dark` |
| `{{ entry.sectionLook.name }}` | `scheme:dark` |
| `{{ entry.sectionLook.label }}` | `Dark` |

```twig
<section {{ entry.sectionLook }}>
    …everything in here uses the Dark values…
</section>
```

The attribute is output as markup, so Twig doesn't escape it. Labels, names, handles and classes
are plain strings, which Twig escapes as usual. Schemes nest: a Light card inside a Dark section
is Light.

## Component variants

When the token file gives a component [variants](TOKEN-FILES.md#component-variants), the
`data-vf-variant` attribute picks one: the component's key, a colon, the variant's name. Style the
component once, with its tokens; the attribute changes their values.

```css
.btn { background: var(--vf-component-button-background); color: var(--vf-component-button-text);
       border: 2px solid var(--vf-component-button-border); }
.btn:hover { background: var(--vf-component-button-background-hover); }
```

```html
<a class="btn" href="/trips">Reserve</a>                                  <!-- the default, Primary -->
<a class="btn" data-vf-variant="button:outline" href="/gift">Gift a trip</a>
<li class="card" data-vf-variant="card:flat button:ghost">…</li>          <!-- two components -->
```

- **Several components, one element:** separate them with spaces. Each applies to its own
  component's tokens.
- **Scopes like a scheme:** everything inside the element takes the variant, so put it on a
  wrapper to restyle every button in it.
- **Nesting, in any order:** a variant inside a Dark section uses Dark's colours; a Dark section
  inside an Outline wrapper keeps Outline, in Dark's colours; an inner variant of the same
  component wins.
- **No attribute** means the default variant. Write it out (`button:primary`) to reset an outer
  variant.

For a **variant field**, `buttonStyle` ([Variant mode](FIELD.md#variant-mode)):

| Twig | Output |
|---|---|
| `{{ entry.buttonStyle }}` | `button:outline`: the attribute's value, so several can share one attribute |
| `{{ entry.buttonStyle.handle }}` | `outline` |
| `{{ entry.buttonStyle.name }}` | `button:outline` |
| `{{ entry.buttonStyle.label }}` | `Outline` |

```twig
<a class="btn" data-vf-variant="{{ entry.buttonStyle }}" href="{{ entry.link }}">{{ entry.title }}</a>
<article class="card" data-vf-variant="{{ entry.cardStyle }} {{ entry.buttonStyle }}">…</article>
```

## Every property

Every Variflow Token field value has these, whatever its mode:

| Property | |
|---|---|
| `.stored` | What's saved: the reference, or `''` when nothing is chosen |
| `.name` | The reference that applies: the stored one, or the field's default |
| `.label` | Its label |
| `.value` / `.value({part: …})` | The resolved value |
| `.render({part: …})` | The default output, with options |
| `.class`, `.handle` | Scheme and variant fields: the class, and the scheme's or variant's name |
| `.attribute`, `.kind` | Motion fields (1.5.0): `data-vf-enter="rise"`, and `entrance` or `interaction` |
| `.state` | `default`, `selected`, `deprecated` or `unresolved` |
| `is empty`, `.isEmpty()` | Whether nothing is chosen (the default may still be output) |

## Empty and missing values

- **Empty:** the field's default is output.
- **A saved value that's no longer in the live build:** the default is output.
- **No default:** nothing is output, never a broken `var()`.
- **Renamed tokens** keep working through the token file's `renames`.

Problems (an unresolved value, no live build) are logged under `variflow`, never shown on the
page. For conditionals, see [Empty values](FIELD.md#empty-values).

## In Matrix

A Matrix field's nested entries are entries, so their Variflow fields work the same way:

```twig
{% for block in entry.pageSections.all() %}
  <article {{ block.cardLook }} style="border-color: {{ block.highlight }}">…</article>
{% endfor %}
```

## GraphQL

A Variflow Token field is a `VariflowToken` object in Craft's GraphQL API, with the same output as
in Twig, read from the live build of the entry's site when it's queried:

| Field | |
|---|---|
| `stored` | The stored reference (`color.surface.raised`, `scheme:dark`, `button:outline`); empty when the field default applies |
| `name` | The reference that applies: the stored one, or the field default |
| `label` | Its label |
| `css` | The default output: `var(--…)`, `data-vf-scheme="…"`, or the variant value. `css(part: "font-size")` for a typography token's part |
| `value` | The resolved value (`#ffffff`, `1rem`…). `value(part: "font-size")` for typography |
| `class` | Scheme fields: the scheme class (`vf-scheme-dark`) |
| `handle` | Scheme and variant fields: the scheme or variant name |
| `state` | `default`, `selected`, `deprecated` or `unresolved` |

```graphql
{
  entries(section: "pages") {
    title
    ... on page_Entry {
      sectionLook { handle label }
      sectionBackground { css value }
      heading { css(part: "font-size") }
      buttonStyle { stored handle }
    }
  }
}
```

```json
{
  "sectionLook": { "handle": "dark", "label": "Dark" },
  "sectionBackground": { "css": "var(--vf-color-surface-inverse)", "value": "#112017" },
  "heading": { "css": "var(--vf-typography-heading-font-size)" },
  "buttonStyle": { "stored": "button:outline", "handle": "outline" }
}
```

- **Schemas:** the field shows wherever its entry type does: give the schema access to the
  section, as for any field.
- **Headless front ends** still need the stylesheet, which isn't in the GraphQL schema: the
  values are `var(--vf-…)` references and attribute values that resolve against it. `css` for a
  scheme field is the whole attribute (`data-vf-scheme="dark"`); use `handle` to build your own.
- **`value`** is fixed when the query runs. Prefer `css` where the response is cached.

## Related

- [The Variflow Token field](FIELD.md)
- [Token files](TOKEN-FILES.md): schemes, component variants and how they compile.
- [Retrofitting a site](RETROFITTING.md): framework maps for Bootstrap.
