# Variflow Tokens for Craft CMS

Variflow Tokens brings your design tokens into Craft CMS 5. Your token file (W3C DTCG format)
lives in your repo. Variflow checks it, compiles it to one stylesheet, and gives editors a field
that only offers your tokens: a section's look ("Light", "Dark"), a single colour or spacing step,
or a component's variant. Entries store a reference such as `scheme:dark`, never a hex code.
Change the token file, build, and every entry follows.

## What's in it

- **Builds:**
  - checks the token file (missing references, loops, unknown types, contrast) and compiles it
    to a hashed stylesheet;
  - publishes only when there are no errors, so a bad file never replaces the live CSS;
  - lets you roll back to an earlier build.
- **The Variflow Token field:**
  - scheme cards, colour swatches, spacing steps or a dropdown;
  - works in entry types and in Matrix fields' entry types;
  - outputs CSS variables (`var(--vf-…)`) or a scheme attribute (`data-vf-scheme="dark"`), in
    Twig and in GraphQL.
- **Usage tracking:** every stored reference is indexed. A build that would remove a token
  content still uses stops and says where it's used.
- **Changing tokens safely:** rename and deprecate with a patch to commit, an optional rewrite
  of stored values (with a revision per entry), and remapping of removed tokens.
- **Retrofitting:**
  - turn an existing stylesheet's custom properties, or a Figma or Tokens Studio export, into a
    draft token file;
  - convert Plain Text, Dropdown, Radio Buttons and Color fields to Variflow Token fields, with
    a review of every value and Undo.
- **Tailwind CSS v4:** each build can write your tokens as a Tailwind theme, so
  `bg-action-primary` and `p-md` are utilities that follow schemes and rebuilds.
  [Tailwind CSS](TEMPLATES.md#tailwind-css)
- **Framework maps:** a Bootstrap 5.3 preset sets Bootstrap's own variables from your tokens.
- **Grid and layout presets:** define the grid (columns, gutter, containers, breakpoints) and
  layout presets in the token file; an opt-in layout stylesheet renders them, with their reflow,
  from a `data-vf-layout` attribute. [Grid and layout presets](TOKEN-FILES.md#grid-and-layout-presets)
- **Component variants:** named looks for a component (a button's Primary, Outline and Ghost)
  that editors pick by name. Each is right under every scheme, and contrast is checked per
  variant. [Component variants](TOKEN-FILES.md#component-variants)
- **Assets:** logos, marks and other files, named in the token file or added from Craft's Assets
  on Tokens › Assets, swapped per scheme, and output with `variflowAsset()` as a URL, an `<img>`
  or inline SVG. [Assets](TOKEN-FILES.md#assets)
- **An Integration API** for other plugins, the same as the ExpressionEngine add-on's (version
  5). [Developers](DEVELOPERS.md#the-integration-api)
- **Console commands:** build, verify, roll back, import, convert and more, for deploy scripts.
  `php craft variflow/doctor` checks your set-up.

The plugin shares its build, checks and pickers with Variflow Tokens for ExpressionEngine, so a
token file builds to the same CSS, byte for byte, in either CMS.

## Requirements

- Craft CMS 5.0 or later.
- PHP 8.2 or later, with the json, mbstring and ctype extensions (standard on most hosts).
- The database Craft itself uses. Variflow adds seven tables, and removes them when you
  uninstall it.
- Shell access to run `php craft` is recommended for deploys, but not required: the control
  panel can build too.

## The guide

1. [Getting started](GETTING-STARTED.md): install, a token file, a build, your first field.
2. [Token files](TOKEN-FILES.md): the format, Variflow's extensions, schemes, base files and
   multi-site.
3. [The Variflow Token field](FIELD.md): settings, what editors see, Matrix.
4. [Twig and GraphQL](TEMPLATES.md): the CSS functions, values, field output, schemes in markup,
   and the GraphQL type.
5. [The control panel](CONTROL-PANEL.md): each page, and its permissions.
6. [Changing tokens](CHANGING-TOKENS.md): rename, deprecate, queued changes and remap.
7. [Retrofitting a site](RETROFITTING.md): import from CSS, field conversion, framework maps.
8. [Deploying](DEPLOYING.md): builds in deploy scripts, project config, auto-build, rollback.
9. [Console commands](CLI.md): every command, its options and exit codes.
10. [Troubleshooting](TROUBLESHOOTING.md): start with `variflow/doctor`.

For plugin and module developers: [Developers](DEVELOPERS.md) (the publish event, the services,
and the field's value in PHP).

The same guide is in the control panel under **Variflow Tokens › Docs**.

## Licensing

Variflow Tokens is a commercial plugin, licensed through the Craft Plugin Store. Buy it there, and
Craft handles the licence like any other plugin's. Nothing in Variflow checks a licence or
counts down a trial: every page, command and template function works the same on every site.

## Support

- This guide online: [gobison.digital/docs-craft/variflow-tokens-craft](https://gobison.digital/docs-craft/variflow-tokens-craft).
- Help and questions: [gobison.digital/support](https://gobison.digital/support) or
  [jon@gobison.digital](mailto:jon@gobison.digital).
- Version history: [CHANGELOG.md](CHANGELOG.md).
- Before you ask for help, run `php craft variflow/doctor` and include its output.

Variflow Tokens is made by Bison Digital.
