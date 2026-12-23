(function () {
  'use strict';

  // Texts in the panel's language: T(italian) looks the Italian up in #aktora-text (lang/<lang>/js.php), sent
  // by the page when the panel is not in Italian; {name} placeholders take vars.name.
  var TEXTS = (function () {
    var el = document.getElementById('aktora-text');
    try { return el ? JSON.parse(el.textContent || '{}') || {} : {}; } catch (e) { return {}; }
  })();
  function T(it, vars) {
    var s = Object.prototype.hasOwnProperty.call(TEXTS, it) ? TEXTS[it] : it;
    if (vars) { Object.keys(vars).forEach(function (k) { s = s.split('{' + k + '}').join(String(vars[k])); }); }
    return s;
  }

  // WCAG 2.4.11: a field that gets the focus behind the sticky save bar is scrolled above it (the browser
  // counts it as visible and would not move it).
  document.addEventListener('focusin', function (ev) {
    var bar = document.querySelector('.save-bar');
    if (!bar || !ev.target || !ev.target.getBoundingClientRect || bar.contains(ev.target)) { return; }
    var r = ev.target.getBoundingClientRect(), b = bar.getBoundingClientRect();
    if (r.height > 0 && r.bottom > b.top - 8 && r.top < window.innerHeight) { window.scrollBy(0, r.bottom - b.top + 16); }
  });

  // The code editors take Tab for indenting (CodeMirror): say how to leave them with the keyboard.
  if (document.querySelector('script[src*="/assets/editor.js"]')) {
    document.querySelectorAll('textarea.code[data-lang]').forEach(function (ta) {
      var p = document.createElement('p');
      p.className = 'help editor-keys';
      p.textContent = T('Nell\'editor Tab inserisce un rientro: per uscire con la tastiera premi Esc e poi Tab.');
      ta.parentNode.insertBefore(p, ta.nextSibling);
    });
  }

  // A form refused for lack of a password confirmation: put back what the user had written (runs before the code
  // editors and the form builder read their textareas). Every element of that form is set from the sent data, so
  // a checkbox that was not sent is unchecked; files, passwords and the CSRF token are left alone.
  (function restoreForm() {
    var el = document.getElementById('aktora-restore');
    if (!el) { return; }
    var data;
    try { data = JSON.parse(el.textContent || 'null'); } catch (e) { return; }
    if (!data || typeof data.action !== 'string' || !data.fields || typeof data.fields !== 'object') { return; }
    var form = null;
    Array.prototype.forEach.call(document.forms, function (f) {
      if (!form && new URL(f.action, location.href).pathname === data.action) { form = f; }
    });
    if (!form) { return; }
    var seen = {};
    var values = function (v) { return v && typeof v === 'object' ? Object.keys(v).map(function (k) { return v[k]; }) : []; };
    Array.prototype.forEach.call(form.elements, function (input) {
      var type = (input.type || '').toLowerCase();
      if (!input.name || input.disabled || input.name === '_token' || ['file', 'password', 'submit', 'button', 'reset', 'image'].indexOf(type) !== -1) { return; }
      var parts = input.name.split('[');
      var v = data.fields;
      var list = false;
      for (var i = 0; i < parts.length; i++) {
        var key = i === 0 ? parts[0] : parts[i].replace(/\]$/, '');
        if (key === '') { list = true; break; }
        v = v && typeof v === 'object' && Object.prototype.hasOwnProperty.call(v, key) ? v[key] : undefined;
      }
      if (type === 'checkbox' || type === 'radio') {
        input.checked = list ? values(v).map(String).indexOf(input.value) !== -1 : (v !== undefined && v !== null && String(v) === input.value);
        return;
      }
      if (input.tagName === 'SELECT' && input.multiple) {
        var chosen = values(v).map(String);
        Array.prototype.forEach.call(input.options, function (o) { o.selected = chosen.indexOf(o.value) !== -1; });
        return;
      }
      if (list) {
        var n = seen[input.name] || 0;
        seen[input.name] = n + 1;
        v = values(v)[n];
      }
      if (v === undefined || v === null || typeof v === 'object') { return; }
      input.value = String(v);
    });
    // Nothing typed is missing: send it again by itself once the page (code editors, form builder) is ready,
    // with the same button that had been pressed when a form has several.
    if (data.auto === true) {
      window.addEventListener('load', function () {
        var submitter = null;
        Array.prototype.forEach.call(form.querySelectorAll('button[name], input[type=submit][name]'), function (b) {
          if (!submitter && Object.prototype.hasOwnProperty.call(data.fields, b.name) && String(data.fields[b.name]) === b.value) { submitter = b; }
        });
        form.classList.add('is-resubmitting');
        if (typeof form.requestSubmit === 'function') {
          form.requestSubmit(submitter || undefined);
        } else {
          form.submit();
        }
      });
    }
  })();

  // Two-step confirmation (no blocking dialogs): first click arms, second submits.
  document.querySelectorAll('[data-confirm]').forEach(function (btn) {
    var label = btn.textContent;
    var timer = null;
    btn.addEventListener('click', function (ev) {
      if (btn.classList.contains('armed')) { return; }
      ev.preventDefault();
      btn.classList.add('armed');
      btn.textContent = btn.getAttribute('data-confirm') || T('Conferma?');
      timer = setTimeout(function () { btn.classList.remove('armed'); btn.textContent = label; }, 4000);
    });
  });

  // "Select all" checkbox for a column of checkboxes with the given name.
  document.querySelectorAll('[data-check-all]').forEach(function (all) {
    var name = all.getAttribute('data-check-all');
    var boxes = function () { return Array.prototype.filter.call(all.form ? all.form.elements : document.querySelectorAll('input'), function (el) { return el.name === name; }); };
    var sync = function () { var b = boxes(); all.checked = b.length > 0 && b.every(function (x) { return x.checked; }); };
    all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); });
    boxes().forEach(function (b) { b.addEventListener('change', sync); });
    sync();
  });

  // WordPress import: run the steps one after another until the work is done, then show the report.
  (function importSteps() {
    var box = document.querySelector('[data-import-step]');
    if (!box || !window.fetch) { return; }
    var manual = box.querySelector('[data-import-manual]');
    var tokenInput = manual ? manual.querySelector('input[name="_token"]') : null;
    if (!manual || !tokenInput) { return; }
    manual.hidden = true;
    var phases = { media: T('Download dei file'), pages: T('Creazione delle pagine'), code: T('Frammenti dal vecchio sito'), redirects: T('Redirect dai vecchi indirizzi'), finish: T('Conclusione') };
    var reading = { pages: T('Lettura delle pagine'), posts: T('Lettura degli articoli'), blocks: T('Lettura dei blocchi riutilizzabili'), thumbs: T('Lettura delle immagini in evidenza'), plugins: T('Lettura dei plugin'), snippets: T('Lettura degli snippet di codice'), redirection: T('Lettura dei redirect'), sample: T('Analisi delle pagine pubbliche'), prepare: T('Preparazione del riepilogo') };
    var phaseEl = box.querySelector('[data-import-phase]');
    var textEl = box.querySelector('[data-import-progress]');
    var bar = box.querySelector('progress');
    var failures = 0;
    var run = function () {
      var body = new FormData();
      body.append('_token', tokenInput.value);
      fetch(box.getAttribute('data-import-step'), { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Aktora-Step': '1' } })
        .then(function (r) {
          if (r.status === 404) { location.href = box.getAttribute('data-import-index') || location.href; return null; }
          return r.ok ? r.json() : Promise.reject(r.status);
        })
        .then(function (res) {
          if (res === null) { return; }
          failures = 0;
          if (res.status === 'reading') {
            if (phaseEl) { phaseEl.textContent = reading[res.phase] || T('Lettura in corso'); }
            if (textEl && res.detail) { textEl.textContent = res.detail; }
            setTimeout(run, res.busy ? 3000 : 300);
            return;
          }
          if (res.status !== 'running') { location.reload(); return; }
          var p = res.progress || {};
          if (phaseEl) { phaseEl.textContent = phases[res.phase] || T('In corso'); }
          if (textEl) { textEl.textContent = T('File scaricati: {media_done} di {media} · Pagine create: {content_done} di {content}', { media_done: p.media_done || 0, media: p.media || 0, content_done: p.content_done || 0, content: p.content || 0 }); }
          if (bar) { bar.max = Math.max(1, (p.media || 0) + (p.content || 0)); bar.value = (p.media_done || 0) + (p.content_done || 0); }
          setTimeout(run, res.busy ? 3000 : 300);
        })
        .catch(function () {
          failures++;
          if (failures < 4) { setTimeout(run, 5000); return; }
          manual.hidden = false;
          if (textEl) { textEl.textContent = T('Il server non risponde: premi "Continua" per riprovare.'); }
        });
    };
    run();
  })();

  // Google reviews: choosing a place found by the search fills its id and name.
  document.querySelectorAll('input[name="place_pick"]').forEach(function (r) {
    r.addEventListener('change', function () {
      var id = document.getElementById('rv-place');
      var name = document.getElementById('rv-name');
      if (id) { id.value = r.value; }
      if (name) { name.value = r.getAttribute('data-place-name') || ''; }
    });
  });

  // Broken links: run the check's steps one after another, then show the results.
  (function linkSteps() {
    var box = document.querySelector('[data-links-step]');
    if (!box || !window.fetch) { return; }
    var manual = box.querySelector('[data-links-manual]');
    var token = manual ? manual.querySelector('input[name="_token"]') : null;
    if (!manual || !token) { return; }
    manual.hidden = true;
    var bar = box.querySelector('progress');
    var text = box.querySelector('[data-links-progress]');
    var failures = 0;
    var run = function () {
      var body = new FormData();
      body.append('_token', token.value);
      fetch(box.getAttribute('data-links-step'), { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Aktora-Step': '1' } })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
        .then(function (res) {
          failures = 0;
          if (!res.running) { location.reload(); return; }
          if (bar) { bar.max = Math.max(1, res.total || 0); bar.value = res.done || 0; }
          if (text) { text.textContent = T('{done} link controllati su {total}.', { done: res.done || 0, total: res.total || 0 }); }
          setTimeout(run, res.busy ? 3000 : 200);
        })
        .catch(function () {
          failures++;
          if (failures < 4) { setTimeout(run, 5000); return; }
          manual.hidden = false;
          if (text) { text.textContent = T('Il server non risponde: premi "Continua" per riprovare.'); }
        });
    };
    run();
  })();

  // Media uploads: several files at once, chosen or dragged onto the page, sent one per request into the open
  // folder; each file shows its own outcome, so one that fails does not stop the others. HEIC photos (iPhone),
  // when the server cannot read them, are turned into JPEG by the browser first (Safari can; others are told).
  document.querySelectorAll('form[data-uploader]').forEach(function (form) {
    var input = form.querySelector('input[type="file"]');
    var list = form.querySelector('[data-upload-list]');
    var convert = form.hasAttribute('data-heic-convert');
    var maxSide = parseInt(form.getAttribute('data-max-dimension') || '0', 10);
    var maxBytes = parseInt(form.getAttribute('data-max-bytes') || '0', 10);
    if (!input || !list || !window.fetch || !window.FormData) { return; }
    var mb = function (b) { return (b / 1048576).toLocaleString(document.documentElement.lang || 'it', { maximumFractionDigits: 1 }) + ' MB'; };

    // A photo heavier than the server takes (often PHP's own limit on shared hosting, far below Aktora' one) is
    // scaled in the browser to the site's longest side, then made lighter step by step, before it is sent: the
    // server would re-encode it anyway. Other files over the limit are stopped here with the reason.
    var draw = function (bmp, scale, type, quality) {
      return new Promise(function (resolve) {
        var canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bmp.width * scale));
        canvas.height = Math.max(1, Math.round(bmp.height * scale));
        canvas.getContext('2d').drawImage(bmp, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(function (blob) { resolve(blob); }, type, quality);
      });
    };
    var shrink = function (file) {
      if (!maxBytes || file.size <= maxBytes) { return Promise.resolve(file); }
      if (!/^image\/(jpeg|png|webp)$/.test(file.type) || !window.createImageBitmap) {
        return Promise.reject(new Error(T('Pesa {size}: il server accetta al massimo {max} per file.', { size: mb(file.size), max: mb(maxBytes) })));
      }
      return createImageBitmap(file).then(function (bmp) {
        var scale = maxSide > 0 ? Math.min(1, maxSide / Math.max(bmp.width, bmp.height)) : 1;
        var keepAlpha = file.type === 'image/png';
        var tries = keepAlpha ? [['image/png', 1, 1], ['image/webp', 0.9, 1], ['image/webp', 0.85, 0.75]]
          : [[file.type === 'image/webp' ? 'image/webp' : 'image/jpeg', 0.9, 1], ['image/jpeg', 0.85, 0.8], ['image/jpeg', 0.8, 0.6]];
        var attempt = function (i) {
          var t = tries[i];
          return draw(bmp, scale * t[2], t[0], t[1]).then(function (blob) {
            if (blob && blob.size <= maxBytes) {
              var ext = t[0] === 'image/png' ? '.png' : t[0] === 'image/webp' ? '.webp' : '.jpg';
              return new File([blob], file.name.replace(/\.[^.]+$/, '') + ext, { type: t[0] });
            }
            if (i + 1 < tries.length) { return attempt(i + 1); }
            throw new Error(T('Anche ridotta pesa troppo: il server accetta al massimo {max} per file.', { max: mb(maxBytes) }));
          });
        };
        return attempt(0);
      });
    };
    var queue = [];
    var running = false;
    var done = 0;
    var failed = 0;

    var toJpeg = function (file) {
      return new Promise(function (resolve, reject) {
        if (!window.createImageBitmap) { reject(new Error(T('Questo browser non sa convertire le foto HEIC: usa Safari oppure esportale in JPEG.'))); return; }
        createImageBitmap(file).then(function (bmp) {
          var scale = maxSide > 0 ? Math.min(1, maxSide / Math.max(bmp.width, bmp.height)) : 1;
          var canvas = document.createElement('canvas');
          canvas.width = Math.max(1, Math.round(bmp.width * scale));
          canvas.height = Math.max(1, Math.round(bmp.height * scale));
          canvas.getContext('2d').drawImage(bmp, 0, 0, canvas.width, canvas.height);
          canvas.toBlob(function (blob) {
            if (!blob) { reject(new Error(T('Conversione non riuscita: esporta la foto in JPEG.'))); return; }
            resolve(new File([blob], file.name.replace(/\.(heic|heif)$/i, '.jpg'), { type: 'image/jpeg' }));
          }, 'image/jpeg', 0.92);
        }).catch(function () {
          reject(new Error(T('Questo browser non sa leggere le foto HEIC: usa Safari, oppure su iPhone scegli Impostazioni → Fotocamera → Formati → "Più compatibile".')));
        });
      });
    };

    var row = function (name) {
      var li = document.createElement('li');
      var label = document.createElement('span');
      label.className = 'upload-name';
      label.textContent = name;
      var state = document.createElement('span');
      state.className = 'upload-state';
      state.textContent = T('In attesa');
      li.appendChild(label);
      li.appendChild(state);
      list.appendChild(li);
      list.hidden = false;
      return { set: function (text, kind) { state.textContent = text; li.className = kind ? 'is-' + kind : ''; } };
    };

    var send = function (item) {
      var file = item.file;
      var heic = /\.(heic|heif)$/i.test(file.name);
      var prepare = heic && convert ? (item.ui.set(T('Conversione in JPEG…'), 'busy'), toJpeg(file)) : Promise.resolve(file);
      return prepare.then(function (ready) {
        if (maxBytes && ready.size > maxBytes) { item.ui.set(T('Riduzione della foto ({size})…', { size: mb(ready.size) }), 'busy'); }
        return shrink(ready);
      }).then(function (ready) {
        item.ui.set(T('Caricamento…'), 'busy');
        var data = new FormData();
        ['_token', 'visibility', 'folder_id', 'from'].forEach(function (n) {
          var field = form.querySelector('[name="' + n + '"]');
          if (field) { data.append(n, field.value); }
        });
        if (ready !== file) {
          data.append('converted_from_bytes', String(file.size));
          data.append('converted_from_name', file.name);
        }
        data.append('file', ready, ready.name);
        return fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      }).then(function (res) {
        if (!res) { return; }
        return res.json().catch(function () { return null; }).then(function (json) {
          if (json && json.ok) { done++; item.ui.set(json.message || T('Caricato'), 'ok'); return; }
          failed++;
          var why = json && json.error ? json.error
            : res.status === 419 ? T('La sessione è scaduta: ricarica la pagina e riprova.')
            : res.status === 413 ? T('File troppo grande per il server.')
            : T('Il server si è fermato su questo file senza dire perché (codice {code}): di solito è una foto troppo pesante per la memoria o per il tempo concessi dall\'hosting. Il dettaglio è nel registro di Aktora (storage/logs) o in quello dell\'hosting.', { code: res.status });
          item.ui.set(why, 'err');
        });
      }).catch(function (err) {
        failed++;
        item.ui.set(err && err.message ? err.message : T('Invio non riuscito: controlla la connessione.'), 'err');
      });
    };

    var next = function () {
      var item = queue.shift();
      if (!item) {
        running = false;
        if (failed === 0 && done > 0) { window.location.reload(); return; }
        if (done > 0) {
          var again = document.createElement('li');
          again.className = 'upload-again';
          var link = document.createElement('a');
          link.href = window.location.href;
          link.textContent = T('Aggiorna l\'elenco dei file');
          again.appendChild(link);
          list.appendChild(again);
        }
        return;
      }
      running = true;
      send(item).then(next);
    };

    var add = function (files) {
      Array.prototype.forEach.call(files, function (f) { queue.push({ file: f, ui: row(f.name) }); });
      if (!running) { next(); }
    };

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (input.files && input.files.length) { add(input.files); input.value = ''; }
    });
    // Choosing files is enough: they start at once (the button stays for the keyboard and for habit).
    input.addEventListener('change', function () { if (input.files && input.files.length) { add(input.files); input.value = ''; } });

    // Files dragged from the computer (not files of the list being moved to a folder: those carry no "Files").
    var external = function (ev) { return ev.dataTransfer && Array.prototype.indexOf.call(ev.dataTransfer.types || [], 'Files') !== -1; };
    document.querySelectorAll('[data-upload-drop]').forEach(function (zone) {
      zone.addEventListener('dragover', function (ev) { if (external(ev)) { ev.preventDefault(); ev.dataTransfer.dropEffect = 'copy'; zone.classList.add('is-upload-drop'); } });
      zone.addEventListener('dragleave', function (ev) { if (!zone.contains(ev.relatedTarget)) { zone.classList.remove('is-upload-drop'); } });
      zone.addEventListener('drop', function (ev) {
        if (!external(ev)) { return; }
        ev.preventDefault();
        zone.classList.remove('is-upload-drop');
        if (ev.dataTransfer.files && ev.dataTransfer.files.length) { add(ev.dataTransfer.files); form.scrollIntoView({ block: 'nearest' }); }
      });
    });
  });

  // Preview page: width and colour scheme of the frame; the choice also goes into the address, so the same link
  // opens the same view (an assistant asks for ?vista=telefono&tema=scuro).
  document.querySelectorAll('[data-preview-page]').forEach(function (page) {
    var stage = page.querySelector('.preview-stage');
    var frame = page.querySelector('.preview-frame');
    if (!stage || !frame) { return; }
    var setParam = function (name, value) {
      try {
        var u = new URL(window.location.href);
        u.searchParams.set(name, value);
        window.history.replaceState(null, '', u.toString());
      } catch (e) { /* the view still changes */ }
    };
    page.querySelectorAll('[data-preview-device]').forEach(function (b) {
      b.addEventListener('click', function () {
        stage.setAttribute('data-device', b.getAttribute('data-preview-device'));
        page.querySelectorAll('[data-preview-device]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
        setParam('vista', b.getAttribute('data-preview-device'));
      });
    });
    page.querySelectorAll('[data-preview-scheme]').forEach(function (b) {
      b.addEventListener('click', function () {
        frame.setAttribute('data-scheme', b.getAttribute('data-preview-scheme'));
        page.querySelectorAll('[data-preview-scheme]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
        setParam('tema', b.getAttribute('data-preview-scheme'));
      });
    });
  });

  // Colour picker next to a hex field: each follows the other (the text field is what is saved; empty = not set).
  document.querySelectorAll('input[type="color"][data-color-for]').forEach(function (picker) {
    var field = document.getElementById(picker.getAttribute('data-color-for'));
    if (!field) { return; }
    picker.addEventListener('input', function () { field.value = picker.value; });
    field.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(field.value)) { picker.value = field.value.toLowerCase(); } });
  });

  // Tab key inserts two spaces in code editors.
  document.querySelectorAll('textarea.code').forEach(function (ta) {
    ta.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Tab') { return; }
      ev.preventDefault();
      var s = ta.selectionStart, e = ta.selectionEnd;
      ta.value = ta.value.substring(0, s) + '  ' + ta.value.substring(e);
      ta.selectionStart = ta.selectionEnd = s + 2;
    });
  });

  // Editor tabs.
  var tabs = document.querySelectorAll('.tabs button');
  tabs.forEach(function (b) {
    b.addEventListener('click', function () {
      tabs.forEach(function (x) { x.classList.remove('active'); });
      document.querySelectorAll('.tab-panel').forEach(function (p) { p.classList.remove('active'); });
      b.classList.add('active');
      var panel = document.getElementById(b.getAttribute('data-tab'));
      if (panel) { panel.classList.add('active'); }
    });
  });

  // Copy to clipboard.
  document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var text = btn.getAttribute('data-copy') || '';
      // A path ("/media/…") becomes a full address on this site.
      if (text.charAt(0) === '/') { try { text = new URL(text, location.href).href; } catch (e) { /* keep as is */ } }
      var done = function () { var t = btn.textContent; btn.textContent = T('Copiato'); setTimeout(function () { btn.textContent = t; }, 1500); };
      if (navigator.clipboard) { navigator.clipboard.writeText(text).then(done); }
      // A textarea keeps line breaks (an input would put a whole Markdown guide on one line).
      else { var i = document.createElement('textarea'); i.value = text; document.body.appendChild(i); i.select(); document.execCommand('copy'); i.remove(); done(); }
    });
  });

  // Auto-fill a field from another as the user types (e.g. a page's slug from its title, or a
  // snippet's key from its name), until the user edits the target directly. Opt in with
  // data-auto-source="<id of the source field>" on the field that gets filled; slashes stay (page slugs
  // may have them), the server is the final authority on what the value actually becomes.
  document.querySelectorAll('[data-auto-source]').forEach(function (target) {
    var source = document.getElementById(target.getAttribute('data-auto-source'));
    if (!source || target.getAttribute('data-auto') === '0') { return; }
    source.addEventListener('input', function () {
      if (target.getAttribute('data-touched') === '1') { return; }
      target.value = source.value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9/]+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '');
    });
    target.addEventListener('input', function () { target.setAttribute('data-touched', '1'); });
  });

  // Snippet placement: the page list means "excluded" for the whole site, "where it appears" otherwise.
  document.querySelectorAll('.placement').forEach(function (card) {
    var hint = card.querySelector('.placement-hint');
    if (!hint) { return; }
    card.querySelectorAll('input[name="placement"]').forEach(function (radio) {
      radio.addEventListener('change', function () { hint.textContent = '— ' + (radio.value === 'all' ? T('escluse') : T('dove compare')); });
    });
  });

  // Warn before leaving an edited form.
  var form = document.querySelector('form[data-dirty-guard]');
  if (form) {
    var dirty = false;
    form.addEventListener('input', function (ev) { if (!ev.target.closest('[data-no-dirty]')) { dirty = true; } });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (ev) { if (dirty) { ev.preventDefault(); ev.returnValue = ''; } });
  }

  // Sharing preview: how the link card looks with the current title, description and image.
  var preview = document.querySelector('.share-preview');
  if (preview) {
    var field = function (id) { return document.getElementById(id); };
    var img = preview.querySelector('img');
    var hint = field('og-image-hint');
    var hintText = hint ? hint.textContent : '';
    var update = function () {
      var title = field('og_title').value.trim() || (field('meta_title') && field('meta_title').value.trim()) || (field('title') && field('title').value.trim()) || preview.getAttribute('data-fallback-title');
      var desc = field('og_description').value.trim() || (field('meta_description') && field('meta_description').value.trim()) || preview.getAttribute('data-fallback-desc');
      preview.querySelector('.share-title').textContent = title || T('Titolo della pagina');
      preview.querySelector('.share-desc').textContent = desc || '';
      var opt = field('og_image_id').selectedOptions[0];
      var src = opt ? opt.getAttribute('data-src') : '';
      if (src) { img.src = src; img.hidden = false; } else { img.removeAttribute('src'); img.hidden = true; }
      preview.classList.toggle('no-image', !src);
      var w = opt ? parseInt(opt.getAttribute('data-w') || '0', 10) : 0;
      var h = opt ? parseInt(opt.getAttribute('data-h') || '0', 10) : 0;
      if (hint) {
        var small = src && w > 0 && (w < 600 || h < 315);
        hint.textContent = small ? T('Immagine piccola ({w}×{h}): i social potrebbero mostrarla in miniatura. Meglio almeno 1200×630.', { w: w, h: h }) : hintText;
        hint.classList.toggle('warn', !!small);
      }
    };
    ['og_title', 'og_description', 'og_image_id', 'meta_title', 'meta_description', 'title'].forEach(function (id) {
      var el = field(id);
      if (el) { el.addEventListener('input', update); el.addEventListener('change', update); }
    });
    update();
  }

  // JSON-LD templates: fill an empty field; on a filled one the first click asks, the second replaces.
  document.querySelectorAll('[data-jsonld-template]').forEach(function (btn) {
    var label = btn.textContent;
    var timer = null;
    btn.addEventListener('click', function () {
      var ta = document.getElementById('jsonld');
      if (!ta) { return; }
      if (ta.value.trim() !== '' && !btn.classList.contains('armed')) {
        btn.classList.add('armed');
        btn.textContent = T('Sostituire?');
        timer = setTimeout(function () { btn.classList.remove('armed'); btn.textContent = label; }, 4000);
        return;
      }
      clearTimeout(timer);
      btn.classList.remove('armed');
      btn.textContent = label;
      ta.value = btn.getAttribute('data-jsonld-template');
      ta.dispatchEvent(new Event('input', { bubbles: true }));
      ta.focus();
    });
  });

  // Fields shown only for some values of another field: data-show-if="fieldId:value1 value2".
  document.querySelectorAll('[data-show-if]').forEach(function (el) {
    var spec = el.getAttribute('data-show-if').split(':');
    var values = (spec[1] || '').split(' ');
    var sources = document.querySelectorAll('#' + spec[0] + ', input[type=radio][name="' + spec[0] + '"]');
    var current = function () {
      var checked = document.querySelector('input[type=radio][name="' + spec[0] + '"]:checked');
      if (checked) { return checked.value; }
      var field = document.getElementById(spec[0]);
      return field ? (field.type === 'checkbox' ? (field.checked ? field.value : '') : field.value) : '';
    };
    var apply = function () { el.hidden = values.indexOf(current()) === -1; };
    sources.forEach(function (s) { s.addEventListener('change', apply); });
    apply();
  });

  // SEO settings: show the parts that apply to the chosen kind of owner.
  var orgType = document.getElementById('org_type');
  if (orgType) {
    var showOrg = function () {
      document.querySelectorAll('[data-org-show]').forEach(function (el) {
        el.hidden = el.getAttribute('data-org-show').split(' ').indexOf(orgType.value) === -1;
      });
    };
    orgType.addEventListener('change', showOrg);
    showOrg();
  }

  // Strumenti, overview: search and filters over the tiles (without JavaScript every tile is shown, bar hidden).
  var toolsFilter = document.querySelector('[data-tools-filter]');
  if (toolsFilter) {
    toolsFilter.hidden = false;
    var tState = 'all', tGroup = '', tQuery = '';
    var applyTools = function () {
      var shown = 0;
      document.querySelectorAll('.tools-group').forEach(function (sec) {
        var inGroup = 0;
        sec.querySelectorAll('.tool-tile').forEach(function (tile) {
          var ok = (tState === 'all' || (tState === 'on') === (tile.getAttribute('data-on') === '1'))
            && (tGroup === '' || sec.getAttribute('data-group') === tGroup)
            && (tQuery === '' || (tile.getAttribute('data-search') || '').indexOf(tQuery) !== -1);
          tile.hidden = !ok;
          if (ok) { inGroup++; }
        });
        sec.hidden = inGroup === 0;
        shown += inGroup;
      });
      var empty = document.querySelector('.tools-empty');
      if (empty) { empty.hidden = shown !== 0; }
    };
    var press = function (buttons, chosen) { buttons.forEach(function (b) { b.setAttribute('aria-pressed', b === chosen ? 'true' : 'false'); }); };
    var stateButtons = toolsFilter.querySelectorAll('[data-tools-state]');
    stateButtons.forEach(function (b) { b.addEventListener('click', function () { tState = b.getAttribute('data-tools-state'); press(stateButtons, b); applyTools(); }); });
    var groupButtons = toolsFilter.querySelectorAll('[data-tools-group]');
    groupButtons.forEach(function (b) { b.addEventListener('click', function () { tGroup = b.getAttribute('data-tools-group'); press(groupButtons, b); applyTools(); }); });
    var q = toolsFilter.querySelector('[data-tools-q]');
    q.addEventListener('input', function () { tQuery = q.value.trim().toLowerCase(); applyTools(); });
  }

  // Strumenti, a tool's page: sections become tabs (without JavaScript they stay one under the other with their
  // headings); a dot marks the tabs with unsaved changes, and the save bar says so.
  var toolPage = document.querySelector('form.tool-page');
  if (toolPage) {
    var panes = Array.prototype.slice.call(toolPage.querySelectorAll('.tool-pane'));
    var tabButtons = [];
    var showPane = function (i) {
      panes.forEach(function (p, j) { p.hidden = j !== i; });
      tabButtons.forEach(function (b, j) { b.classList.toggle('active', j === i); b.setAttribute('aria-selected', j === i ? 'true' : 'false'); b.tabIndex = j === i ? 0 : -1; });
    };
    if (panes.length > 1) {
      var bar = document.createElement('div');
      bar.className = 'tabs tool-tabs';
      bar.setAttribute('role', 'tablist');
      bar.setAttribute('aria-label', T('Sezioni dello strumento'));
      panes.forEach(function (p, i) {
        p.id = p.id || ('pane-' + i);
        p.setAttribute('role', 'tabpanel');
        var b = document.createElement('button');
        b.type = 'button';
        b.setAttribute('role', 'tab');
        b.setAttribute('aria-controls', p.id);
        b.textContent = p.getAttribute('data-tab-label') || T('Sezione {n}', { n: i + 1 });
        b.addEventListener('click', function () { showPane(i); });
        b.addEventListener('keydown', function (ev) {
          var d = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
          if (d) { ev.preventDefault(); var n = (i + d + panes.length) % panes.length; showPane(n); tabButtons[n].focus(); }
        });
        tabButtons.push(b);
        bar.appendChild(b);
      });
      panes[0].parentNode.insertBefore(bar, panes[0]);
      toolPage.classList.add('has-tabs');
      // Open the tab with an invalid field, or the one holding the element named in the address (#…).
      var start = 0;
      var target = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
      panes.forEach(function (p, i) { if (target && p.contains(target)) { start = i; } });
      showPane(start);
      toolPage.addEventListener('invalid', function (ev) {
        panes.forEach(function (p, i) { if (p.contains(ev.target)) { showPane(i); tabButtons[i].classList.add('has-error'); } });
      }, true);
    }
    var dirtyNote = toolPage.querySelector('.tool-dirty');
    var markDirty = function (ev) {
      if (ev.target.closest('[data-no-dirty]')) { return; }
      if (dirtyNote) { dirtyNote.hidden = false; }
      panes.forEach(function (p, i) { if (tabButtons[i] && p.contains(ev.target)) { tabButtons[i].classList.add('is-dirty'); } });
    };
    toolPage.addEventListener('input', markDirty);
    toolPage.addEventListener('change', markDirty);

    // Live preview: the form, as it is now, is sent to the preview address with the frame as its target (the
    // response is sandboxed and only this panel may frame it). Nothing is saved; the address bar does not move.
    var pv = toolPage.querySelector('.tool-preview');
    if (pv) {
      var frame = pv.querySelector('iframe');
      var box = pv.querySelector('.tool-preview-frame');
      var device = 'desktop';
      var fit = function () {
        var w = device === 'phone' ? 390 : 1280;
        var scale = Math.min(1, box.clientWidth / w);
        // The whole preview fits in the window above the save bar: a phone as tall as there is room for.
        var room = window.innerHeight - Math.max(16, box.getBoundingClientRect().top) - 110;
        var h = device === 'phone' ? Math.max(420, Math.min(760, Math.floor(room / scale))) : 800;
        frame.style.width = w + 'px';
        frame.style.height = h + 'px';
        frame.style.transform = 'scale(' + scale + ')';
        box.style.height = Math.round(h * scale) + 'px';
      };
      var refresh = function () {
        var action = toolPage.getAttribute('action'), target = toolPage.getAttribute('target');
        toolPage.setAttribute('action', pv.getAttribute('data-preview-url'));
        toolPage.setAttribute('target', frame.name);
        toolPage.noValidate = true;
        HTMLFormElement.prototype.submit.call(toolPage);
        toolPage.setAttribute('action', action);
        if (target === null) { toolPage.removeAttribute('target'); } else { toolPage.setAttribute('target', target); }
        toolPage.noValidate = false;
      };
      var timer = null;
      var later = function () { clearTimeout(timer); timer = setTimeout(refresh, 500); };
      toolPage.addEventListener('input', later);
      toolPage.addEventListener('change', later);
      var devButtons = pv.querySelectorAll('[data-preview-device]');
      devButtons.forEach(function (b) {
        b.addEventListener('click', function () {
          device = b.getAttribute('data-preview-device');
          devButtons.forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
          fit();
        });
      });
      window.addEventListener('resize', fit);
      fit();
      refresh();
    }
  }

  // Live preview in the page and snippet editors: the editor's form, as it is now, is sent to the preview address
  // with a frame as its target. The answer is sandboxed and only this panel may frame it; nothing is saved and the
  // address bar does not move. The frame is made anew for every refresh: the previewed code may rename its own
  // window, and a form aimed at a name no frame has any more would open a new tab instead. "Apri in una finestra"
  // opens a panel page (/admin/live-window) holding its own frame, refreshed from here the same way. The previewed
  // page tells its scroll position (postMessage to the panel's origin), sent back with the next refresh.
  document.querySelectorAll('[data-live-preview]').forEach(function (pv) {
    var form = pv.closest('form');
    var split = pv.closest('[data-live-split]');
    var box = pv.querySelector('[data-live-frame]');
    var auto = pv.querySelector('[data-live-auto]');
    var toggle = pv.querySelector('[data-live-toggle]');
    var divider = split ? split.querySelector('[data-live-divider]') : null;
    var frame = box ? box.querySelector('iframe') : null;
    if (!form || !split || !frame || !box || !auto || !toggle) { return; }
    var memory = function (key, value) {
      try {
        if (value === undefined) { return localStorage.getItem('aktora-live-' + key); }
        localStorage.setItem('aktora-live-' + key, value);
      } catch (e) { /* private mode: nothing remembered */ }
      return null;
    };
    var wide = window.matchMedia('(min-width: 1500px)');
    var widths = { desktop: 1280, tablet: 768, phone: 390 };
    var device = widths[memory('device') || ''] ? memory('device') : 'desktop';
    var open = memory('open') === '1';
    var name = pv.getAttribute('data-live-name');
    var win = null;
    var winFrame = null;
    var scroll = { frame: 0, window: 0 };
    var loaded = false;
    auto.checked = memory('auto') !== '0';
    var visible = function () { return wide.matches || open; };
    // A new frame in place of the old one (in this page or in the preview window), same name and sandbox.
    var fresh = function (holder, old, frameName) {
      var doc = holder.ownerDocument;
      var f = doc.createElement('iframe');
      f.name = frameName;
      f.title = T('Anteprima con le modifiche non salvate');
      f.setAttribute('sandbox', 'allow-scripts');
      if (old && old.parentNode === holder) { holder.replaceChild(f, old); } else { holder.appendChild(f); }
      return f;
    };
    var fit = function () {
      if (!visible()) { return; }
      var w = widths[device];
      var room = box.clientWidth;
      var scale = Math.min(1, room / w);
      frame.style.width = w + 'px';
      frame.style.height = Math.ceil(box.clientHeight / scale) + 'px';
      frame.style.transform = 'scale(' + scale + ')';
      frame.style.left = Math.max(0, Math.floor((room - w * scale) / 2)) + 'px';
    };
    var send = function (target, y) {
      var action = form.getAttribute('action'), before = form.getAttribute('target');
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = '_preview_scroll';
      input.value = String(y || 0);
      form.appendChild(input);
      // The page password (Pagine protette) is never sent with a preview.
      var secret = form.querySelector('input[name="access_password"]');
      var wasDisabled = secret ? secret.disabled : false;
      if (secret) { secret.disabled = true; }
      form.setAttribute('action', pv.getAttribute('data-preview-url'));
      form.setAttribute('target', target);
      HTMLFormElement.prototype.submit.call(form);
      form.setAttribute('action', action);
      if (before === null) { form.removeAttribute('target'); } else { form.setAttribute('target', before); }
      if (secret) { secret.disabled = wasDisabled; }
      input.remove();
    };
    var windowHolder = function () {
      if (!win || win.closed) { return null; }
      try { return win.document.querySelector('[data-live-window-frame]'); } catch (e) { return null; }
    };
    var refreshWindow = function () {
      var holder = windowHolder();
      if (!holder) { return; }
      winFrame = fresh(holder, winFrame, name + '-window');
      send(winFrame.name, scroll.window);
    };
    var refresh = function () {
      if (visible()) { frame = fresh(box, frame, name); fit(); send(frame.name, scroll.frame); loaded = true; }
      refreshWindow();
    };
    var timer = null;
    var later = function (ev) {
      if (!auto.checked || (ev && ev.target && pv.contains(ev.target))) { return; }
      clearTimeout(timer);
      timer = setTimeout(refresh, 800);
    };
    form.addEventListener('input', later);
    form.addEventListener('change', later);
    // ⌘↵ / Ctrl+Enter refreshes now (before the code editor sees the keys).
    form.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' && (ev.metaKey || ev.ctrlKey)) { ev.preventDefault(); ev.stopPropagation(); refresh(); }
    }, true);
    window.addEventListener('message', function (ev) {
      var d = ev.data;
      if (!d || d.aktoraPreview !== 1) { return; }
      var y = Math.max(0, Math.min(1000000, Math.round(Number(d.y)) || 0));
      if (ev.source === frame.contentWindow) { scroll.frame = y; }
      else if (win && ev.source === win && ev.origin === location.origin) { scroll.window = y; }
    });
    auto.addEventListener('change', function () { memory('auto', auto.checked ? '1' : '0'); if (auto.checked) { refresh(); } });
    pv.querySelector('[data-live-refresh]').addEventListener('click', refresh);
    // The preview window tells when it is ready (it is a page of this panel, same origin), then gets its first view.
    window.aktoraLiveWindowReady = function (w) { if (w === win) { winFrame = null; refreshWindow(); } };
    pv.querySelector('[data-live-window]').addEventListener('click', function () {
      if (win && !win.closed) { win.focus(); refreshWindow(); return; }
      win = window.open(pv.getAttribute('data-live-window-url'), name + '-tab');
    });
    var devices = pv.querySelectorAll('[data-live-device]');
    var showDevice = function () { devices.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-live-device') === device ? 'true' : 'false'); }); };
    devices.forEach(function (b) {
      b.addEventListener('click', function () { device = b.getAttribute('data-live-device'); memory('device', device); showDevice(); fit(); });
    });
    var showOpen = function () {
      pv.classList.toggle('is-open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      toggle.textContent = open ? T('Nascondi l\'anteprima') : T('Mostra l\'anteprima');
    };
    toggle.addEventListener('click', function () {
      open = !open;
      memory('open', open ? '1' : '0');
      showOpen();
      if (open && !loaded) { refresh(); } else { fit(); }
    });
    // The divider: drag it, or use the arrow keys; the share is remembered.
    var share = parseFloat(memory('split') || '0.5');
    var setShare = function (r) {
      share = Math.min(0.75, Math.max(0.25, r));
      split.style.setProperty('--live-code', share + 'fr');
      split.style.setProperty('--live-view', (1 - share) + 'fr');
      fit();
    };
    if (divider) {
      divider.addEventListener('pointerdown', function (ev) {
        divider.setPointerCapture(ev.pointerId);
        split.classList.add('is-dragging');
      });
      divider.addEventListener('pointermove', function (ev) {
        if (!split.classList.contains('is-dragging')) { return; }
        var r = split.getBoundingClientRect();
        setShare((ev.clientX - r.left) / r.width);
      });
      var stop = function () { if (split.classList.contains('is-dragging')) { split.classList.remove('is-dragging'); memory('split', String(share)); } };
      divider.addEventListener('pointerup', stop);
      divider.addEventListener('pointercancel', stop);
      divider.addEventListener('keydown', function (ev) {
        if (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight') { return; }
        ev.preventDefault();
        setShare(share + (ev.key === 'ArrowLeft' ? -0.05 : 0.05));
        memory('split', String(share));
      });
    }
    var onWide = function () { if (visible() && !loaded) { refresh(); } else { fit(); } };
    if (wide.addEventListener) { wide.addEventListener('change', onWide); }
    window.addEventListener('resize', fit);
    setShare(share);
    showDevice();
    showOpen();
    if (visible()) { refresh(); }
  });

  // The preview window (/admin/live-window): tells the editor that opened it that it is ready, and passes on to it
  // the scroll position its frame reports (only from the frame the editor put here, only to this origin).
  var liveWindow = document.querySelector('[data-live-window-page]');
  if (liveWindow) {
    var holder = liveWindow.querySelector('[data-live-window-frame]');
    window.addEventListener('message', function (ev) {
      var inner = holder ? holder.querySelector('iframe') : null;
      var d = ev.data;
      if (!inner || ev.source !== inner.contentWindow || !d || d.aktoraPreview !== 1 || !window.opener) { return; }
      window.opener.postMessage({ aktoraPreview: 1, y: Number(d.y) || 0 }, location.origin);
    });
    try {
      if (window.opener && typeof window.opener.aktoraLiveWindowReady === 'function') { window.opener.aktoraLiveWindowReady(window); }
    } catch (e) { /* opened some other way: it just waits */ }
  }

  // Profile → "Aspetto del pannello": the page takes the new look at once and the choice is saved in the background
  // (without JavaScript the form's own button saves it). The code editors follow through the "aktora:appearance" event.
  var looks = document.querySelector('[data-appearance-form]');
  if (looks) {
    looks.addEventListener('change', function () {
      var theme = looks.querySelector('input[name=theme]:checked');
      var appearance = looks.querySelector('input[name=appearance]:checked');
      if (!theme || !appearance) { return; }
      document.documentElement.setAttribute('data-theme', theme.value);
      document.documentElement.setAttribute('data-appearance', appearance.value);
      document.dispatchEvent(new CustomEvent('aktora:appearance'));
      fetch(looks.getAttribute('action'), { method: 'POST', body: new FormData(looks), credentials: 'same-origin', headers: { 'X-Aktora-Step': '1' } });
    });
  }

  // Updates: run the steps one after another. After the swap the page holds the way back (rescue script, its secret
  // only in memory) and uses it when the new version fails the check or answers with a server error. Closing the
  // page loses the secret: the update page then offers "Torna alla versione precedente", which makes a new one.
  (function updates() {
    var rescueInfo = null;
    function say(box, text, isError) {
      var el = box.querySelector('[data-update-message]');
      if (el) { el.textContent = text; el.className = isError ? 'flash flash-error' : 'help'; }
    }
    function rescue(box, r) {
      say(box, T('Ritorno alla versione precedente: rimetto il codice…'));
      var post = function (phase) {
        var body = new FormData();
        body.append('secret', r.secret);
        body.append('phase', phase);
        return fetch(r.url, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (res) {
          return res.json().catch(function () { return { ok: false, message: T('Risposta non valida.') }; });
        });
      };
      post('code').then(function (a) {
        if (!a.ok) { throw new Error(a.message || T('Non è stato possibile rimettere il codice precedente.')); }
        say(box, T('Ritorno alla versione precedente: rimetto il database…'));
        return post('db');
      }).then(function (b) {
        say(box, b.message || T('Fatto.'), !b.ok);
        setTimeout(function () { location.href = box.getAttribute('data-update-page') || location.href; }, 2500);
      }).catch(function (err) {
        say(box, T('{error} Ricarica la pagina e usa "Torna alla versione precedente", oppure ricarica la versione precedente via FTP.', { error: err.message }), true);
      });
    }

    var manualBox = document.querySelector('[data-update-rescue]');
    if (manualBox) {
      rescue(manualBox, { url: manualBox.getAttribute('data-update-rescue'), secret: manualBox.getAttribute('data-update-secret') });
      return;
    }
    var box = document.querySelector('[data-update-step]');
    if (!box) { return; }
    var manual = box.querySelector('[data-update-manual]');
    if (manual) { manual.hidden = true; }
    var token = manual ? manual.querySelector('input[name=_token]').value : '';
    var failures = 0;
    function mark(step, cls) {
      var seen = false;
      box.querySelectorAll('[data-step]').forEach(function (li) {
        if (li.getAttribute('data-step') === step) { seen = true; li.className = cls; return; }
        if (!seen) { li.className = 'is-done'; }
      });
    }
    function serverError() {
      if (++failures < 3) { setTimeout(next, 3000); return; }
      if (rescueInfo) { rescue(box, rescueInfo); } else { say(box, T('Il server non risponde: ricarica la pagina.'), true); }
    }
    function next() {
      var body = new FormData();
      body.append('_token', token);
      fetch(box.getAttribute('data-update-step'), { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Aktora-Step': '1' } })
        .then(function (res) {
          return res.json().then(function (data) { return data; }, function () { return { status: res.status >= 500 || res.ok ? 'broken' : 'stop' }; });
        })
        .then(function (data) {
          if (data.rescue && data.rescue.url) { rescueInfo = data.rescue; }
          switch (data.status) {
            case 'running': failures = 0; mark(data.step, 'is-current'); next(); return;
            case 'wait': setTimeout(next, 2000); return;
            case 'done':
              box.querySelectorAll('[data-step]').forEach(function (li) { li.className = 'is-done'; });
              say(box, data.message);
              setTimeout(function () { location.href = box.getAttribute('data-update-page') || location.href; }, 1500);
              return;
            case 'failed': mark(data.step, 'is-failed'); say(box, data.message, true); setTimeout(function () { location.reload(); }, 2500); return;
            case 'rescue':
              say(box, data.message, true);
              if (rescueInfo) { rescue(box, rescueInfo); } else { setTimeout(function () { location.reload(); }, 2500); }
              return;
            case 'reauth':
            case 'login': say(box, data.message, true); if (manual) { manual.hidden = false; } return;
            case 'broken': serverError(); return;
            default: location.reload();
          }
        })
        .catch(serverError);
    }
    next();
  })();

  // Media folders: a file row dragged onto a folder of the tree moves it there
  // (with the other ticked files when it is ticked too), through the hidden #media-drop form.
  var dropForm = document.getElementById('media-drop');
  if (dropForm) {
    var dragged = [];
    document.querySelectorAll('tr[data-media-id]').forEach(function (row) {
      row.addEventListener('dragstart', function (ev) {
        var own = row.querySelector('input[type=checkbox]');
        dragged = own && own.checked
          ? Array.prototype.map.call(document.querySelectorAll('input[type=checkbox][form="media-move"]:checked'), function (b) { return b.value; })
          : [row.getAttribute('data-media-id')];
        ev.dataTransfer.effectAllowed = 'move';
        ev.dataTransfer.setData('text/plain', dragged.join(','));
        document.body.classList.add('is-dragging-media');
      });
      row.addEventListener('dragend', function () { document.body.classList.remove('is-dragging-media'); });
    });
    document.querySelectorAll('[data-folder-drop]').forEach(function (target) {
      target.addEventListener('dragover', function (ev) { if (dragged.length) { ev.preventDefault(); ev.dataTransfer.dropEffect = 'move'; target.classList.add('is-drop'); } });
      target.addEventListener('dragleave', function () { target.classList.remove('is-drop'); });
      target.addEventListener('drop', function (ev) {
        ev.preventDefault();
        target.classList.remove('is-drop');
        if (!dragged.length) { return; }
        dropForm.querySelector('input[name=folder_id]').value = target.getAttribute('data-folder-drop');
        dragged.forEach(function (id) {
          var input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'ids[]';
          input.value = id;
          dropForm.appendChild(input);
        });
        dropForm.submit();
      });
    });
  }

  // Passkeys (WebAuthn): adding one, signing in with one (also offered by the browser in the user name field), and
  // confirming the password with one. The server gives the options with binary fields in base64url and checks
  // everything; this only carries the bytes between it and the browser.
  (function passkeys() {
    if (!window.PublicKeyCredential || !navigator.credentials) { return; }
    var toBytes = function (b64) {
      var s = atob(b64.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64.length + 3) % 4));
      var out = new Uint8Array(s.length);
      for (var i = 0; i < s.length; i++) { out[i] = s.charCodeAt(i); }
      return out.buffer;
    };
    var toB64 = function (buf) {
      var bytes = new Uint8Array(buf), s = '';
      for (var i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
      return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    };
    var post = function (url, token, fields) {
      var body = new FormData();
      body.append('_token', token);
      Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
      return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Aktora-Step': '1' } }).then(function (res) {
        return res.json().catch(function () { return { error: T('Risposta non valida del server.') }; });
      });
    };
    var say = function (box, text) {
      var el = box.querySelector('[data-passkey-message]') || (box.parentNode && box.parentNode.querySelector('[data-passkey-message]'));
      if (el) { el.textContent = text; el.hidden = !text; }
    };
    var why = function (err) {
      if (err && err.name === 'InvalidStateError') { return T('Su questo dispositivo c\'è già una passkey per il tuo account.'); }
      if (err && err.name === 'NotAllowedError') { return T('Operazione annullata o scaduta.'); }
      if (err && err.name === 'AbortError') { return ''; }
      return (err && err.message) || T('Operazione non riuscita.');
    };
    var serverError = function (data) {
      if (data && data.status === 'reauth') { return T('Per aggiungere una passkey conferma prima la password: ricarica la pagina.'); }
      return (data && (data.error || data.message)) || T('Operazione non riuscita.');
    };
    var requestOptions = function (o) {
      return {
        challenge: toBytes(o.challenge), rpId: o.rpId, timeout: o.timeout, userVerification: o.userVerification,
        allowCredentials: (o.allowCredentials || []).map(function (c) { return { type: c.type, id: toBytes(c.id) }; })
      };
    };
    var assertion = function (cred) {
      return {
        id: toB64(cred.rawId),
        clientDataJSON: toB64(cred.response.clientDataJSON),
        authenticatorData: toB64(cred.response.authenticatorData),
        signature: toB64(cred.response.signature),
        userHandle: cred.response.userHandle ? toB64(cred.response.userHandle) : ''
      };
    };

    // Adding a passkey.
    document.querySelectorAll('[data-passkey-create]').forEach(function (box) {
      var button = box.querySelector('[data-passkey-start]');
      var name = box.querySelector('input');
      var token = box.getAttribute('data-token');
      if (!button) { return; }
      button.addEventListener('click', function () {
        button.disabled = true;
        say(box, '');
        post(box.getAttribute('data-options'), token).then(function (data) {
          if (!data.options) { throw new Error(serverError(data)); }
          var o = data.options;
          return navigator.credentials.create({ publicKey: {
            challenge: toBytes(o.challenge), rp: o.rp, timeout: o.timeout, attestation: o.attestation,
            user: { id: toBytes(o.user.id), name: o.user.name, displayName: o.user.displayName },
            pubKeyCredParams: o.pubKeyCredParams, authenticatorSelection: o.authenticatorSelection,
            excludeCredentials: (o.excludeCredentials || []).map(function (c) { return { type: c.type, id: toBytes(c.id) }; })
          } });
        }).then(function (cred) {
          return post(box.getAttribute('data-url'), token, {
            clientDataJSON: toB64(cred.response.clientDataJSON),
            attestationObject: toB64(cred.response.attestationObject),
            name: name ? name.value : ''
          });
        }).then(function (data) {
          if (data.ok) {
            // Back to the same page (the Profile): only the anchor would change, so reload to show the new passkey.
            var to = new URL(data.redirect || location.href, location.href);
            if (to.pathname === location.pathname) { location.hash = to.hash; location.reload(); } else { location.href = to.href; }
            return;
          }
          throw new Error(serverError(data));
        }).catch(function (err) { say(box, why(err)); button.disabled = false; });
      });
    });

    // Signing in and confirming: the same ceremony, two addresses.
    var getFlow = function (button, conditional) {
      var token = button.getAttribute('data-token');
      return post(button.getAttribute('data-options'), token).then(function (data) {
        if (!data.options) { throw new Error(serverError(data)); }
        var req = { publicKey: requestOptions(data.options) };
        if (conditional) { req.mediation = 'conditional'; req.signal = conditional.signal; }
        return navigator.credentials.get(req);
      }).then(function (cred) {
        return post(button.getAttribute('data-url'), token, assertion(cred));
      }).then(function (data) {
        if (data.ok) { location.href = data.redirect || '/admin'; return; }
        throw new Error(serverError(data));
      });
    };
    document.querySelectorAll('[data-passkey-login], [data-passkey-confirm]').forEach(function (button) {
      button.hidden = false;
      var waiting = null;
      button.addEventListener('click', function () {
        if (waiting) { waiting.abort(); waiting = null; }
        button.disabled = true;
        say(button, '');
        getFlow(button, null).catch(function (err) { say(button, why(err)); button.disabled = false; });
      });
      // On the sign-in page the browser may also offer the passkeys in the user name field (autofill).
      if (button.hasAttribute('data-passkey-login') && PublicKeyCredential.isConditionalMediationAvailable) {
        PublicKeyCredential.isConditionalMediationAvailable().then(function (ok) {
          if (!ok) { return; }
          waiting = new AbortController();
          getFlow(button, waiting).catch(function (err) { var t = why(err); if (t && t !== T('Operazione annullata o scaduta.')) { say(button, t); } });
        });
      }
    });
  })();

  // Read-only addresses to copy (cron): a click selects the whole value.
  document.querySelectorAll('input[data-select-all]').forEach(function (input) {
    input.addEventListener('focus', function () { input.select(); });
  });

  // Glass menu: while more entries sit below the visible ones the sidebar gets .has-more (an arrow and a fade); the
  // arrow scrolls on.
  var sideNav = document.querySelector('.sidebar nav');
  var navMore = document.querySelector('.sidebar .nav-more');
  if (sideNav && navMore) {
    var markMore = function () {
      sideNav.parentNode.classList.toggle('has-more', sideNav.scrollHeight - sideNav.scrollTop - sideNav.clientHeight > 4);
    };
    sideNav.addEventListener('scroll', markMore, { passive: true });
    window.addEventListener('resize', markMore);
    navMore.addEventListener('click', function () { sideNav.scrollBy({ top: sideNav.clientHeight * 0.6, behavior: 'smooth' }); });
    markMore();
  }

  // Phone menu: the "Menu" button opens every entry, by group; Escape, a tap outside or a choice closes it.
  var navToggle = document.querySelector('.sidebar .nav-toggle');
  if (navToggle && sideNav) {
    var sidebar = navToggle.parentNode;
    var setNav = function (open) {
      sidebar.classList.toggle('nav-open', open);
      navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    navToggle.addEventListener('click', function () { setNav(!sidebar.classList.contains('nav-open')); });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && sidebar.classList.contains('nav-open')) { setNav(false); navToggle.focus(); }
    });
    document.addEventListener('click', function (ev) {
      if (sidebar.classList.contains('nav-open') && !sidebar.contains(ev.target)) { setNav(false); }
    });
    sideNav.addEventListener('click', function (ev) { if (ev.target.closest('a')) { setNav(false); } });
  }

  // On a phone the long settings of an editor start closed (the code comes first); on a computer they stay open.
  if (window.matchMedia && window.matchMedia('(max-width: 760px)').matches) {
    document.querySelectorAll('details[data-mobile-closed]').forEach(function (d) { d.open = false; });
  }

  // Tables read as cards on a phone: each cell gets the name of its column (from the header), shown beside it.
  document.querySelectorAll('.content table').forEach(function (table) {
    var heads = table.querySelectorAll('thead th');
    if (!heads.length || table.classList.contains('diff') || table.closest('.no-stack')) { return; }
    table.classList.add('stack');
    table.querySelectorAll('tbody tr').forEach(function (tr) {
      Array.prototype.forEach.call(tr.children, function (cell, i) {
        var label = heads[i] ? heads[i].textContent.trim() : '';
        if (label && !cell.hasAttribute('data-label')) { cell.setAttribute('data-label', label); }
      });
    });
  });

  // Siti collegati: while the list is being read from the server (after the response), look again shortly;
  // at most five times in a row, so a server that does not answer does not keep the page reloading.
  if (document.querySelector('[data-hub-reading]')) {
    var tries = 0;
    try { tries = parseInt(sessionStorage.getItem('aktora-hub-reload') || '0', 10); } catch (e) {}
    if (tries < 5) {
      try { sessionStorage.setItem('aktora-hub-reload', String(tries + 1)); } catch (e) {}
      setTimeout(function () { location.reload(); }, 3000);
    }
  } else {
    try { sessionStorage.removeItem('aktora-hub-reload'); } catch (e) {}
  }

  // Login mascot: it covers its eyes while a password field has the focus.
  var mascot = document.querySelector('.auth-mascot');
  if (mascot) {
    document.querySelectorAll('input[type="password"]').forEach(function (pw) {
      pw.addEventListener('focus', function () { mascot.classList.add('is-shy'); });
      pw.addEventListener('blur', function () { mascot.classList.remove('is-shy'); });
    });
  }

  // Ctrl/Cmd+S saves the page editor.
  document.addEventListener('keydown', function (ev) {
    if ((ev.metaKey || ev.ctrlKey) && ev.key === 's' && form) { ev.preventDefault(); form.requestSubmit(); }
  });
})();
