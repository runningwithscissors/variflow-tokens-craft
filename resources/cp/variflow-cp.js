/*
 * Variflow Tokens CP pages: copy buttons and filters that apply on change. Everything here is an
 * extra: without it, filters have a Go button and copy targets are selectable text.
 */
(function () {
  'use strict';

  function copyText(text, button) {
    var done = function () {
      var label = button.getAttribute('data-vf-copied') || 'Copied';
      var original = button.textContent;
      button.textContent = label;
      setTimeout(function () {
        button.textContent = original;
      }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () {});
      return;
    }
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try {
      document.execCommand('copy');
      done();
    } catch (e) {}
    document.body.removeChild(area);
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-vf-copy], [data-vf-copy-from]') : null;
    if (!button) return;
    event.preventDefault();
    var text = button.getAttribute('data-vf-copy');
    if (text === null) {
      var source = document.getElementById(button.getAttribute('data-vf-copy-from'));
      text = source ? source.textContent : '';
    }
    copyText(text, button);
  });

  var forms = document.querySelectorAll('form[data-vf-filters]');
  for (var i = 0; i < forms.length; i++) {
    (function (form) {
      form.classList.add('js-vf-autosubmit');
      form.addEventListener('change', function (event) {
        if (event.target.tagName === 'SELECT') form.submit();
      });
    })(forms[i]);
  }
})();

/*
 * The Rename / Deprecate modal (artboard 5): tabs, the stored-data choice and its confirm button,
 * and the patch, fetched from the server as the new name or replacement changes (the core
 * validates the name and builds the patch; nothing is decided here).
 */
