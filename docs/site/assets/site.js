/* Variflow Tokens documentation: search, theme, menu, copy buttons, contents highlight. */
(function () {
  'use strict';

  var root = document.documentElement;

  // Theme: follows the system until someone picks one.
  document.querySelector('.theme').addEventListener('click', function () {
    var dark = root.dataset.theme
      ? root.dataset.theme === 'dark'
      : window.matchMedia('(prefers-color-scheme: dark)').matches;
    root.dataset.theme = dark ? 'light' : 'dark';
    try { localStorage.setItem('vf-docs-theme', root.dataset.theme); } catch (e) {}
  });

  // Menu on narrow screens.
  var menu = document.querySelector('.menu');
  menu.addEventListener('click', function () {
    var open = document.body.classList.toggle('nav-open');
    menu.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  document.querySelector('.nav').addEventListener('click', function (e) {
    if (e.target.closest('a')) document.body.classList.remove('nav-open');
  });

  // Copy buttons on code blocks.
  document.querySelectorAll('.prose pre').forEach(function (pre) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'copy';
    btn.textContent = 'Copy';
    btn.addEventListener('click', function () {
      var text = pre.querySelector('code').innerText.replace(/\n$/, '');
      var done = function () {
        btn.textContent = 'Copied';
        setTimeout(function () { btn.textContent = 'Copy'; }, 1500);
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(done);
      } else {
        var ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); done(); } catch (e) {}
        ta.remove();
      }
    });
    pre.appendChild(btn);
  });

  // "On this page": mark the section being read.
  var tocLinks = Array.prototype.slice.call(document.querySelectorAll('.toc a'));
  if (tocLinks.length && 'IntersectionObserver' in window) {
    var heads = tocLinks.map(function (a) { return document.getElementById(a.hash.slice(1)); });
    var mark = function () {
      var current = 0;
      heads.forEach(function (h, i) { if (h && h.getBoundingClientRect().top < 120) current = i; });
      tocLinks.forEach(function (a, i) { a.classList.toggle('on', i === current); });
    };
    window.addEventListener('scroll', mark, { passive: true });
    mark();
  }

  // Search over window.VF_SEARCH (one entry per section).
  var index = window.VF_SEARCH || [];
  var input = document.getElementById('q');
  var box = document.getElementById('results');
  var hits = [];
  var sel = -1;

  var esc = function (s) {
    return s.replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; });
  };
  var reEsc = function (s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); };

  function snippet(text, terms) {
    var lower = text.toLowerCase();
    var at = -1;
    terms.forEach(function (t) { var i = lower.indexOf(t); if (i !== -1 && (at === -1 || i < at)) at = i; });
    var start = Math.max(0, at - 50);
    var s = (start > 0 ? '…' : '') + text.slice(start, start + 170) + (text.length > start + 170 ? '…' : '');
    return highlight(s, terms);
  }
  function highlight(s, terms) {
    var out = esc(s);
    if (!terms.length) return out;
    return out.replace(new RegExp('(' + terms.map(function (t) { return reEsc(esc(t)); }).join('|') + ')', 'gi'), '<mark>$1</mark>');
  }

  function search(q) {
    var terms = q.toLowerCase().split(/\s+/).filter(function (t) { return t.length > 1 || /\d/.test(t); });
    if (!terms.length) return [];
    var scored = [];
    index.forEach(function (e) {
      var head = (e.h || e.t).toLowerCase();
      var page = e.t.toLowerCase();
      var text = e.x.toLowerCase();
      var score = 0;
      for (var i = 0; i < terms.length; i++) {
        var t = terms[i];
        var s = 0;
        if (head.indexOf(t) !== -1) s += head.split(/\W+/).indexOf(t) !== -1 ? 12 : 8;
        if (page.indexOf(t) !== -1) s += 4;
        var n = text.split(t).length - 1;
        if (n) s += 2 + Math.min(n, 5);
        if (!s) return; // every term must match somewhere
        score += s;
      }
      if (head.indexOf(q.toLowerCase()) !== -1) score += 10;
      scored.push({ e: e, s: score });
    });
    scored.sort(function (a, b) { return b.s - a.s; });
    return scored.slice(0, 10).map(function (r) { return { e: r.e, terms: terms }; });
  }

  function render() {
    var q = input.value.trim();
    if (!q) { close(); return; }
    hits = search(q);
    sel = hits.length ? 0 : -1;
    box.innerHTML = hits.length
      ? hits.map(function (h, i) {
          var e = h.e;
          return '<a role="option" href="' + e.p + '" aria-selected="' + (i === 0) + '">' +
            '<span class="r-page">' + esc(e.t) + '</span>' +
            '<span class="r-head">' + highlight(e.h || e.t, h.terms) + '</span>' +
            '<span class="r-text">' + snippet(e.x, h.terms) + '</span></a>';
        }).join('')
      : '<div class="r-none">Nothing found for “' + esc(q) + '”.</div>';
    box.hidden = false;
    input.setAttribute('aria-expanded', 'true');
  }
  function close() {
    box.hidden = true;
    input.setAttribute('aria-expanded', 'false');
  }
  function move(d) {
    var items = box.querySelectorAll('a');
    if (!items.length) return;
    sel = (sel + d + items.length) % items.length;
    items.forEach(function (a, i) { a.setAttribute('aria-selected', i === sel ? 'true' : 'false'); });
    items[sel].scrollIntoView({ block: 'nearest' });
  }

  input.addEventListener('input', render);
  input.addEventListener('focus', function () { if (input.value.trim()) render(); });
  input.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
    else if (e.key === 'Enter') {
      var a = box.querySelectorAll('a')[sel];
      if (a) { e.preventDefault(); close(); window.location.href = a.getAttribute('href'); }
    } else if (e.key === 'Escape') { input.value = ''; close(); input.blur(); }
  });
  box.addEventListener('click', close);
  document.addEventListener('click', function (e) { if (!e.target.closest('.search')) close(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === '/' && document.activeElement !== input && !/INPUT|TEXTAREA/.test(document.activeElement.tagName)) {
      e.preventDefault();
      input.focus();
    }
  });
})();
