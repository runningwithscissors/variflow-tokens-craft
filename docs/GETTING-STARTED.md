# Getting started

From a fresh install to a section whose colours come from your tokens, in about twenty minutes.
Nothing on your live pages changes until you add the CSS function in step 5.

The commands below run Craft's console from your project's root folder:

```sh
php craft <command>
```

On a local stack, run it where the site's PHP runs: `ddev craft …` (or `ddev exec php craft …`)
on DDEV, `lando php craft …` on Lando, or inside your PHP container on Docker Compose. Everything
here can also be done in the control panel, except writing a starter file (step 2), which you can
do by hand.

## Requirements

- Craft CMS 5, PHP 8.2 or later.
- Write access to `config/` (for the token file) and your web root (for the built CSS, in
  `web/variflow-tokens/` by default).

## 1. Install

1. Install the plugin from the Plugin Store (**Settings › Plugins**, or the **Plugin Store** in
   the control panel), or with Composer:

   ```sh
   composer require bison-digital/craft-variflow
   php craft plugin/install variflow
   ```

2. Check the set-up:

   ```sh
   php craft variflow/doctor
   ```

   At this point it warns that there's no token file and no live build. Everything else should
   say `ok`. The same check is on **Variflow Tokens › Health**, and on the Tokens page until
   there's a token file.

**Variflow Tokens** is now in the control panel's nav. People who aren't admins need the
plugin's permissions first: see [Who can do what](CONTROL-PANEL.md#who-can-do-what).

## 2. A token file

Pick one:

- **See everything working first:** the demo set is Fernhaven Outfitters, an outdoor shop: seven
  colour ramps, five schemes (Light, Dark, Brand, Muted, Seasonal), hover and pressed shades
  derived per scheme, translucent tokens for shadows and scrims, and 25 contrast pairs checked in
  every scheme.

  ```sh
  php craft variflow/init --demo
  ```

- **Start small:** a starter file with a few colours, spacing steps and two schemes.

  ```sh
  php craft variflow/init
  ```

- **You already use CSS custom properties:** turn them into a draft token file with
  **Variflow Tokens › Tokens › Import**. See [Retrofitting a site](RETROFITTING.md).
- **You have a file from a design tool:** any W3C DTCG token file works, and so does a Tokens
  Studio export. See [Token files](TOKEN-FILES.md).

`variflow/init` writes `config/tokens/site.tokens.json` and prints the `config/variflow.php`
lines for it. With the default location you don't need them, but adding them makes the setup
visible to the next developer:

```php
<?php

return [
    'tokensFile' => '@config/tokens/site.tokens.json',
    'prefix' => 'vf',
    'outputDir' => '@webroot/variflow-tokens',
    'contrastStrict' => false,
];
```

Commit the token file to your repository: it's the source of truth from now on.

## 3. Build

```sh
php craft variflow/build
```

```
[default] Published build #1 · file 9b04c1e · CSS tokens.3ec6222.css.
  CSS: https://example.test/variflow-tokens/default/tokens.3ec6222.css
```

A build checks the file, compiles it and publishes it only if there are no errors. Warnings
(a contrast pair under 4.5:1, say) are listed but don't stop it. **Variflow Tokens** in the
control panel now lists every token, and **Schemes** shows each scheme on a sample section.

You can also click **Rebuild from file** on the Builds page. With `devMode` on, Variflow also
rebuilds by itself on the first control panel request after the file changes.

## 4. A Variflow Token field

1. **Settings › Fields › New field**, type **Variflow Token**. Name it, for example *Section look*
   (handle `sectionLook`).
2. **Editors pick: a scheme.** Editors choose a whole look for a section: every colour in it
   follows. Leave every scheme unticked (that means all of them), and set the **Default** to
   Light.
3. Save, and add the field to an entry type's field layout: **Settings › Entry Types**, or on a
   fresh site create a section (**Settings › Sections › New section**, for example *Pages*) and
   add the field to its entry type.

Add a second field for a single token if you like: **Editors pick: a token**, Types **color**,
Groups `color.surface`. Name it *Section background* (`sectionBackground`). The **Choices**
preview under the filters shows exactly what editors will be offered.

Open an entry in that section. The field shows a card for each scheme, drawn in its own colours.
Pick **Dark** and save. The entry stores `scheme:dark`, a reference to the scheme rather than its
colours.

## 5. Use it in a template

Add the stylesheet to your layout's `<head>`:

```twig
{{ variflowCss() }}
```

Then output the field where the section starts:

```twig
<section {{ entry.sectionLook }}>
    <h2>{{ entry.title }}</h2>
    {# the entry's other fields #}
</section>
```

`{{ entry.sectionLook }}` outputs `data-vf-scheme="dark"`. Inside that element every token
resolves to its Dark value, so your CSS uses tokens the usual way:

```css
section {
    background: var(--vf-color-surface-default);
    color: var(--vf-color-text-default);
}
```

A token field outputs the token's variable, ready for a style attribute or your CSS:

```twig
<section style="background: {{ entry.sectionBackground }}">
```

## 6. Check it in the browser

Load the page. The section should take the Dark scheme's colours. If it doesn't:

- **Is the stylesheet loading?** View the page source: there should be a
  `<link rel="stylesheet" href="…/tokens.<hash>.css">` that opens in the browser.
- **Is the attribute there?** The `<section>` should have `data-vf-scheme="dark"`.
- **Then check the set-up:** run `php craft variflow/doctor`. It checks the output folder, the
  CSS URL and the live build.

## Next

- Change a colour in the token file, build again, and reload: every entry follows. The Builds page
  shows what changed.
- [Token files](TOKEN-FILES.md): labels editors see, tiers, schemes, derived colours, contrast pairs.
- [Deploying](DEPLOYING.md): build in your deploy script and keep the live CSS safe.
- [Changing tokens](CHANGING-TOKENS.md): renaming a token that content already uses.

## Upgrading

Update the plugin as you update any other: **Utilities › Updates** in the control panel, or

```sh
composer update bison-digital/craft-variflow
php craft up
```

`php craft up` runs Variflow's migrations with Craft's own. Until they run, Doctor reports the
plugin's files and database as different versions.

Your token file, built CSS (in `web/variflow-tokens`) and stored values aren't touched by an
upgrade. The [changelog](CHANGELOG.md) lists what's new.

## Related

- [The Variflow Token field](FIELD.md)
- [Twig and GraphQL](TEMPLATES.md)
- [Troubleshooting](TROUBLESHOOTING.md)