(function (start) {
  // EE prints modals near the end of the page; wait until they're in the DOM.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})(function () {
  'use strict';

  var form = document.querySelector('form[data-vf-change]');
  if (!form) return;
  var action = form.querySelector('input[name="action"]');
  var confirm = form.querySelector('[data-vf-confirm]');
  var name = form.querySelector('[data-vf-name]');
  var replacement = form.querySelector('[data-vf-replacement]');
  var msg = form.querySelector('[data-vf-msg]');
  var refused = confirm.disabled;
  var valid = { rename: false, deprecate: true };
  var timer = null;
  var seq = 0;

  function tab() {
    return action.value;
  }

  function panes(which) {
    var all = form.querySelectorAll('[data-vf-pane]');
    for (var i = 0; i < all.length; i++) all[i].hidden = all[i].getAttribute('data-vf-pane') !== which;
    var tabs = form.querySelectorAll('[data-vf-tab]');
    for (var j = 0; j < tabs.length; j++) tabs[j].setAttribute('aria-selected', tabs[j].getAttribute('data-vf-tab') === which ? 'true' : 'false');
    // The new name is only required on the Rename tab; a hidden required field blocks submit.
    if (name) name.required = which === 'rename';
  }

  function update() {
    var which = tab();
    var picked = form.querySelector('fieldset[data-vf-pane="' + which + '"] input[data-vf-mode]:checked');
    var labels = form.querySelectorAll('fieldset[data-vf-pane="' + which + '"] .vf-mode');
    for (var i = 0; i < labels.length; i++) labels[i].classList.toggle('is-on', labels[i].contains(picked));
    var danger = picked && picked.getAttribute('data-vf-danger') === '1';
    confirm.textContent = picked ? picked.getAttribute('data-vf-confirm-label') : confirm.textContent;
    confirm.classList.toggle('button--danger', danger);
    confirm.classList.toggle('button--primary', !danger);
    var warn = form.querySelector('fieldset[data-vf-pane="' + which + '"] [data-vf-when-rewrite]');
    if (warn) warn.hidden = !danger;
    // A swap needs a replacement.
    if (which === 'deprecate' && replacement) {
      var swap = form.querySelector('input[name="deprecate_mode"][value="swap"]');
      if (swap) swap.disabled = replacement.value === '';
      if (swap && swap.disabled && swap.checked) {
        form.querySelector('input[name="deprecate_mode"][value="keep"]').checked = true;
        return update();
      }
    }
    confirm.disabled = refused || !valid[which];
  }

  function esc(text) {
    var d = document.createElement('div');
    d.textContent = text;
    return d.innerHTML;
  }

  function fill(which, data, emptyText) {
    var box = form.querySelector('[data-vf-pane="' + which + '"] [data-vf-patch]');
    if (!box) return;
    var body = box.querySelector('[data-vf-patch-body]');
    var file = box.querySelector('[data-vf-patch-file]');
    var copy = box.querySelector('[data-vf-copy]');
    var old = box.querySelectorAll('.vf-patch__warn');
    for (var i = 0; i < old.length; i++) old[i].remove();
    if (data && data.ok) {
      var tags = { '+': 'add', '-': 'del', ' ': 'ctx', '@': 'gap' };
      body.innerHTML = data.lines.map(function (l) {
        return '<span class="vf-patch__' + tags[l[0]] + '">' + (l[0] === '@' ? '…' : esc(l[0] + ' ' + l[1])) + '</span>';
      }).join('\n');
      file.innerHTML = (box.getAttribute('data-vf-commit') || 'Commit this to %s').replace('%s', '<code>' + esc(data.file) + '</code>');
      copy.setAttribute('data-vf-copy', data.json);
      copy.disabled = false;
      (data.warnings || []).forEach(function (w) {
        var p = document.createElement('p');
        p.className = 'vf-patch__warn';
        p.textContent = w;
        box.appendChild(p);
      });
      box.removeAttribute('data-vf-empty');
    } else {
      body.innerHTML = '<span class="vf-patch__ctx">' + esc(emptyText || '') + '</span>';
      copy.setAttribute('data-vf-copy', '');
      copy.disabled = true;
      box.setAttribute('data-vf-empty', '');
    }
  }

  function preview(which, to) {
    var mine = ++seq;
    var url = form.getAttribute('data-vf-preview') + '&kind=' + which + '&to=' + encodeURIComponent(to);
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (mine !== seq) return;
        // A Tokens Studio source has no patch, but the change can still be recorded.
        valid[which] = !!(data.ok || data.unsupported);
        if (which === 'rename') {
          msg.textContent = data.empty ? '' : data.ok ? '' : (data.error || data.unsupported || '');
          msg.classList.toggle('is-error', !!data.error);
          name.setAttribute('aria-invalid', data.error ? 'true' : 'false');
        }
        fill(which, data, data.error || data.unsupported || (which === 'rename' ? name.getAttribute('data-vf-empty-text') : ''));
        update();
      })
      .catch(function () {});
  }

  var tabs = form.querySelectorAll('[data-vf-tab]');
  for (var i = 0; i < tabs.length; i++) {
    tabs[i].addEventListener('click', function (e) {
      action.value = e.currentTarget.getAttribute('data-vf-tab');
      panes(action.value);
      update();
    });
  }
  form.addEventListener('change', function (e) {
    if (e.target.hasAttribute('data-vf-mode')) update();
    if (e.target === replacement) {
      valid.deprecate = false;
      update();
      preview('deprecate', replacement.value);
    }
  });
  if (name) {
    name.addEventListener('input', function () {
      var value = name.value.trim();
      var spans = form.querySelectorAll('[data-vf-newname]');
      for (var i = 0; i < spans.length; i++) spans[i].textContent = value || spans[i].getAttribute('data-vf-default');
      valid.rename = false;
      update();
      clearTimeout(timer);
      timer = setTimeout(function () { preview('rename', value); }, 250);
    });
  }
  var spans = form.querySelectorAll('[data-vf-newname]');
  for (var s = 0; s < spans.length; s++) spans[s].setAttribute('data-vf-default', spans[s].textContent);

  // The detail page's "Rename…" and "Deprecate…" open the modal on their tab.
  document.addEventListener('click', function (e) {
    var opener = e.target.closest ? e.target.closest('[data-vf-open-tab]') : null;
    if (!opener) return;
    action.value = opener.getAttribute('data-vf-open-tab');
    panes(action.value);
    update();
    setTimeout(function () { if (action.value === 'rename' && name) name.focus(); }, 50);
  });

  form.addEventListener('submit', function (e) {
    if (confirm.disabled) e.preventDefault();
  });

  update();
});

