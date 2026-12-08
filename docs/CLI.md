# Console commands

Every command runs through Craft's console, from the project root:

```sh
php craft variflow/<command> [options]
```

On a local stack, run it where the site's PHP runs: `ddev craft …` (DDEV), `lando php craft …`
(Lando), or inside the PHP container. `php craft help variflow/<command>` lists a command's
options, and `php craft help variflow` lists the commands.

Commands that work on one site take `--site=<handle|id>` (default: the primary site). `build`,
`verify`, `usage-rebuild` and `rewrite-run` also take `--site=all`. Paths in options are from the
project root.

The commands have the same output and exit codes as the ExpressionEngine add-on's: 0 ok, 1 errors
in the token file (or a refusal), 2 a configuration or file problem.

## variflow/init

Writes a starter token file and prints the `config/variflow.php` lines for it.

| Option | Does |
|---|---|
| `--demo` | Write the Fernhaven Outfitters demo set (five schemes, derived colours, contrast pairs) instead of the starter |
| `--path=<file>` | Where to write it (default: `tokensFile`, or `config/tokens/site.tokens.json`) |
| `--force` | Overwrite an existing file |

**Exit codes:** 0 written, 1 the file exists or can't be written.

## variflow/verify

Checks the token file and compares it with the live build. Writes nothing.

| Option | Does |
|---|---|
| `--file=<path>` | Check this file instead, for example a draft from `variflow/import-tokens`, against the site's content. The token file isn't changed |
| `--json` | Print the result as JSON |
| `-v` | List each framework map rule that was skipped |

**Exit codes:** 0 no errors, 1 errors, 2 a config or file problem.

## variflow/build

Checks, compiles and publishes. A build with errors publishes nothing and leaves the live build in
place. Once a build is live, queued renames and deprecations settle in the same command.

| Option | Does |
|---|---|
| `--force` | Publish even when the output matches the live build |
| `--dry-run` | Check only, as `variflow/verify`: validate and diff, write nothing |
| `--json` | Print the result as JSON |
| `-v` | List each framework map rule that was skipped |

**Exit codes:** 0 published or unchanged, 1 errors, 2 a config, file or lock problem.

## variflow/rollback

Republishes an earlier build's files, without recompiling.

```sh
php craft variflow/rollback previous
php craft variflow/rollback 41
php craft variflow/rollback --list
```

| Option | Does |
|---|---|
| `<build id\|previous>` | The build to put back; `previous` is the newest earlier build that still has its files |
| `--to=<build id\|previous>` | The same, as an option |
| `--list` | Show the build history instead (`--json` for JSON) |

**Exit codes:** 0 rolled back (or listed), 2 refused.

## variflow/usage-rebuild

Rebuilds the usage index from stored field values (entries, Matrix nested entries, and any other
element with a Variflow Token field), reports the count per field, and lists references the live
build no longer has.

| Option | Does |
|---|---|
| `--dry-run` | Count without writing |
| `--queue` | Push a queue job per site instead of rebuilding now, for big sites |

**Exit codes:** 0 done, 2 a problem.

## variflow/rewrite-run

Settles pending renames and deprecations, and runs every queued rename rewrite the live build
allows: what a publish does, for deploy scripts and recovery. It lists what's still waiting, and
why.

| Option | Does |
|---|---|
| `--dry-run` | Say what would run, without changing anything |

**Exit codes:** 0 done, 2 a problem.

## variflow/import

Writes a draft token file from a stylesheet's custom properties. It never writes your live token
file.

```sh
php craft variflow/import web/css/main.css
```

| Option | Does |
|---|---|
| `--out=<path>` | Where to write the draft (default: next to the token file, as `<name>.import.json`) |
| `--force` | Overwrite an existing draft |
| `--json` | Print the draft instead of writing it |

With admin changes off (`allowAdminChanges`), it prints the review and writes nothing; `--json`
still prints the draft.

**Exit codes:** 0 written, 1 unreadable or empty CSS, 2 a config problem, a draft that already
exists, or admin changes off.

## variflow/import-tokens

Writes a draft token file from a Figma, Tokens Studio or DTCG resolver export. Each mode becomes
a scheme, holding only what differs from the default mode. It never replaces your live token file.
See [From Figma, Tokens Studio or Sketch](IMPORTING-DESIGN-TOKENS.md).

```sh
php craft variflow/import-tokens figma-export --default=Light
php craft variflow/import-tokens tokens.json --schemes-from=Mode --default=Light --use=Density:Compact
php craft variflow/import-tokens Day.tokens.json Night.tokens.json --mode=Day.tokens.json:Light,Night.tokens.json:Dark --default=Light
```

Give it the exported files, a folder (read recursively), or both.

