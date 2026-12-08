# Developers

For plugin and module developers: what Variflow Tokens offers PHP code in Craft. For templates,
see [Twig and GraphQL](TEMPLATES.md).

Two ways in:
- **The Integration API** (`Plugin::getInstance()->integration`): the same contract, version and
  answers as the ExpressionEngine add-on's, for a plugin that offers tokens, schemes, variants or
  assets in its own editor. See [The Integration API](#the-integration-api).
- **The plugin's services**, for code on your own site: builds, the live build, a field's value.

A plugin that stores token references in its own storage can register a content source, so
usage tracking, the build guard and renames cover it. See
[Writing a content source](#writing-a-content-source).

## The Integration API

```php
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\services\Integration;

$variflow = Plugin::getInstance()?->integration;
if ($variflow === null || Integration::API_VERSION < 5) {
    return; // Variflow Tokens isn't installed, or is older than you need
}
$siteId = Craft::$app->getSites()->getCurrentSite()->id;
if (! $variflow->ready($siteId)) {
    $why = $variflow->reason($siteId);   // "Variflow has no live build for site 1 yet. …"
}
```

- **Stable:** it follows semver, so nothing in it changes incompatibly before 2.0. Check
  `API_VERSION` for what you use: 2 the grid, 3 component variants, 4 hidden tokens, 5 named
  assets, 6 (1.5.0) `schemes()` and pickers that load themselves, 7 (1.5.0) motion presets.
  Craft's first release is at 5.
- **Never throws:** when Variflow can't serve a site (no tables, no live build), every query
  answers empty and `reason()` says why. Problems go to Craft's log, category `variflow`.
- **Plain data:** it takes and returns arrays, strings and the value objects in
  `BisonDigital\Variflow\Platform\Integration` (`FieldOptions`, `PickerConfig`, `SourceCell`,
  `CellKey`) only.
- **The same answers as ExpressionEngine:** both CMSs answer through the same code, so the same
  token file gives the same groups, tokens, variants, grid and assets.

| Method | Returns |
|---|---|
| `ready($siteId)`, `reason($siteId)` | Whether the site can be served; why not |
| `options(array $settings, $siteId)` | `FieldOptions`: what a picker with these settings offers (`mode`, `allowed_schemes`, `tiers`, `types`, `groups`, `explicit`, `default`, `display`, `hide_deprecated`, `component`, and from API 7 `motion_kind` for mode `motion`), validated as a field's are. Check `problems` |
| `picker($options, $value, $inputName, $label = '', $compact = false, $readOnly = false)` | `PickerConfig` for `<vf-picker>` |
| `render(PickerConfig $config)` | The picker's markup, with a no-JavaScript fallback. On a CP request it registers the picker's asset bundle; elsewhere load `assets()`. From API 6 it works in the CP however it's inserted; see [Pickers added after page load](#pickers-added-after-page-load) |
| `assets()` | `['scripts' => [module URLs], 'styles' => []]` |
| `validate($value, $options, $previous = '')` | Null when `$value` may be saved, else a message (a field's save rule) |
| `output($reference, $params, $siteId, $options = null)` | Exactly what a Variflow Token field outputs. `modifier`: `''`, `value`, `class`, `handle`, `name`, `label`, and for a motion preset (API 7) `attribute` and `kind`; `part` for typography |
| `groups($siteId, $type = null)`, `tokens($siteId, $group, $type = null)`, `has($siteId, $path, $type = null)` | The live build's token groups and tokens; whether it has a token, group, `scheme:…`, variant or `motion:…` preset |
| `grid($siteId)` | The grid and layout presets (API 2), or null |
| `variants($siteId, $group = null)` | Component variants (API 3), with their previews |
| `schemes($siteId)` | The live build's schemes (API 6); see below |
| `motion($siteId)` | The live build's motion presets (API 7); see below |
| `namedAssets($siteId)`, `namedAsset($siteId, $name)` | The site's assets (API 5); see below |
| `recordUsage($source, $siteId, $entryId, $cells)`, `forget($source, $itemId)` | Keep a registered content source's usage rows current; see [Writing a content source](#writing-a-content-source) |

**Not in Craft:** EE's `settingsForm()`, which returns ExpressionEngine's shared-form rows. Build
your plugin's settings with Craft's own form macros and pass what they post to `options()`.

### Schemes

From 1.5.0 (`API_VERSION` 6), `schemes($siteId)` lists the live build's schemes, in the order a
scheme picker shows them, with what its cards draw. Use it for a scheme control of your own, or
to label a stored `scheme:…` value:

```php
if (Integration::API_VERSION >= 6) {
    foreach ($variflow->schemes($siteId) as $scheme) {
        $options[] = ['label' => $scheme['label'], 'value' => $scheme['ref']];   // "Dark", "scheme:dark"
    }
}
```

Each scheme has `name` (`dark`), `ref` (`scheme:dark`: store this), `label`, `description` (or
null), `default` (true for the root scheme, when the file names one), `hidden` (kept out of
editors' pickers, as `tokens()`' `hidden`; the token format can't hide a scheme yet, so false
today) and `preview` (`surface`, `text`, `muted`, `action`: the colours a scheme card draws, or
null for a role with no token). `[]` when there are no schemes, or no live build.

### Motion presets

From 1.5.0 (`API_VERSION` 7), a token file can name motion presets
([Motion presets](TOKEN-FILES.md#motion-presets)): entrances (Fade, Rise, Pop) that play once as an
element scrolls into view, and interactions (Lift on hover) for hover, keyboard focus and press.
`motion($siteId)` lists them in the order a motion picker offers them; a picker with
`['mode' => 'motion', 'motion_kind' => 'entrance']` offers the entrances alone:

```php
if (Integration::API_VERSION >= 7) {
    foreach ($variflow->motion($siteId) as $preset) {
        $options[] = ['label' => $preset['label'], 'value' => $preset['ref']];   // "Rise", "motion:rise"
    }
}
```

Each preset has `name` (`rise`, the attribute value), `ref` (`motion:rise`: store this; `output()`
gives `rise`, and `attribute` gives `data-vf-enter="rise"`), `kind` (`entrance` or `interaction`),
`attribute` (`data-vf-enter` or `data-vf-interact`), `label`, `description` (or null), `moves`
(true when it moves or scales: what reduced motion takes away) and `preview` (what a motion card
plays, resolved at the root: `duration`, `delay`, `easing`, an entrance's `from` and an
interaction's `hover` and `press` states). `[]` when there are none, or no live build. The page
needs `{{ variflowMotionCss() }}` for the attributes to do anything.

### Pickers added after page load

From 1.5.0 (`API_VERSION` 6), a picker works wherever its markup lands in the control panel, with
no script of yours: a full page, a `Craft.cp.renderFragment()` or slideout, HTML your controller
returns that you set with `innerHTML`, a Vue `v-html`. Variflow registers a small loader on every
CP page. It loads nothing until a `<vf-picker>` appears that isn't defined yet; then it imports
the picker's bundle once and stops watching. A page that already has the bundle (from `render()`
on a full page) doesn't load it twice.

Before API 6, load `assets()` yourself for markup inserted after the page loads. Markup inside
another component's shadow root is out of the loader's sight: call `window.Variflow?.loadPicker()`
after inserting it (it returns a promise), or load `assets()`. On the front end, load `assets()`
as before. Without JavaScript, the fallback inside `<vf-picker>` still posts the value.

### Assets

`namedAssets($siteId)` lists the logos and other files the token file and Tokens › Assets name,
in build order. Offer them in your own image picker, store `asset:<name>`, and resolve it with
`namedAsset()` when you output, so a file replaced on the Assets page follows on every page that
uses it:

```php
$logo = $variflow->namedAsset($siteId, 'asset:logo');
if ($logo !== null) {
    echo Html::img($logo['url'], ['alt' => (string) $logo['alt']]);
}
```

Each asset has `name`, `label`, `url` (as `:root` has it), `value` (as the file gives it), `alt`
(`""` for decorative, null when none is given), `description`, `cssName` (`--vf-asset-logo`) and
`schemes` (scheme handle → URL, for the schemes that swap the file). An `<img>` can't follow
`data-vf-scheme`; the CSS variable can.

### In templates

The read-only queries are on `craft.variflow` for the current site: `schemes()` (API 6), `motion()` (API 7), `namedAssets()`,
`namedAsset(name)`, `grid()`, `variants(group)`, `groups(type)`, `tokens(group, type)` and
`has(path, type)`. See [Twig and GraphQL](TEMPLATES.md#assets).

## The plugin and its services

```php
use BisonDigital\Variflow\Craft\Plugin;

$plugin = Plugin::getInstance();
$site = $plugin->siteConfigs->current();      // or ->primary(), ->forSite($siteIdOrHandle)
$live = $plugin->builds->live($site);
```

| Call | Returns |
|---|---|
| `$plugin->siteConfigs->forSite(int\|string $site)` | A site's resolved settings (`SiteConfig`): `config/variflow.php`, its `sites` entry, then the Settings page. `->tokensFile`, `->outputDir`, `->prefix`, `->siteId`, `->shortName` (the handle) |
| `$live->build()` | The live build (`BuildRecord`), or null |
| `$live->cssUrl()`, `$live->layoutUrl()` | The live stylesheet's and layout stylesheet's URLs, or null |
| `$live->css()`, `$live->layoutCss()` | Their contents |
| `$live->value($name, $part = null, $raw = false, $scheme = null)` | What `variflowValue()` outputs: `var(--vf-…)`, or the resolved value with `$raw`. Null when there's no such token |
| `$live->manifest()` | The live build's manifest: every token, scheme and variant, as an array |
| `$plugin->builds->build($site, 'cli')` | Run a build (`BuildResult`: `->ok()`, `->messages`, `->report`) |
| `$plugin->builds->verify($site)` | Check without publishing |
| `$plugin->builds->rollback($site, 'previous')` | Republish an earlier build (an ID, or `previous`) |

Nothing here throws on the front end the way templates use it: with no live build, the `live`
methods return null.

## When a build goes live

`Builds::EVENT_AFTER_PUBLISH` fires when a build or a rollback goes live, with the new build as
`$event->build`. Use it to clear a cache that holds token values, warm a CDN, or tell a front end
to fetch the new stylesheet:

```php
use BisonDigital\Variflow\Craft\events\BuildEvent;
use BisonDigital\Variflow\Craft\services\Builds;
use yii\base\Event;

Event::on(Builds::class, Builds::EVENT_AFTER_PUBLISH, function (BuildEvent $event) {
    $build = $event->build;    // ->id, ->siteId, ->fileHash, ->cssFile, ->triggeredBy
    Craft::$app->getElements()->invalidateCachesForElementType(\craft\elements\Entry::class);
});
```

A build that changes nothing ("Unchanged") doesn't publish, so the event doesn't fire. Variflow
settles queued renames from the same event, so a listener of yours runs alongside that.

## A field's value in PHP

A Variflow Token field's value is a `TokenValue`, the same object Twig gets:

```php
$look = $entry->getFieldValue('sectionLook');

(string) $look;                 // 'data-vf-scheme="dark"' (scheme), 'var(--vf-…)' (token), 'button:outline' (variant)
$look->stored;                  // what's saved: 'scheme:dark', or '' when nothing is chosen
$look->getName();               // the reference that applies (stored, or the field default)
$look->getLabel();              // 'Dark'
$look->getHandle();             // 'dark' (scheme and variant fields)
$look->getClass();              // 'vf-scheme-dark' (scheme fields)
$look->getValue();              // the resolved value (token fields); ['part' => 'font-size'] for typography
$look->render(['part' => 'font-size']);
$look->getState();              // 'default', 'selected', 'deprecated' or 'unresolved'
$look->isEmpty();
```

Output is read from the live build of the element's site when you ask for it, so it follows the
next build without re-saving the element.

**Setting a value:** `$entry->setFieldValue('sectionLook', 'scheme:dark')`, then save the element.
Validation applies the field's save rule: a new value must be one of the field's current choices
in the live build. `null` (or `''`) means "use the default".

## Usage and other element types

The usage index follows Craft's element events for any element whose field layout has a Variflow
Token field, not only entries: saving, deleting and restoring a canonical element updates it,
on each site. Drafts and revisions don't count. If your code writes field values without saving
elements through Craft (raw SQL, an import with events off), run
`php craft variflow/usage-rebuild` afterwards, or the build guard can't see that content.

## Related

- [Twig and GraphQL](TEMPLATES.md)
- [The Variflow Token field](FIELD.md)
- [Console commands](CLI.md)

## Writing a content source

A content source is somewhere your plugin stores token references outside a Variflow Token field:
its own table, or JSON in a field of its own. Register one and Variflow covers it like a Variflow
Token field:
- **Usage:** `php craft variflow/usage-rebuild` reads `cells()`; after an element saves or is
  restored, Variflow re-reads `cellsFor()` for it; `recordUsage()` lets you push changes as they
  happen. A token's page lists the references.
- **The build guard:** a build can't remove a token, scheme or variant your content uses.
- **Renames, deprecations and remaps** `find()` and `replace()` your values.

Variflow never reads or writes your storage itself. The interface,
`BisonDigital\Variflow\Platform\Integration\ContentSource`, and its rules are the
ExpressionEngine add-on's, word for word:

| Method | Does |
|---|---|
| `name()` | Your source's name: lower case letters, digits and `_`, starting with a letter, up to 32 characters. `entries` is taken |
| `available()` | Whether your storage is there to read |
| `cells($siteId)` | Every stored value on a site, empty ones included |
| `cellsFor($siteId, $entryId)` | One element's values (none if your content isn't element content) |
| `find($siteId, $reference)` | Exactly the cells whose value, ignoring surrounding whitespace, is `$reference` |
| `replace($key, $from, $to)` | Write `$to` where the value is still `$from`; whether it wrote |

Each `SourceCell` has a `CellKey` (your `name()`, the site, the element ID or 0, an `itemId` only
you understand, up to 191 characters and stable across reads), the stored `value`, a
`description` for the control panel and an optional `editUrl` (a CP path, not a full URL).
Don't throw: if you do, Variflow catches it, logs it (category `variflow`), lists it in
`variflow/doctor` and treats the call as returning nothing.

### Registering

```php
use BisonDigital\Variflow\Craft\events\RegisterContentSourcesEvent;
use BisonDigital\Variflow\Craft\services\Usage;
use yii\base\Event;

Event::on(Usage::class, Usage::EVENT_REGISTER_CONTENT_SOURCES, function (RegisterContentSourcesEvent $e) {
    $e->registrar->add(new NotesSource());
});
```

Register it in your plugin's `init()`. The event fires once per request, the first time Variflow
needs its sources. A source whose name is invalid or taken, or that throws, is skipped and
logged, and `variflow/doctor` lists it under **Content sources skipped**.

### Keeping usage current

Either let Variflow re-read `cellsFor()` after each element save (content stored with an
element), or call `recordUsage()` as your plugin saves:

```php
$variflow = Plugin::getInstance()?->integration;
$variflow?->recordUsage('notes', $siteId, $entryId, $cells); // replaces those items' rows
$variflow?->forget('notes', $itemId);                       // after you delete an item
```

