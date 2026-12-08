# The Variflow Token field

A Variflow Token field lets an editor pick a **scheme** (a whole section's look), a single
**token** (a background colour, a spacing step, …) or a component's **variant** (a button's
Outline look). The entry stores only a reference, such as `scheme:dark`, `color.surface.inverse`
or `button:outline`, never a value. Templates output CSS that points at the live build, so the
next build restyles every entry without anyone re-saving it.

## Setting up a field

Create a field of type **Variflow Token** in **Settings › Fields**, and add it to an entry type's
field layout: a section's entry type, or the entry type of a Matrix field.

| Setting | What it does |
|---|---|
| Editors pick | **A scheme** (recommended): Light, Dark, …, and every colour in the section follows. **A token**: one token. **A component variant**: one of a component's variants, such as Primary, Outline or Ghost ([below](#variant-mode)). **Motion** (1.5.0): an entrance or an interaction from the token file's motion presets ([below](#motion-mode)). |
| Schemes | Scheme mode: which schemes editors may pick. None (or all) ticked means "all", including schemes added to the token file later. |
| Tiers, Types, Groups | Token mode: combined, a token must match all three. Groups are name prefixes, one per line: `color.surface`, `space`, `radius`. Leave one empty for "any". |
| Exactly these tokens | Token mode: one token per line. When set, it overrides tiers, types and groups. |
| Component | Variant mode: the component group whose variants editors choose between (`component.button`). |
| Presets | Motion mode: entrances, interactions, or both. |
| Choices | A preview of exactly what editors will be offered, updated as you change the settings above. |
| Default | Output when nothing is chosen, and when a saved value is no longer in the live build. The list offers the current choices. |
| Display | Cards, swatches or a dropdown. Inside Matrix the picker is compact. |
| Hide deprecated choices | On (recommended): deprecated tokens aren't offered for new choices. Entries that already use one keep rendering it, and editors are nudged to the replacement. |
| Template output | A reminder of the Twig this field outputs. |

The choices come from the **live build**. Until there's one, the field shows a notice and keeps any
value it already has.

**Field settings are project config.** Like every Craft field setting, they're saved to project
config and travel with it, so set fields up in development and deploy the project config. A rename
or remap never rewrites them: see
[Field settings that name a token](CHANGING-TOKENS.md#field-settings-that-name-a-token).

**Good starting points:**
- **A section's look:** scheme mode, all schemes, default Light.
- **A section background:** token mode, type color, groups `color.surface`, tier Semantic.
- **Spacing:** token mode, groups `space`, display Swatches.
- **A button's style:** variant mode, component `component.button`, default Primary.

## Variant mode

When the token file gives a component [variants](TOKEN-FILES.md#component-variants), a variant
field lets editors choose the component's look by name: Primary, Outline or Ghost for a button,
Raised or Flat for a card. Pick the **Component** in the field's settings, and a **Default**
(usually the group's default variant).

- **Editors see** a card per variant: the component drawn in that variant's colours on the page
  surface, with its label and description. Matrix uses the compact row; the dropdown display
  works too. Swatches don't apply.
- **It stores** the variant's reference, `button:outline`, and the field outputs that value for
  the `data-vf-variant` attribute ([Component variants](TEMPLATES.md#component-variants)).
  `.label` outputs the label, `.handle` the name.
- **Validation:** a new value must be a variant of the field's component in the live build.
- **The build guard** covers variants as it does tokens: a token file that removes a variant
  entries still use is refused, and the failed build's **Remap** offers the component's other
  variants. Renaming a variant is the same as removing it: remap, or keep the old name until
  entries move.

## Motion mode

When the token file has [motion presets](TOKEN-FILES.md#motion-presets) (1.5.0), a Motion field
lets editors choose how a section arrives, or how a card answers the pointer, by name: Fade, Rise
or Pop; Lift on hover. Pick which **Presets** it offers (entrances, interactions, or both) and a
**Default** if you want one.

- **Editors see** a card per preset with a small sample card on it. The sample rests in its end
  state; hover or focus the card and it plays the preset (an entrance from its start, an
  interaction to its hover state). With reduced motion on the editor's system, the cards don't
  animate. Matrix uses the compact row; the dropdown display works too. Swatches don't apply.
- **It stores** the preset's reference, `motion:rise`, and the field outputs `rise` for the
  `data-vf-enter` or `data-vf-interact` attribute ([Motion](TEMPLATES.md#motion)). `.attribute` outputs
  the whole attribute, `.kind` says which kind it is.
- **Validation:** a new value must be one of the field's presets in the live build.
- **The build guard** covers presets as it does variants: a token file that removes a preset
  entries still use is refused, and the failed build's **Remap** offers the other presets of the
  same kind.
- The page needs `{{ variflowMotionCss() }}` for the attributes to do anything.

## What editors see

Editors pick from previews of the live values, never token names:
- **Schemes:** cards drawn in each scheme's own colours.
- **Variants:** cards with the component drawn in each variant's colours.
- **Colours:** swatches; translucent ones sit on a checkerboard.
- **Long colour lists** (13 or more): the swatches are grouped the way the token file is.
  With choices from `color`, editors see **Action**, **Surface**, **Text**, … (the group's
  `label` when the file gives one), each a heading that opens and closes. Colour ramps
  (`color.bark.50` … `color.bark.950`) gather in a **Palette** group, one compact strip per hue in
  step order; Palette starts closed, unless the value is in it. The current value and the default
  are pinned on top ("Current: Primary"), so a choice in a closed group is never out of sight.
  From 25 choices there's a **Filter** box: it matches labels and token names, and opens the
  groups that match. The swatches are still one radio group: arrow keys move across every swatch
  that's showing, whatever its group.
- **Sizes:** spacing steps drawn at their size, and radii as corners.
- **Typography:** "Aa" in the token's font.

Inside Matrix, and in Craft's inline editing, the picker is a compact row of small swatches, or a
segmented row for sizes.

Tokens the file marks [hidden](TOKEN-FILES.md#hiding-tokens-from-editors) are never offered. An
entry that already uses one keeps it: the picker shows it as the current value, and it saves
unchanged.

| State | Shown as |
|---|---|
| Default (nothing chosen) | A dashed ring on the default, and "Using the default: Light." |
| Selected | A solid ring, a check on scheme cards, and a bold label |
| A retiring choice in use | A dashed amber ring and "!", "'Forest' is being retired…", and **Switch to …** when the replacement is available |
| The saved choice was removed | The default with a dashed red ring and "?", "The saved look was removed. Showing Light until you pick one.", and **Choose a look** |
| Read-only | Dimmed and locked: "Locked. Ask your site admin to change this." |

**Use the default (…)** goes back to the default (or **Clear**, when there's none). The pickers
work from the keyboard: arrow keys move, and Space or Enter picks. Without JavaScript they fall
back to plain radio buttons or a dropdown.

## Saving

- A new value must be one of the field's current choices (so never a hidden token). Otherwise
  the entry doesn't save, with "That choice isn't available for this field."
- A value that hasn't changed always saves, even if its token has since been deprecated or removed,
  so editors can always save the rest of the entry.
- **Drafts:** Craft saves drafts without validating fields, so the check runs when a draft is
  applied: a draft that holds a value that isn't a current choice can't be applied until an
  editor picks again.

## Matrix

Variflow Token fields work in a Matrix field's entry types, at any depth. Each nested entry is
tracked in the usage index as its own entry, with the top-level entry that holds it, so renames,
conversions and the Usage list on a token's page all see them. The token's page shows a Matrix
entry under the entry that holds it ("Home › Hero block › Surface") and links to that entry.

## Multi-site

The field's choices come from the live build of the site being edited, and each site's value is
indexed against that site. Translate the field (its **Translation method**) when sites need
different values.

## The usage index

Every saved reference is recorded, per element, site and field. That's how:
- a build knows not to remove a token content still uses;
- the Tokens page counts uses;
- a token's page lists exactly where it's used.

The index follows Craft's element events: saving, deleting and restoring an entry, on each site.
Only canonical content counts. Drafts and revisions add nothing to the index; applying a draft
saves the canonical entry, which updates it. To rebuild the index from the stored data, for
example after a database restore, or a bulk import that ran with element events off:

```sh
php craft variflow/usage-rebuild [--site=all] [--dry-run] [--queue]
```

`--queue` runs it as a queue job, for big sites.

## Empty values

An empty field stores nothing, which means "use the field's default". `{% if entry.sectionLook is
empty %}` is true when nothing is chosen, even though `{{ entry.sectionLook }}` still outputs the
default. To test what's output, compare the handle:

```twig
{% if entry.sectionLook.handle == 'dark' %} … {% endif %}
```

## Related

- [Twig and GraphQL](TEMPLATES.md): every property and option.
- [Retrofitting a site](RETROFITTING.md): converting an existing field to a Variflow Token field.
- [Changing tokens](CHANGING-TOKENS.md)
