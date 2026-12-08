# Deploying

Variflow works in **file mode**: the token file is in your repository, and each environment builds
its own CSS from it. Builds are fast (a 300-token file takes about a tenth of a second on a modern
server) and safe: a build with errors never replaces the live CSS.

## In a deploy script

After your code is in place, and after Craft's own deploy steps:

```sh
php craft up                                   # migrations and project config, Variflow's included
php craft variflow/verify --site=all || exit 1 # stop the deploy if the token file has errors
php craft variflow/build --site=all
```

- **`variflow/verify`** checks the file and compares it with the live build. It writes nothing,
  and exits non-zero on errors.
- **`variflow/build`** publishes. When the output is the same as the live build it publishes
  nothing ("Unchanged"), so running it on every deploy is free. If the live build's files have
  gone missing from the output folder, it writes them again.
- **Queued rename rewrites** run by themselves when the build goes live, in the same command, so
  a deploy needs no queue runner. `php craft variflow/rewrite-run` does the same on demand.

Without `--site`, the commands work on the primary site. `--site=all` builds every site, each from
its own token file.

## What travels with project config, and what doesn't

| Where it lives | What |
|---|---|
| **Your repository** | The token file (and a base file or assets file), `config/variflow.php` |
| **Project config** | Variflow Token fields and their settings, the plugin's installed state, user group permissions |
| **The database** | Builds and their history, the usage index, queued changes, conversions, and the Settings page's per-site values |
| **The output folder** | The built CSS and manifests, per environment |
| **Your repository, written by builds** | The Tailwind theme, when `tailwindFile` is set ([Tailwind CSS](TEMPLATES.md#tailwind-css)) |

So:
- **Field changes** (new Variflow fields, a converted field's new type) are made in development
  and deployed as project config, like any field change. With `allowAdminChanges` off, field
  conversion and import are review-only.
- **Each environment builds its own CSS** from the committed token file, and keeps its own build
  history.

## Where the CSS goes

Builds are written to `web/variflow-tokens/<site handle>/` (`@webroot/variflow-tokens`) as
`tokens.<hash>.css`, alongside a manifest (`.json`, which the control panel and pickers read) and
the source it was built from.

- **Don't commit it.** Each environment builds its own. Add the folder to `.gitignore`. If your
  deploy replaces the web root, either keep that folder between deploys (a shared or persistent
  folder) or run `variflow/build` after it: the build writes the live files back.
- **Elsewhere:** set `outputDir` in `config/variflow.php` and, if it's served from another URL,
  `outputUrl`. The default URL is `@web/variflow-tokens`, where `@web` is the web root on each
  site's own domain. A Craft install served from a subfolder sets `outputUrl` in full.
- **Several servers:** builds use Craft's mutex, so two builds of one site never run at once. On a
  load-balanced site, put the output folder on shared storage (or build on each server), and give
  Craft a database or Redis mutex so the lock is shared.

## Automatic builds

With `autoBuild` on, the first control panel request after the token file changes runs a build
for each site whose file changed, and shows the result as a notice.
- **With `devMode` on:** on by default.
- **Otherwise:** off by default.

Production should build from the deploy script, so a broken file is caught there, not by the
first editor who logs in.

```php
return [
    'autoBuild' => false,
];
```

## Environments

Paths, the prefix and the output folder come from `config/variflow.php` only, never the database,
because the database travels between local, staging and production while paths differ. Any value
may be an environment variable or start with an alias, so set them per environment the way you set
Craft's own:

```php
return [
    'tokensFile' => '$VARIFLOW_TOKENS_FILE',
    'outputUrl' => '$VARIFLOW_OUTPUT_URL',
    'autoBuild' => '$VARIFLOW_AUTO_BUILD',
];
```

Craft's multi-environment config works too: return `'*'`, `'dev'` and `'production'` keys from
`config/variflow.php`.

The settings on the Settings page (automatic builds, contrast checks, builds to keep) are stored
per site in the database. A value in `config/variflow.php` always wins over them.

## Rolling back

```sh
php craft variflow/rollback --list
php craft variflow/rollback previous
```

Or **Builds › Roll back to #N** in the control panel.
- **What it does:** republishes an earlier build's files without recompiling, so it works even
  when the current token file is broken.
- **How far back:** the live build and the five before it keep their files (`keepBuilds`). Older
  builds stay in the history without files.
- **Afterwards:** roll forward by building again, once the file is fixed.

## Checking an environment

```sh
php craft variflow/doctor
```

It checks:
- PHP and its extensions, Craft's version, and the plugin's version and database;
- the token file and `config/variflow.php`;
- the output folder, and that the live CSS answers over HTTP;
- the live build and its files, and auto-build;
- the usage index.

## Related

- [Console commands](CLI.md)
- [Changing tokens](CHANGING-TOKENS.md)
- [Troubleshooting](TROUBLESHOOTING.md)
