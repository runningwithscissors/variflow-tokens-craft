# Retrofitting a site

You don't need to start from scratch. There are three tools for sites that already have CSS and
content:
- **Import** turns your stylesheet's custom properties into a token file. If your design system
  is in Figma, Tokens Studio or Sketch, import that instead: see
  [From Figma, Tokens Studio or Sketch](IMPORTING-DESIGN-TOKENS.md).
- **Field conversion** moves fields where editors typed colours by hand onto tokens.
- **Framework maps** point Bootstrap's own variables at your tokens.

Import and Convert a field need the **Run builds and roll back** permission. Both write things
that should come from a deploy (a token file, a field's type in project config), so with
`allowAdminChanges` off they're review-only: run them in development, then commit and deploy.

## Import from existing CSS

**Variflow Tokens › Tokens › Import**, the **CSS** tab. It's also linked from Settings and from the
empty Tokens page.

1. **Pick CSS:** paste a stylesheet, or give the path to a `.css` file inside the project folder (up
   to 1 MB).
2. **Review:**
   - **What gets imported:** custom properties on `:root`, `html` or `:host` become tokens.
     Properties under a dark-mode selector (`[data-theme="dark"]`, `[data-bs-theme=dark]`,
     `.dark`, `@media (prefers-color-scheme: dark)`) become scheme overrides, and `var(--other)`
     becomes a reference.
   - **Motion:** easings (`cubic-bezier()`, `ease-out` and the other keywords, `linear()`) become
     `cubicBezier` tokens and a transition shorthand without a property (`200ms ease-out`) a
     `transition` token. A `linear()` easing is kept as written, with the nearest Bézier as its
     fallback. A shorthand that names a property or lists several (`opacity 200ms ease-in-out`)
     gives its first duration and easing as two tokens; the review says so.
   - **Prefixes:** a prefix most names share (`--bs-`) is dropped.
   - **Per row:** rename the token, change its type or tier, or leave it out.
   - **Confidence:** a value's form (`#0d6efd`, `16px`) gives high confidence. A guess (a named
     colour, a unitless number) gets medium confidence, marked **check**.
   - **Not imported:** anything that can't be classified (`calc()`, `color-mix()`, a property
     only set inside `.card`) is listed with the reason, and isn't imported unless you pick a
     type for it.
3. **Token file:**
   - the draft, with **Download** and **Copy JSON**;
   - the `php craft variflow/import` command that writes the same file;
   - if the site has no token file yet, the `config/variflow.php` line to add.

Import never writes your token file. Review the draft, add labels and contrast pairs, commit it,
then build. From the command line:

```sh
php craft variflow/import web/css/main.css
```

This writes `site.tokens.import.json` next to your token file; `--json` prints it instead. Paths
are from the project root. With admin changes off, the command prints the review and writes
nothing (`--json` still prints the draft).

## Convert a field to tokens

For fields where editors typed hex codes, or picked from a hand-made list: Plain Text, Dropdown,
Radio Buttons and Color fields, wherever their field layouts place them (Matrix entry types
included).

**Variflow Tokens › Settings › Convert a field.**

1. **Pick field:**
   - The list shows each field you can convert, where it's used, and how many entries have a
     value, then past conversions.
   - Choose one, and you get the Variflow Token field's settings form, pre-filled from what the
     field holds. Every value names a scheme? Scheme mode. Mostly colours? Token mode, with the
     colour tokens the values match.
2. **Review mappings.** One row per distinct stored value: how many entries hold it, the nearest
   token, the confidence, and **Map to**.
   - **Exact:** the same colour (or the token's name, label or value), within ΔE 0.5.
   - **High:** within ΔE 2.
   - **Medium:** within ΔE 5. It's pre-filled but outlined amber: **check** it.
   - **Outliers** (Low, No value, Unparseable) never map on their own. They become the field
     default unless you pick a token for them. **Keep outliers as raw values** is an escape hatch:
     editors then see those values as unresolved.

   ΔE is how different two colours look: about 1 is the smallest difference anyone notices side
   by side.

   **Dry run** says how many values and entries would change, and how many revisions would be
   saved. It writes nothing.
3. **Convert:**
   - **Backup first:** the field's current values are saved.
   - **The switch:** the field becomes a Variflow Token field with the same ID, handle, name and
     translation settings, and every value is rewritten through the element API.
   - **Revisions:** each changed entry gets a revision where its section keeps revisions.
   - **Usage:** the usage index fills as the values are written.
   - **The result** has **Undo conversion**, which puts the old type, settings and values back.
     A value an editor changed since the conversion is left alone.

**Templates keep working.** `{{ entry.heroBg }}` now outputs `var(--vf-…)`, which works anywhere
the old hex worked in CSS. Use `{{ entry.heroBg.value }}` where you need the literal value. A
Dropdown that held `dark` or `light` converted to a scheme field outputs `data-vf-scheme="dark"`,
so move it from a class or `data-` attribute's value to the element's opening tag.

**Things to know:**
- **Project config:** switching the field's type is a project config change, like any field
  change. Convert in development (admin changes on), then deploy the project config. With admin
  changes off, the page says **Review only**, and Convert, Finish and Undo are disabled; the
  console command refuses too.
- **Content is converted where you run it.** The values are rewritten in that environment's
  database. Deploying the project config switches the field's type elsewhere, but doesn't rewrite
  the content there, and a stored hex that isn't a token shows as unresolved (the field's
  default is output). So convert against the content you'll go live with: a copy of production's
  database in development, deployed with it, for example.
- **A field's uses inside Matrix** are converted with it.
- **Changes during the review:** if an entry's value changes after you review, Convert refuses and
  asks you to review again.
- **Interrupted runs:** they show **Finish conversion**, which carries on where it stopped.
- **Large fields:** the control panel converts up to 20,000 values at a time. For more, it gives
  you the command to run.
From the command line:

```sh
php craft variflow/convert heroBg --dry-run
php craft variflow/convert heroBg --accept-medium
php craft variflow/convert-undo 12
```

See [Console commands](CLI.md#variflowconvert) for every option.

## Framework maps: Bootstrap 5.3

A framework map sets a CSS framework's own variables from your tokens. With the Bootstrap 5.3 map,
`--bs-body-bg`, `--bs-primary`, the button variables and the rest follow your tokens in every
scheme. You don't edit Bootstrap's CSS.

```php
return [
    'maps' => ['bootstrap-5.3'],
];
```

Then build. The build prints the coverage ("33 of 45 rules applied"); `php craft variflow/build -v`
lists the rules it skipped and the token each one needs.

- **Load order:** put `{{ variflowCss() }}` **after** Bootstrap's stylesheet.
- **Which tokens it reads:** the usual role names, as in the starter and demo files:
  `color.surface.default`, `color.text.default`, `color.text.link`, `color.border.default`,
  `color.action.primary`, `color.feedback.danger`, `radius.control`, and so on.
- **Missing tokens:** a rule whose token you don't have is skipped, and Bootstrap's own value
  stays. The map never fails a build.
- **Dark mode:** set Bootstrap's and Variflow's attributes together on a section:

  ```html
  <section data-vf-scheme="dark" data-bs-theme="dark">…</section>
  ```

Maps never change token values. A map can also be a path to a `.json` map file of your own.

## Related

- [From Figma, Tokens Studio or Sketch](IMPORTING-DESIGN-TOKENS.md)
- [Token files](TOKEN-FILES.md)
- [The Variflow Token field](FIELD.md)
- [Console commands](CLI.md)