/* Remap: the check line and picker warnings follow the picked replacement. */
(function () {
  'use strict';
  var selects = document.querySelectorAll('select[data-vf-remap]');
  for (var i = 0; i < selects.length; i++) {
    selects[i].addEventListener('change', function (e) {
      var line = e.target.parentNode.querySelector('[data-vf-check-line]');
      var option = e.target.options[e.target.selectedIndex];
      if (line && option) line.textContent = option.getAttribute('data-vf-check') || '';
      // Filter-only pickers that would stop offering the token with this replacement.
      var warn = e.target.parentNode.querySelector('[data-vf-warn-line]');
      if (warn && option) {
        warn.textContent = option.getAttribute('data-vf-warn') || '';
        warn.hidden = warn.textContent === '';
      }
    });
  }
})();

/* Import: the source radio shows its field; review rows dim when left out; names are checked as
   you type with the same rules the server applies (Naming::isValidName, no two rows alike). */
(function () {
  'use strict';
  var sources = document.querySelectorAll('input[data-vf-source]');
  for (var i = 0; i < sources.length; i++) {
    sources[i].addEventListener('change', function (e) {
      var which = e.target.value;
      var panes = document.querySelectorAll('[data-vf-source-pane]');
      for (var j = 0; j < panes.length; j++) panes[j].hidden = panes[j].getAttribute('data-vf-source-pane') !== which;
      var labels = document.querySelectorAll('input[data-vf-source]');
      for (var k = 0; k < labels.length; k++) labels[k].closest('.vf-mode').classList.toggle('is-on', labels[k].checked);
    });
  }

  var form = document.querySelector('form[data-vf-import]');
  if (!form) return;
  var segment = /^[A-Za-z0-9][A-Za-z0-9_-]*$/;
  var msgInvalid = form.getAttribute('data-vf-msg-invalid') || 'Use letters, digits, "-" and "_", with "." between groups.';
  var msgTaken = form.getAttribute('data-vf-msg-taken') || 'Another row uses this name.';

  function validName(name) {
    var parts = name.split('.');
    for (var i = 0; i < parts.length; i++) if (!segment.test(parts[i])) return false;
    return name !== '';
  }

  function check() {
    var inputs = form.querySelectorAll('input[data-vf-import-name]');
    var seen = {};
    var rows = [];
    for (var i = 0; i < inputs.length; i++) {
      var row = inputs[i].closest('[data-vf-import-row]');
      var include = row.querySelector('input[data-vf-include]');
      var on = include ? include.checked : true;
      var value = inputs[i].value.trim();
      rows.push({ input: inputs[i], on: on, value: value });
      if (on && value !== '') {
        var key = value.toLowerCase().replace(/\./g, '-');
        seen[key] = (seen[key] || 0) + 1;
      }
    }
    var bad = 0;
    for (var j = 0; j < rows.length; j++) {
      var r = rows[j];
      var message = '';
      if (r.on && r.value === '' && !r.input.hasAttribute('data-vf-optional')) message = msgInvalid;
      else if (r.on && r.value !== '' && !validName(r.value)) message = msgInvalid;
      else if (r.on && r.value !== '' && seen[r.value.toLowerCase().replace(/\./g, '-')] > 1) message = msgTaken;
      var msg = r.input.parentNode.querySelector('[data-vf-import-msg]');
      // A server message stays until the name changes.
      if (msg && (message !== '' || r.input.getAttribute('data-vf-touched') === '1')) msg.textContent = message;
      r.input.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
      if (message !== '') bad++;
    }
    var go = form.querySelector('[data-vf-import-continue]');
    if (go) go.disabled = bad > 0;
  }

  form.addEventListener('input', function (e) {
    if (e.target.hasAttribute('data-vf-import-name')) {
      e.target.setAttribute('data-vf-touched', '1');
      check();
    }
  });
  form.addEventListener('change', function (e) {
    if (!e.target.hasAttribute('data-vf-include')) return;
    e.target.closest('[data-vf-import-row]').classList.toggle('is-off', !e.target.checked);
    check();
  });
  check();
})();

