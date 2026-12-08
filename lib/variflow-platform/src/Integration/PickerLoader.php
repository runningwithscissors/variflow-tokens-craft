<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * The picker loader (API 6): a small classic script each CMS puts on every control-panel page
 * (EE through the cp_js_end hook, Craft by registering it on CP page renders). It makes a
 * <vf-picker> work wherever its markup lands, however it got there: a full page, HTML fetched
 * over AJAX and set with innerHTML, a Vue v-html, a Craft slideout. Scripts inserted with
 * innerHTML never run, so the loader has to be on the page already.
 *
 *  - On a page without a picker it imports nothing; it only watches for one.
 *  - The first time a <vf-picker> that isn't defined yet appears, it imports the components
 *    bundle once and stops watching.
 *  - When render() already put the bundle on the page (a full CP page) it doesn't import it
 *    again; it waits for that script to define the element.
 *  - If the bundle's URL has gone stale (a cached copy of the loader after an upgrade), it reads
 *    the current entry from the Vite manifest and imports that.
 *  - window.Variflow.loadPicker() does the same on demand, for markup the loader can't see
 *    (inside another component's shadow root). It returns a promise.
 *
 * The no-JavaScript fallback inside <vf-picker> posts the value whether or not this runs.
 *
 * @internal Each CMS wires it; add-ons and plugins never need to.
 */
final class PickerLoader
{
    private const JS = <<<'JS'
(function (src, manifest) {
  'use strict';
  var w = window, d = document;
  if (w.__variflowPickerLoader || !w.customElements) return;
  var pickers = d.getElementsByTagName('vf-picker');
  var observer = null, loading = null;
  var defined = function () { return !!w.customElements.get('vf-picker'); };
  var path = function (u) { try { return new URL(u, d.baseURI).pathname; } catch (e) { return String(u); } };
  var onPage = function () {
    var want = path(src), scripts = d.querySelectorAll('script[type="module"][src]');
    for (var i = 0; i < scripts.length; i++) if (path(scripts[i].src) === want) return true;
    return false;
  };
  var fromManifest = function () {
    var base = new URL(manifest, d.baseURI);
    return fetch(base.href, { cache: 'no-cache', credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (m) {
      for (var k in m) if (m[k] && m[k].isEntry && m[k].file) return import(new URL(m[k].file, base).href);
      throw new Error('no entry in ' + base.href);
    });
  };
  var stop = function () { if (observer) { observer.disconnect(); observer = null; } };
  var load = function () {
    if (!loading) {
      stop();
      loading = defined() ? Promise.resolve()
        : onPage() ? w.customElements.whenDefined('vf-picker')
        : import(src).catch(function (e) { if (manifest) return fromManifest(); throw e; });
      loading = loading.then(function () {}, function (e) {
        if (w.console) w.console.warn('Variflow: the token picker could not load; its plain fallback still saves.', e);
      });
    }
    return loading;
  };
  var check = function () {
    if (loading) return;
    if (defined()) { stop(); return; }
    if (pickers.length > 0) load();
  };
  var start = function () {
    check();
    if (!loading && !defined() && w.MutationObserver) {
      observer = new MutationObserver(check);
      observer.observe(d.documentElement, { childList: true, subtree: true });
    }
  };
  w.__variflowPickerLoader = { load: load };
  w.Variflow = w.Variflow || {};
  w.Variflow.loadPicker = load;
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', start); else start();
})
JS;

    /**
     * The loader as a classic script's source, without <script> tags.
     *
     * @param string      $bundle   the components bundle's URL (assets()['scripts'][0])
     * @param string|null $manifest the Vite manifest.json beside it, to recover from a stale URL
     */
    public static function script(string $bundle, ?string $manifest = null): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        return self::JS . '(' . json_encode($bundle, $flags) . ', ' . json_encode($manifest, $flags) . ");\n";
    }
}
