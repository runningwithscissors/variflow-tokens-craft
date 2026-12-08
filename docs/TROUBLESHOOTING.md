# Troubleshooting

## Start with variflow/doctor

```sh
php craft variflow/doctor
```

It checks the whole set-up and prints one line per check:
- **`ok`:** fine.
- **`warn`:** works, but worth a look.
- **`FAIL`:** needs fixing.

Every line that isn't `ok` comes with what to do (→). Include the output whenever you ask for
help. Add `--site=<handle>` to check another site.

No terminal? **Variflow Tokens › Health** in the control panel shows the same checks
([Health](CONTROL-PANEL.md#health)).

## The section doesn't change colour

1. **Check the stylesheet loads.** View the page source: the `<head>` should have
   `<link rel="stylesheet" href="…/tokens.<hash>.css">` from `{{ variflowCss() }}`, and it should
   open in the browser.
   - **No link:** there's no live build yet for this site. Run `php craft variflow/build`.
   - **The link returns 404:** the build's files are missing from the output folder. Run
     `variflow/build` to write them again, or check that `outputUrl` matches `outputDir` in
     `config/variflow.php`.
2. **Check the attribute is there.** The element should have `data-vf-scheme="dark"`: put
   `{{ entry.sectionLook }}` inside the opening tag.
3. **Check your CSS uses the tokens.** A scheme only changes token values, so your CSS has to use
   the tokens (`background: var(--vf-color-surface-default)`). Your own rules win over Variflow's
   layers.

Craft's log (`storage/logs/web-*.log`, category `variflow`) says why a function or field output
nothing.

## My CSS didn't change after a deploy

- **Did the build run?** `variflow/build` prints "Published build #…", or "Unchanged" when the
  output is the same as the live build.
- **Did it build the right site?** Without `--site`, it builds the primary site. Use
  `--site=all`.
- **A cached page?** The CSS file name changes with every build, so a cached page (Craft's
  `{% cache %}`, static caching, a CDN) keeps the old link until its cache clears.
- **Did the build fail?** It says so, and the previous build stays live. The **Builds** page
  explains the error.

## A build failed with `removed_in_use`

The new token file removes tokens that content still uses. The error lists each token and how many
places use it. Either:
- **Rename it properly** (the old name keeps resolving): use **Rename…** on the token's page in
  the old build, and commit the patch.
- **Remap it:** **Builds › Remap usage…** moves content onto replacements, then rebuild.
- **Add it to `renames`:** put the old name under `$extensions.variflow.renames`, pointing at its
  replacement.

See [Changing tokens](CHANGING-TOKENS.md).

## A build failed with another error

`php craft variflow/verify` lists every error with the file and line, for example a missing
reference or a reference loop. Fix the file and build again. Until then the previous build stays
live.

## The picker shows plain radio buttons

The field's editor components didn't load. They're in the plugin's `resources/build/` folder: if
it's missing, reinstall the plugin with Composer. If it's there, clear Craft's caches
(**Utilities › Caches**, including the control panel resources) and hard-reload the control panel
(⌘⇧R / Ctrl+F5). The plain controls still save correctly.

## The field says "Tokens aren't built yet, so there's nothing to choose from"

There's no live build for the site being edited. Run `php craft variflow/build --site=<handle>`,
or **Rebuild from file** on the Builds page. Any value an entry already has is kept meanwhile.

## Editors see "The saved look was removed" or "Saved choice not found"

The entry stores a token or scheme that the live build no longer has. It renders the field's
default until an editor picks again. To fix many entries at once, remap the removed token
(**Builds › Remap usage…**) or add it to `renames`. After a conversion with the escape hatch on,
the raw values kept are shown this way too.

## An entry won't save: "That choice isn't available for this field"

A new value must be one of the field's current choices in the live build. If the field's filters
changed, or the token was removed, pick another value. An unchanged value always saves. The same
check runs when a draft is applied.

## The plugin's files and database are different versions

Doctor says "files x, installed y" under **Plugin version**: the plugin was updated but its
migrations haven't run. Run `php craft up`, or apply the update from **Utilities › Updates**.

## Variflow Tokens isn't in the nav, or a button is missing

- **Access:** the nav item needs **Access Variflow Tokens** and **View tokens, schemes and
  builds**.
- **Rebuild, Roll back, Rename, Deprecate, Remap, Import and Convert** need **Run builds and roll
  back**.
- **Saving Settings** needs **Change settings**.

See [Who can do what](CONTROL-PANEL.md#who-can-do-what).

## Convert, or saving an import, says admin changes are off

With `allowAdminChanges` off, field conversion and import are review-only: converting changes a
field's type in project config, and import writes files that should come from your repository.
Run them in development, then commit the token file and deploy the project config. Reviews, dry
runs and **Download** still work.

## A field still lists a renamed token

Variflow never rewrites field settings, because they live in project config. The old name keeps
working through `renames`; update the field's **Exactly these tokens** list or **Default** in
development, and deploy the project config. See
[Field settings that name a token](CHANGING-TOKENS.md#field-settings-that-name-a-token).

## "Couldn't write the build files"

The output folder (`web/variflow-tokens/<site>` by default) isn't writable by the user PHP runs
as. The message names that user. Make the folder writable by both the web server and the user
that runs `php craft`.

## A build says a token is in use, but I can't find it

Look at the token's page: the **Usage** list names every entry and field that uses it, with
Matrix entries under the entry that holds them. Only canonical content counts, so a draft that
uses a token doesn't hold it; an entry in the trash doesn't either. Filter the list by section and
field, or **Export CSV**.

## The usage counts look wrong

Content written without Craft's element events (a database restore, a bulk import that ran with
events off, SQL) doesn't reach the usage index. Rebuild it:

```sh
php craft variflow/usage-rebuild --site=all
```

Add `--queue` to run it as a queue job on a big site. Doctor warns when the index is empty but
content holds Variflow values.

## Related

- [Getting started](GETTING-STARTED.md)
- [Deploying](DEPLOYING.md)
- [Console commands](CLI.md)