// Field conversion: the escape hatch changes every outlier's default, so it re-runs the review.
(function () {
  var form = document.querySelector('form[data-vf-convert]');
  if (!form) return;
  document.documentElement.classList.add('js-vf');
  var hatch = form.querySelector('[data-vf-convert-hatch]');
  if (hatch) {
    hatch.addEventListener('change', function () {
      var apply = form.querySelector('button[name="do"][value="apply"]');
      if (apply) apply.click();
    });
  }
})();

/*
 * Assets (1.4.0): "decorative" turns the alt box off, a picked file names an unnamed asset, and
 * Remove asks first. Without this the form still works: the server names an unnamed asset.
 */
(function () {
  'use strict';

  var removals = document.querySelectorAll('form[data-vf-confirm]');
  for (var r = 0; r < removals.length; r++) {
    removals[r].addEventListener('submit', function (event) {
      if (!window.confirm(this.getAttribute('data-vf-confirm'))) event.preventDefault();
    });
  }

  var form = document.querySelector('form[data-vf-asset-form]');
  if (!form) return;

  var alt = form.querySelector('[data-vf-asset-alt]');
  var decorative = form.querySelector('[data-vf-asset-decorative]');
  if (alt && decorative) {
    decorative.addEventListener('change', function () {
      alt.disabled = decorative.checked;
      if (!decorative.checked) alt.focus();
    });
  }

  var name = form.querySelector('[data-vf-asset-name]');
  var file = form.querySelector('input[name="file"]');
  if (!name || !file || name.readOnly) return;
  var typed = name.value !== '';
  name.addEventListener('input', function () {
    typed = name.value !== '';
  });
  function suggest(filename) {
    var stem = String(filename).replace(/^.*[\\/]/, '').replace(/\.[^.]+$/, '').toLowerCase();
    var parts = stem.replace(/[^a-z0-9]+/g, '-').split('-').filter(Boolean);
    // Leading parts with digits are numbering ("3a-", "2024-"), not the name.
    while (parts.length && /\d/.test(parts[0])) parts.shift();
    return parts.join('-') || 'image';
  }
  // EE's file field sets the hidden input's value without an event; watch it.
  var last = file.value;
  setInterval(function () {
    if (file.value === last) return;
    last = file.value;
    if (typed || !file.value) return;
    var shown = form.querySelector('.fields-upload-chosen-name, .fields-upload-chosen .ellipsis, [data-file-field-react] .title');
    var label = shown && shown.textContent.trim();
    var candidate = label || file.value.replace(/^\{filedir_\d+\}/, '');
    if (!/^\{file:/.test(candidate)) name.value = suggest(candidate);
  }, 400);
})();

/*
 * Health: the CSS URL check is an HTTP request from the site to itself, so the page loads without
 * it and asks for it here. Without this script the line keeps its "Check now" link.
 */
(function () {
  'use strict';
  var panel = document.querySelector('[data-vf-health-check]');
  if (!panel || !window.fetch) return;
  var row = panel.querySelector('[data-vf-health-key="css_url"]');
  var controller = window.AbortController ? new AbortController() : null;
  // The server gives up after a few seconds; this only covers a request that never comes back.
  var timer = controller ? setTimeout(function () { controller.abort(); }, 15000) : null;
  function noAnswer() {
    var pending = row && row.querySelector('[data-vf-health-pending]');
    if (pending) pending.textContent = panel.getAttribute('data-vf-health-failed');
  }
  fetch(panel.getAttribute('data-vf-health-check'), {
    credentials: 'same-origin',
    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
    signal: controller ? controller.signal : undefined,
  })
    .then(function (response) {
      if (!response.ok) throw new Error(String(response.status));
      return response.json();
    })
    .then(function (data) {
      if (timer) clearTimeout(timer);
      if (row && data && typeof data.row === 'string') {
        var holder = document.createElement('template');
        holder.innerHTML = data.row.trim();
        if (holder.content.firstElementChild) row.replaceWith(holder.content.firstElementChild);
      } else {
        noAnswer();
      }
      var summary = panel.querySelector('[data-vf-health-summary]');
      if (summary && data && typeof data.summary === 'string') summary.textContent = data.summary;
    })
    .catch(noAnswer);
})();
