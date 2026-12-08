# Variflow Tokens for Craft CMS

`bison-digital/craft-variflow`, handle `variflow`, namespace `BisonDigital\Variflow\Craft\`.

Variflow Tokens brings a site's W3C DTCG design tokens into Craft. It compiles them to hashed CSS,
publishes a build only when the token file has no errors, keeps earlier builds for rollback, and
gives templates one Twig function to load the CSS. The Variflow Token field gives editors
token-only pickers, and every stored reference is tracked, so a build can't remove a token that
content still uses.

This covers Phases C1–C4b of the Craft port ([docs/porting.md](../docs/porting.md)): builds, the
console commands, Twig, the field, the usage index, the build guard, the CP section, renames,
deprecations and remaps, import, and field conversion.

## Requirements

Craft CMS 5 and PHP 8.2 or newer. See [docs/compat.md](../docs/compat.md).

## Install

```sh
composer require bison-digital/craft-variflow
php craft plugin/install variflow
php craft variflow/init      # writes config/tokens/site.tokens.json
php craft variflow/build
```

Then, in a layout template:

```twig
<head>
    {{ variflowCss() }}
    {{ variflowLayoutCss() }}  {# only if the token file has a grid #}
</head>
```

## Configuration

Optional: `config/variflow.php`. Every value may be an environment variable or start with an
alias. The keys match the ExpressionEngine add-on's settings without the `variflow_` prefix.

```php
<?php

return [
    'tokensFile' => '@config/tokens/site.tokens.json',   // default
    'baseTokensFile' => null,                            // a shared base file, merged under it
    'prefix' => 'vf',                                    // --vf-color-…
    'outputDir' => '@webroot/variflow-tokens',           // each site gets a folder named after its handle
    'outputUrl' => '@web/variflow-tokens',               // "@web": the web root on each site's domain
    'maps' => [],                                        // framework maps: 'bootstrap-5.3', or .json paths
    'autoBuild' => null,                                 // null: on in dev mode, off otherwise
    'contrastStrict' => false,
    'keepBuilds' => 5,
    'sites' => [
        'de' => ['tokensFile' => '@config/tokens/de.tokens.json'],   // per site, by handle
    ],
];
```

## Console

The same options, output and exit codes as the EE add-on's commands (0 ok, 1 errors in the token
file, 2 configuration or file problems).

| Command | What it does |
|---|---|
| `php craft variflow/init [--demo] [--path=] [--site=] [--force]` | Writes a starter token file (or the Fernhaven demo) |
| `php craft variflow/build [--site=<handle\|all>] [--force] [--dry-run] [--json] [-v]` | Validates, diffs, compiles and publishes. A failed build leaves the previous CSS live |
| `php craft variflow/verify [--site=] [--file=] [--json]` | Checks without publishing, for deploy scripts |
| `php craft variflow/rollback [<id>\|previous] [--to=] [--list] [--site=]` | Republishes an earlier build |
| `php craft variflow/doctor [--site=] [--no-http] [--json]` | Checks the set-up and says what to fix |
| `php craft variflow/import <file.css> [--out=] [--force] [--json] [--site=]` | A draft token file from a stylesheet's custom properties. Never writes the token file |
| `php craft variflow/import-tokens <file\|folder>… [--default=] [--schemes-from=] [--use=g:m,…] [--mode=f:m,…] [--extras=] [--no-labels\|--no-tiers\|--no-pairs\|--no-derive] [--out=] [--use-as-token-file] [--force] [--json]` | A draft token file from a Figma, Tokens Studio or DTCG resolver export, its modes as schemes |
| `php craft variflow/convert <handle> [--settings=] [--map=] [--accept-medium] [--keep-raw] [--dry-run] [--json] \| --resume=<id> \| --list` | Converts a Plain Text, Dropdown, Radio Buttons or Color field to a Variflow Token field, mapping its values onto tokens |
| `php craft variflow/convert-undo <id> [--dry-run]` | Puts a converted field's type, settings and values back |
| `php craft variflow/rewrite-run [--site=] [--dry-run]` | Finishes renames and deprecations the live build makes possible (what a publish does) |
| `php craft variflow/usage-rebuild [--site=] [--dry-run] [--queue]` | Rescans every Variflow field value and rebuilds the usage index. `--queue` runs it as a queue job |

## Twig

| Function | Output |
|---|---|
| `{{ variflowCss() }}` | `<link>` to the live build's CSS. `{inline: true}`: a `<style>` tag |
| `{{ variflowLayoutCss() }}` | `<link>` to the layout stylesheet; nothing without a grid |
| `{{ variflowValue('color.surface.default') }}` | `var(--vf-color-surface-default)`. Options: `part`, `format: 'raw'`, `scheme` |

The same are on `craft.variflow` (`craft.variflow.css()`). Each uses the current site, outputs
nothing when no build is live, and never throws on the front end.

## The Variflow Token field

Add a **Variflow Token** field to an entry type (or a Matrix field's entry type). Editors pick
from the live build:

- **Scheme** mode: one of the build's schemes (all, or the ones ticked).
- **Token** mode: tokens filtered by tier, type and name prefix, or an explicit list.
- **Variant** mode: one variant of a component group (`component.button`).

Only the build's current choices can be saved; a value that's already saved always saves again,
even if it's since been deprecated or removed. Templates:

| Template | Output |
|---|---|
| `{{ entry.theme }}` | `data-vf-scheme="dark"` (scheme mode) |
| `{{ entry.theme.class }}` / `.handle` | `vf-scheme-dark` / `dark` |
| `{{ entry.surface }}` | `var(--vf-color-surface-raised)` (token mode) |
| `{{ entry.surface.value }}` | the resolved value (`#ffffff`) |
| `{{ entry.heading.render({part: 'font-size'}) }}` | one part of a typography token (also `.value({part: …})`) |
| `{{ entry.buttonStyle }}` | `button:outline`, for `data-vf-variant` (variant mode) |
| `.name` / `.label` / `.stored` | the reference / its label / what's saved |
| `entry.theme is empty`, `.isEmpty()` | whether nothing is chosen |

The output follows the live build without re-saving entries. An empty or unresolved value outputs
the field's default, or nothing; problems go to Craft's log under `variflow`.

## Usage tracking and the build guard

Every saved Variflow value is indexed in `variflow_usage`: on each site's save, delete and
restore, for canonical content only (drafts and revisions aren't counted; applying a draft
updates the index). Matrix blocks are indexed as their own entries, with their top-level owner.
`variflow/build` fails, and the live CSS stays, when the token file removes a token, scheme or
variant that content still uses:

```
"color.surface.inverse" is used 1 time in content but no longer exists. Restore it, or add a rename to its replacement.
```

Restore it, or add a rename (`$extensions.variflow.renames`). If the index is ever out of step
(a database restore, a bulk import with events off), run `php craft variflow/usage-rebuild`.

## Control panel

**Variflow Tokens** in the CP nav, per site (Craft's site menu):

- **Tokens:** every token in the live build, with how often content uses it; filters by tier,
  type, status, group and search live in the query string, so links can be shared.
- **A token:** its alias chain, values and contrast per scheme, value formats and template
  snippet, and where content uses it. A Matrix block shows under the entry that holds it
  ("Home › Hero block › Surface") and links to that entry. Export CSV.
- **Schemes:** each scheme drawn on the same sample, or a compare table of overrides.
- **Builds:** the newest build's diff, why a build failed, the live build and the history.
  **Rebuild from file** and **Roll back** need the "Run builds and roll back" permission.
- **Settings:** what `config/variflow.php` sets (read-only), and per site: automatic builds,
  contrast checks and builds to keep ("Change settings" permission; a value config sets wins).

Permissions, under "Variflow Tokens": *View tokens, schemes and builds*, *Run builds and roll
back*, *Change settings*. Admins have all three.

The field's settings show which choices the filters give in the live build, and offer them as the
default, as you change them.

## Renaming, deprecating and remapping

On a token's page, **Rename…** and **Deprecate…** (with "Run builds and roll back") show the
impact, the patch to commit to the token file, and how stored values follow:

- **Rename, alias only:** content keeps the old name, which resolves through the rename.
- **Rename and rewrite:** once a build with the new name is live, content is rewritten to it.
- **Deprecate, keep values** or **swap them to a replacement now.**

The CP never writes the token file: commit the patch, then build. A build from the CP settles
changes in Craft's queue; `php craft variflow/build` and `variflow/rewrite-run` settle them at
once. Values are rewritten through Craft's element API (one revision per entry, of the outer
entry for a Matrix block, where its section keeps revisions), so Undo for Craft content is its
revisions. **Field settings** that name the old token (a field's explicit list or default) are not
rewritten, because they live in project config; they keep working through the rename, and the
change's note lists them to update.

When a build fails because content still uses a removed token or variant, the failure banner
offers **Remap**: pick a replacement that both builds have, and the content is rewritten.

## Import and field conversion

**Import** (Variflow Tokens › Tokens › Import, or the commands above) turns existing CSS custom
properties, or a Figma or Tokens Studio export, into a draft token file next to your token file
(`<name>.import.json`). It never replaces the token file; on a site with none, "Use as the token
file" makes the draft it.

**Convert a field** turns a Plain Text, Dropdown, Radio Buttons or Color field into a Variflow
Token field: every stored value is matched to a token or scheme (exact and high-confidence
matches on their own, medium ones when you accept them, outliers to the field default), the
field's type is switched, values are rewritten with a revision per entry, and the usage index
fills. Undo restores the old type, settings and every value exactly. Because switching a field's
type is a project config change, converting and undoing are refused when admin changes are off
(`allowAdminChanges`): convert in development, then deploy the project config. Reviews and dry
runs work anywhere. Both need the "Run builds and roll back" permission.

Import is review-only when admin changes are off: you can review a draft and download it, but
saving it into the project or using it as the token file is refused. Import in development,
then deploy the token file.

## GraphQL

A Variflow Token field resolves to a `VariflowToken` object, under Craft's own schema
permissions:

```graphql
{ entries(section: "pages") { ... on page_Entry {
    theme { stored css class handle }
    surface { name label css value state }
    heading { css(part: "font-size") value(part: "font-size") }
} } }
```

`css` is what `{{ entry.field }}` outputs; `value` is the resolved value; `part` picks one part
of a typography token.

## Big sites

Measured on 5,000 entries with a Matrix block each (20,000 references, DDEV on an M-series Mac):
a usage rebuild takes 3 s and a build 1 s. Rewrites go through the element API with a revision
per entry, about 45 ms a reference: a swap of 2,000 references took 93 s, so swaps and remaps
over 200 references run as queue jobs from the CP (Builds › Queued changes shows them). Converting
5,000 values took 159 s and its undo 167 s, so the Convert page hands fields over 300 values to
`php craft variflow/convert`.

## Events

`Builds::EVENT_AFTER_PUBLISH` fires when a build or rollback goes live, with the new build as
`$event->build`.

## Development

`core/` and `platform/` are bundled: `php tools/build.php` copies them into `craft/lib/` (not
committed), and this package's `composer.json` maps their namespaces there. Link the plugin into
a dev site with `php tools/link-craft.php <site>`; see [docs/dev-environment.md](../docs/dev-environment.md).
`tools/build.php` also copies the `<vf-picker>` bundle (built in `components/`) into
`resources/build/`; without it the field falls back to plain radios.

`php craft variflow/dev/demo --seed|--check=<step>|--remove` (devMode only; release packages
leave `src/console/controllers/dev/` out) seeds a demo section with Variflow fields and a Matrix
field for testing; `php craft variflow/dev/cp-check` checks the CP pages' data against the
database.

The CP pages reuse the EE add-on's language strings and stylesheet: `tools/build.php` writes
`src/translations/en/variflow.php` from EE's language file (`tools/craft-lang.php` gives
EE-specific strings Craft's wording) and copies `variflow-cp.css`/`.js` into `resources/cp/`.
None of these are committed.
