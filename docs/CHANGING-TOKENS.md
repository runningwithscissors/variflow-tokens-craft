# Changing tokens

Entries store token names. Change a name in the token file and every entry that stores it would
break, so Variflow changes names in two steps: first the token file, then (if you want) the stored
data. At no point does content point at a name the live build can't resolve.

The control panel never writes your token file. **Rename** and **Deprecate** record what you asked
for and give you the exact patch to commit. The change happens when a build from the updated file
goes live.

Rename, Deprecate and Remap need the **Run builds and roll back** permission.

## Renaming a token

Open the token (**Variflow Tokens**, click its label) and choose **Rename…**. The page shows:
- **Impact:** stored references, entries, fields and sections, and the tokens that alias this
  one. Below it, the fields whose settings name the token: see
  [Field settings that name a token](#field-settings-that-name-a-token).
- **The new name:** checked when you click **Preview** (valid, not taken, no clash with another
  token's CSS name).
- **Stored entry data:** what happens to content (below).
- **The patch:** "Commit this to <file>", the diff, and **Copy patch**.

The patch moves the token to its new name, keeps the old name under
`$extensions.variflow.renames`, and updates every reference to it in the file. Commit it, then
build.

| Stored data | What happens |
|---|---|
| **Alias only** (the default) | Entries keep the old name, which resolves to the new token. Nothing in your content changes. |
| **Also rewrite stored entry data, after the next build** | Queued. Once a build with the new name is live, entries are rewritten to the new name. |

## Deprecating a token

**Deprecate…** adds `$deprecated` (with the replacement, if you pick one) to the token.
- **Editors** stop being offered the token. Entries that already use it keep rendering it, and
  editors see it marked as being retired, with **Switch to …** when there's a replacement.
- **Also swap stored values to the replacement:** changes those entries straight away, because
  the replacement already exists.

## Pending and queued changes

Every change shows on the token's page (with **Copy patch** and **Cancel**) and under
**Builds › Queued changes** until it settles. The Tokens page marks the token **Pending**.

| Status | Means |
|---|---|
| Pending | Waiting for the token file to contain the change |
| Queued | A rename whose stored data is rewritten once the new name is live |
| Done | Settled |
| Cancelled | Stopped before it ran |
| Failed | The rewrite hit an error; the note says why, and **Retry** runs it again |

A token can have one open change at a time. Cancel a pending or queued one from its page or from
Builds.

## Field settings that name a token

A Variflow Token field can list its tokens by name (**Exactly these tokens**) and name a
**Default**. In Craft those settings live in project config, so Variflow never rewrites them: a
change made on production would be overwritten by the next project config deploy, or refused
when admin changes are off.

- **They keep working.** A renamed token still resolves through `renames`, so a field that lists
  the old name keeps offering it, and a default that names it still outputs it.
- **You're told which.** The Rename and Deprecate page lists the fields whose settings name the
  token, and a finished change's note adds "Field settings that still name color.action.secondary:
  Field "Accent"." Update them in each field's settings, in development, and deploy the project
  config.
- **Filters that leave the token out.** A field with no explicit list that filters by tier, type
  or group can stop offering the token: the old name passed the filter and the new one doesn't.
  The page warns, e.g. "Field "Accent" filters by group color.brand; color.action.accent is
  outside it.", so you can widen the filter.

## When rewrites run

After every publish (a build or a rollback), Variflow checks the site's open changes against the
new live build, and runs a queued rewrite once the new name is live:
- **Console builds** (`php craft variflow/build`, as a deploy runs it) settle changes at once, so
  a deploy needs no queue runner.
- **Control panel builds** push a queue job, which Craft's queue runs on the next control panel
  request (or your queue worker, if you run one).
- **Where it looks:** stored values exactly equal to the old name, in Variflow Token fields,
  Matrix nested entries included. Nothing else in an entry is touched.
- **Through the element API:** each value is written by saving the element, so Craft's events,
  search indexes and caches see the change.
- **Safe to repeat:** every write checks the value is still the old name, so an interrupted
  rewrite can simply run again.
- **Revisions:** each changed entry gets a revision ("Variflow Tokens: token references
  rewritten."), of the top-level entry for a Matrix entry, where its section keeps revisions. The
  Rename page names sections that don't, before you queue anything.
- **Failures:** a rewrite that fails never fails the build, because the build is already
  published.

On the command line, `php craft variflow/rewrite-run` does the same and says what's still
waiting.

## Undo

Craft's entry revisions hold everything a rewrite changes, so to undo a rename's rewrite, a swap or
a remap, restore the entries' revisions as usual, or make the opposite change.

## Remapping removed tokens

If a new token file removes tokens that content still uses, the build fails and says so. Click
**Remap usage…** on the failure banner:
1. Pick a replacement for each removed token: one that's in both the live build and the new
   file.
2. **Apply.** Stored values move to the replacements now, while the old build is still live.
3. Rebuild: the page ticks the box to rebuild once the values have moved. The removal now
   passes.

A field whose settings name the removed token (its explicit list or default) isn't changed: update
it yourself (see [Field settings that name a token](#field-settings-that-name-a-token)).

**A name neither build has.** Content can store a name the live build doesn't have as a token
either: a reference that was already broken, or an old name the live build only resolves through
a rename. Its type is unknown, so the replacement can be any token that's in both builds, and
isn't deprecated in the new file. The list starts with the tokens nearest the old name
(`color.brand.*`, then `color.*`), then the rest grouped by type. The page notes "Neither build
has this token, so its type is unknown: check the replacement suits where it's used", and there's
no colour difference to show.

Remap is how a stuck deploy gets unstuck, and it works whether or not admin changes are on.

## Related

- [Token files](TOKEN-FILES.md)
- [Deploying](DEPLOYING.md)
- [Console commands](CLI.md)
