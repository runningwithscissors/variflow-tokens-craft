# The control panel

**Variflow Tokens** in the control panel's nav has these pages: **Tokens**, **Schemes**,
**Assets**, **Builds**, **Settings**, **Health** and **Docs**, with **Import** and **Convert a field** reached
from them. They show one site's live build and how content uses it. They never change token
definitions: the token file in your repository is the only place tokens are defined. Where a page
changes a token (Rename, Deprecate), it hands you a patch to commit. **Assets** saves to a file
of its own beside the token file.

## Who can do what

Variflow's permissions are under **Variflow Tokens** in a user group's (or user's) permissions,
beneath **Access Variflow Tokens**. Admins have them all.

| Permission | Lets you |
|---|---|
| **View tokens, schemes and builds** | See every page: Tokens, a token's page, Schemes, Assets, Builds, Settings and Docs |
| **Run builds and roll back** | Rebuild from file and roll back; rename, deprecate and remap; cancel or retry queued changes; add, replace and remove assets (each save builds); Import; Convert a field |
| **Change settings** | Save the Settings page |

Every action checks its permission on the server, not only by hiding buttons.

Two actions also depend on Craft's `allowAdminChanges`, because they write files or project config
that should come from a deploy. With admin changes off (production, usually):
- **Import** is review-only: you can read and review an import, and download the draft, but not
  save it next to the token file or use it as the token file.
- **Convert a field** is review-only: you can pick a field, review the mappings and run a dry run,
  but not convert, finish or undo. Switching a field's type is a project config change.
- **Assets** is review-only: the page lists every asset, but Add, Replace, Edit, Undo and Remove
  are off. The assets file is content that ships with the token file, so change it in
  development and deploy it.

## Sites

Every page shows one site: its token file, builds, usage and settings. On a multi-site install,
the site crumb at the top of each page (Craft's site menu) switches sites, and every link keeps the
site you chose.

## Tokens

Every token in the live build, 50 to a page:
- **Filters:** tabs by tier (primitive, semantic, component), and filters for type,
  status (active, deprecated, pending) and group.
- **Search:** over names, labels and values.
- **Bookmarkable:** the filters are part of the URL, so a filtered list can be bookmarked or
  shared.

| Column | Shows |
|---|---|
| Preview | A colour square, a length bar, a radius corner, "Aa" in the typeface, a shadow tile, an easing's curve, a duration's bar, or the value. Hover an easing or duration and a dot runs it (not with reduced motion) |
| Label / token | The label editors see, the token name and its tier |
| Value | The value on `:root`; "Varies in N schemes" links to Schemes |
| Alias of | The token this one points at |
| Entry refs | How many places in content use it directly; the line under it counts indirect use |
| Status | Active, Deprecated (with its replacement), or a pending rename or deprecation |

A strip above the list shows the live build, its file hash and counts, and links to Builds. A red
strip appears when the newest build failed. **Import** (with "Run builds and roll back") is in
the page's header.

**Component variants:** when the list includes a group with
[variants](TOKEN-FILES.md#component-variants) (filter by the `component` group, say), a strip
names each group's variants, with how many times content picks each. Click one to see that
group's tokens with the variant's values: "Outline value" marks a token the variant overrides,
"follows Outline" one that changes with it (a derived hover). The default variant shows the
tokens as they are.

## A token's page

Click a token's label:
- **Alias chain:** what it resolves through, and what aliases it.
- **Per scheme:** its value in each scheme on that scheme's surface, with the contrast results of
  every pair it's in. A pair a component's variants change shows each variant's result ("with
  button:outline").
- **Usage:** every entry and field that stores it, filterable by section and field, with
  **Export CSV**. A Matrix entry shows under the entry that holds it ("Home › Hero block ›
  Surface") and links to that entry.
- **Value:** HEX, RGB, OKLCH, the CSS `var()` and the Twig (`{{ variflowValue('…') }}`), each
  with **Copy**.
- **Source:** the file and line that define it.
- **Rename… / Deprecate…:** see [Changing tokens](CHANGING-TOKENS.md).

## Schemes

One card per scheme, each showing the same sample section in that scheme's colours. Each card
shows:
- how many entries use the scheme;
- whether it's the default;
- its contrast result;
- the tokens it overrides.

**Compare** puts every overridden token against every scheme in one table.

## Assets

Logos, marks and other images, added and changed without editing the token file. Each card shows:
- a preview, the file and its alt text;
- where it comes from: **Token file**, **Added here**, or **Replaced here** (a token file's
  asset with another file put in its place on this page);
- each scheme's own file, if any;
- the templates that name it (a `variflowAsset('…')` or `craft.variflow.asset('…')` call, or its
  CSS variable, anywhere under `templates/`);
- **Copy tag** (the Twig call) and **Copy CSS** (`var(--vf-asset-…)`).

**Add asset** opens a form with Craft's own asset picker, so you choose a file from a volume or
upload one there. You can also type a path from `@webroot` (a file in your theme folder) or an
`https://` address.
- **Where the file is stored:** a file in a volume under `@webroot` is saved as its path from
  there (`/uploads/brand/logo.svg`), so it moves with the site between environments and can be
  inlined. A file anywhere else (a remote volume, a CDN) is saved as its `https://` URL. A volume
  whose files have no public URLs is refused: a page couldn't link to them.
- **Name:** leave it empty and it's named after the file (`Hero-Bison.jpg` is `hero-bison`).
- **Alt text:** or tick **decorative**.
- **A different file per scheme:** for a reversed logo under Dark, for example.

**Save** checks the file is on the server, then builds at once, so the change is live when the
page comes back. A save that would break the build is put back and the reason shown.

- **Edit:** changes an asset added here. Its name can change too; templates that use the old name
  then output nothing.
- **Replace:** gives a token file's asset another file. Its name stays.
- **Undo replacement:** goes back to the token file's file.
- **Remove:** deletes an asset added here, after warning you which templates name it. A token
  file's asset can only be removed in the file.

What this page saves goes in the **assets file**, beside the token file: `site.tokens.json` gets
`site.assets.json`. The token file itself is never written. Commit the assets file with the token
file; see [The assets file](TOKEN-FILES.md#the-assets-file). Changing assets needs **Run builds
and roll back**, and admin changes on.

## Builds

- **Rebuild from file:** runs the same build as `php craft variflow/build`.
- **A failed build:** a banner leads with what it means ("Build #48 was not published. Build #47
  is still live."), then the cause and the fix. Removed tokens that content still uses are listed
  with their use counts, and **Remap usage…** offers a way out. **Copy CLI output** copies what
  the console would print.
- **Diff:** the newest build against the one before it: removed, changed (colours and sizes drawn
  before and after), renamed, deprecated, added, and scheme changes, each with how much content
  it touches.
- **History:** every build, each with its report and diff. A recent build that still has its
  files offers **Roll back to #N**, which asks you to confirm first.
- **Component variants:** a build's page lists each component's variants.
- **Motion presets:** when the token file has [motion presets](TOKEN-FILES.md#motion-presets), a
  build's page shows each on a sample card that plays when you hover or focus it, with the
  attribute that applies it, what it does in words ("Fade · rise 16px · 400ms"), its easing's
  curve and any warnings (an entrance over 1s, a move over 64px, a slow spring). **Preview reduced
  motion** shows what visitors who ask for reduced motion get under the file's `reducedMotion`;
  the panel also names the stagger and the motion stylesheet.
- **Queued changes:** renames and deprecations waiting for the token file or a build, with Cancel
  and Retry.

## Import and Convert a field

- **Import** turns a stylesheet's custom properties, or a Figma or Tokens Studio export, into a
  draft token file: pick, review, save or download. It's linked from Tokens, from Settings, and
  from the empty Tokens page of a site with no token file.
- **Convert a field** moves an existing Plain Text, Dropdown, Radio Buttons or Color field onto
  tokens: pick, review, convert. It's linked from Settings.

Both are in [Retrofitting a site](RETROFITTING.md) and
[From Figma, Tokens Studio or Sketch](IMPORTING-DESIGN-TOKENS.md).

## Settings

- **Read-only:** what `config/variflow.php` sets: the token file, base file, prefix, output
  folder, output URL, Tailwind theme file and framework maps. They come from the config file only, because they differ
  between local, staging and production while the database travels between them. Each has a
  **Copy** button for its config line (`'tokensFile' => '…',`).
- **Editable per site:**

| Setting | Config key | Default |
|---|---|---|
| Automatic builds | `autoBuild` | On with `devMode`, off otherwise |
| Contrast checks | `contrastStrict` | Warnings |
| Builds to keep | `keepBuilds` | 5 |

  A value set in `config/variflow.php` always wins: its field is disabled, shows the value that
  applies, and says "Set in config/variflow.php". These settings are stored per site in the
  database, not in project config, so they don't travel with it and `allowAdminChanges` doesn't
  lock them.

- **System:** versions and the site.

## Health

The checks `php craft variflow/doctor` runs ([CLI](CLI.md#variflowdoctor)), one line each:
`ok`, `warning` or `problem`, with what to fix, and a summary such as "0 problems, 3 warnings".
Anyone who can view tokens can see it.
- **Which user:** the page says which user the checks ran as. That's the web server's user, which
  **Rebuild from file** and automatic builds also use. `php craft` runs as whoever runs it, so a
  folder can be writable for one and not the other.
- **CSS URL:** checked after the page loads, by requesting the live CSS from the site itself, and
  given up after a few seconds. Some hosts block a site from requesting itself; then the line says
  "couldn't check from here", which isn't a failure. Open the URL in a browser, or run
  `variflow/doctor`.

Until there's a token file, the Tokens page shows the same check under the `variflow/init` command.

## Docs

This guide, inside the control panel.

## Related

- [Changing tokens](CHANGING-TOKENS.md)
- [Deploying](DEPLOYING.md)
