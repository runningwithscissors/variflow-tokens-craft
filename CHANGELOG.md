# Release Notes for Variflow Tokens (Craft CMS)

## 1.0.0 - 2026-12-08

The first release of Variflow Tokens for Craft CMS 5. It does everything Variflow Tokens 1.5.1
for ExpressionEngine does, with Craft's commands, Twig functions, field and control panel.

### Builds
- Keep your design tokens in one W3C (DTCG) token file. `php craft variflow/build` validates it,
  compiles hashed CSS custom properties and publishes them only when nothing fails; a failed
  build leaves the previous CSS live.
- `variflow/init` (with `--demo`), `variflow/verify`, `variflow/rollback` and `variflow/doctor`.
- Automatic builds on control panel requests, on by default in dev mode.
- `config/variflow.php`, with per-site settings by site handle.
- Colour schemes, component variants, a layout grid, assets and motion presets, all from the
  token file. Contrast pairs are checked on every build, and text below 1.5:1 (text you can't
  read) fails the build even with `contrastStrict` off.

### Templates
- `{{ variflowCss() }}`, `{{ variflowLayoutCss() }}`, `{{ variflowValue('…') }}`,
  `{{ variflowAsset('…') }}` and `{{ variflowMotionCss() }}`, also on `craft.variflow`.
- Motion presets: entrances, interactions and stagger through `data-vf-enter`,
  `data-vf-stagger` and `data-vf-interact`, with reduced motion softened by default. Nothing stays
  hidden without the script.
- Assets: an asset's URL, an `<img>` with its alt text, or inline SVG, refusing SVG that could run
  script.
- Tailwind CSS v4: set `tailwindFile` and every build writes your tokens as a Tailwind theme, so
  `bg-action-primary`, `p-md` and `text-lg` are utilities that follow schemes and rebuilds.
  `tailwindDefaults` keeps Tailwind's own values beside them or replaces them. See
  [Tailwind CSS](TEMPLATES.md#tailwind-css).

### The Variflow Token field
- Editors pick colours, spacing, type, schemes, variants and motion from a visual picker of the
  live build's tokens, in entries and Matrix fields. The field can be limited to token types,
  groups or schemes.
- GraphQL: a Variflow Token field resolves to a `VariflowToken` object.
- Usage tracking: every stored token is indexed, so the build guard refuses a build that removes
  a token content still uses, and each token's page lists where it's used.

### The control panel
- Tokens, a token's page with where it's used (with CSV export), Schemes, Assets, Builds
  (rebuild, roll back), Settings, Health and the user guide, per site, with three permissions.
- Health shows `variflow/doctor`'s checks, each with what to fix, and which user they ran as. The
  CSS URL is checked after the page loads; a host that blocks requests to itself shows "couldn't
  check from here", not a failure. The empty Tokens page shows the same check.
- Rename and deprecate tokens with a patch to commit; content is rewritten once the build is
  live. Remap removed tokens from a failed build.
- Import CSS, Figma variables and Tokens Studio files into a token file, and convert Plain Text,
  Dropdown, Radio Buttons and Color fields to Variflow Token fields, with undo.

### For developers
- The Integration API (version 7): read tokens, schemes, variants, assets, the grid and motion
  presets, and reuse the picker in your own plugin's fields. See
  [Developers](DEVELOPERS.md#the-integration-api).
- Content sources: a plugin that stores tokens in its own storage registers a source
  (`Usage::EVENT_REGISTER_CONTENT_SOURCES`), and usage, the build guard and renames cover it;
  `recordUsage()` and `forget()` keep its rows current. See
  [Writing a content source](DEVELOPERS.md#writing-a-content-source).