| Option | Does |
|---|---|
| `--default=<mode>` | The mode that becomes the base and the default scheme. Needed unless a resolver document names a default |
| `--schemes-from=<group>` | The mode group whose modes become schemes: a Tokens Studio theme group, a Figma collection (its folder), a resolver modifier. Needed when there's more than one |
| `--use=<group>:<mode>,…` | The mode another group uses (default: its first). Several, separated by commas |
| `--mode=<file>:<mode>,…` | A DTCG file's mode, or `<file>:<group>/<mode>` to put it in a group too. Default: Figma's `com.figma.modeName`, else the file name. Several, separated by commas |
| `--extras=<file>` | A Variflow [extras file](IMPORTING-DESIGN-TOKENS.md#the-extras-file): layout presets, component variants, scheme labels and descriptions, group descriptions, flags such as `hidden`, and contrast pairs, merged in before the review. Its contrast pairs replace inferred ones |
| `--no-labels` | Don't write inferred editor labels |
| `--no-tiers` | Don't write inferred tiers |
| `--no-pairs` | Don't write inferred contrast pairs |
| `--no-derive` | Don't turn hover and pressed shades into derive rules |
| `--out=<path>` | Where to write the draft (default: next to the token file, as `<name>.import.json`) |
| `--use-as-token-file` | On a site with no token file: once the draft is written, rename it to the token file. On its own (no export named), use the draft already saved (`--out`, or the default). Refused, with nothing written, when the site has a token file |
| `--force` | Overwrite an existing draft |
| `--json` | Print the review and the draft as JSON instead of writing. The review's `inference` has every proposal with its reason, and what wasn't inferred |

`--use` and `--mode` take several values separated by commas, rather than repeated options,
because Craft's console keeps only the last of a repeated option.

Names of groups and modes match without regard to case. The review ends with what was inferred
(see [What's inferred](IMPORTING-DESIGN-TOKENS.md#whats-inferred)): counts per kind, the derive
rules, the pairs that fail, and the edge cases left as they are. With `--extras`, it then lists what
the extras file added (`+`) and what it left out (`!`, with why), and the extras file's contrast
pairs with any that fail; `--json` has them as `extras`. An extras file that isn't one exits 1, with
the reason. When it can't decide (several mode groups, or no default), it lists the choices and
writes nothing. With admin changes off it prints the review only, and `--use-as-token-file` is
refused.

**Exit codes:** 0 written, 1 unreadable or empty export, 2 a choice to make, a config problem, a
draft that already exists, or admin changes off.

## variflow/convert

Converts a Plain Text, Dropdown, Radio Buttons or Color field, by its handle, to a Variflow Token
field, mapping each stored value onto a token.

```sh
php craft variflow/convert heroBg --dry-run
php craft variflow/convert heroBg --accept-medium
php craft variflow/convert cardSwatch --settings=settings.json --map=map.json
```

| Option | Does |
|---|---|
| `--settings=<json file>` | The field's Variflow settings: `{"variflow_mode": "token", "variflow_types": ["color"], "variflow_groups": ["color.surface"], "variflow_default": "color.surface.default"}`. Default: the same suggestion as the control panel |
| `--map=<json file>` | Decide values yourself: `{"#FBFAF7": "color.surface.default", "#ff0000": "", "var(--x)": "keep"}`, giving a token name, `""` for the field default, or `"keep"` (with `--keep-raw`) |
| `--accept-medium` | Map medium-confidence values to their nearest token. Without it, the command stops and lists them |
| `--keep-raw` | Outliers keep their raw values instead of becoming the field default |
| `--dry-run` | Show what would change; write nothing |
| `--json` | Print the review and result as JSON |
| `--resume=<id>` | Finish an interrupted conversion |
| `--list` | Past conversions |

Exact and High matches map on their own. Converting switches the field's type in project config,
so with admin changes off it's refused (after the review); `--dry-run` always works.

**Exit codes:** 0 done or dry run; 1 refused (not convertible, unchecked medium values, values
changed since the review, an unfinished conversion, admin changes off); 2 a config problem or a
failed run.

## variflow/convert-undo

```sh
php craft variflow/convert-undo <id> [--dry-run]
```

Puts the field's old type, settings and values back. Values an editor has changed since the
conversion are left alone, and counted. It's refused if the field's type has changed again since,
and when admin changes are off.

**Exit codes:** 0 undone or dry run, 1 refused, 2 a problem.

## variflow/doctor

Checks the set-up and says what to fix (the control panel's **Health** page shows the same checks):
- PHP and its extensions;
- Craft's version, the plugin's version and its database tables;
- the token file and `config/variflow.php`;
- the output folder, and the live CSS over HTTP;
- the live build and its files, and auto-build;
- the assets file (readable, valid JSON) and every asset's file under `@webroot`;
- the usage index.

| Option | Does |
|---|---|
| `--no-http` | Don't request the live CSS over HTTP |
| `--json` | Print the results as JSON |

**Exit codes:** 0 everything ok (warnings allowed), 1 a check failed.

## Related

- [Deploying](DEPLOYING.md)
- [Troubleshooting](TROUBLESHOOTING.md)
