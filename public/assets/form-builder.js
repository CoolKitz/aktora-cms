/*
 * Visual editor for form fields. The source of truth is the JSON textarea #fields (submitted with the form and
 * validated by the server, FormFields::parse); this editor reads it, lets people add, edit, reorder and remove
 * fields, and writes it back on every change. User text only ever goes through textContent / value.
 */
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

  var root = document.querySelector('[data-form-builder]');
  var area = document.getElementById('fields');
  if (!root || !area) { return; }

  // Labels of new fields go to the public form: in the site's main language (data-field-defaults, empty when it
  // is Italian), not in the panel's.
  var SITE = (function () { try { return JSON.parse(root.getAttribute('data-field-defaults') || '{}') || {}; } catch (e) { return {}; } })();
  function S(it, vars) {
    var s = Object.prototype.hasOwnProperty.call(SITE, it) ? SITE[it] : it;
    if (vars) { Object.keys(vars).forEach(function (k) { s = s.split('{' + k + '}').join(String(vars[k])); }); }
    return s;
  }

  var TYPES = {
    text: { label: T('Testo breve'), title: S('Nuovo campo') },
    email: { label: T('Email'), title: S('Email') },
    tel: { label: T('Telefono'), title: S('Telefono') },
    number: { label: T('Numero'), title: S('Numero') },
    date: { label: T('Data'), title: S('Data') },
    textarea: { label: T('Testo lungo'), title: S('Messaggio') },
    select: { label: T('Menu a tendina'), title: S('Scegli'), choices: true },
    radio: { label: T('Scelta singola'), title: S('Scegli'), choices: true },
    checkbox: { label: T('Casella di spunta'), title: S('Accetto la privacy policy') },
    hidden: { label: T('Campo nascosto'), title: S('Origine') }
  };
  var TEXTY = ['text', 'email', 'tel', 'number', 'textarea'];
  var list = root.querySelector('.fb-list');
  var empty = root.querySelector('.fb-empty');
  var errorBox = root.querySelector('.fb-error');
  var fields = [];
  var open = [];          // field objects whose details are expanded
  var touchedName = [];   // field objects whose technical name was edited by hand
  var dragFrom = -1;

  function el(tag, attrs, text) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'class') { node.className = attrs[k]; } else { node.setAttribute(k, attrs[k]); }
    });
    if (text !== undefined) { node.textContent = text; }
    return node;
  }

  function slugify(text) {
    var s = String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
      .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 50);
    if (!/^[a-z]/.test(s)) { s = 'campo' + (s ? '_' + s : ''); }
    return s;
  }

  function uniqueName(base, self) {
    var name = base, n = 2;
    var taken = function (candidate) { return fields.some(function (f) { return f !== self && f.name === candidate; }); };
    while (taken(name)) { name = base.slice(0, 55) + '_' + n++; }
    return name;
  }

  // Only the keys the server understands, for the field's type.
  function clean(f) {
    var out = { name: f.name, label: f.label || '', type: f.type };
    if (f.type !== 'hidden') { out.required = !!f.required; }
    if (TEXTY.indexOf(f.type) !== -1) {
      if (f.placeholder) { out.placeholder = f.placeholder; }
      if (f.max) { out.max = parseInt(f.max, 10) || undefined; }
    }
    if (TYPES[f.type] && TYPES[f.type].choices) { out.options = (f.options || []).filter(function (o) { return String(o).trim() !== ''; }); }
    if (f.type !== 'hidden' && f.help) { out.help = f.help; }
    if (f.type !== 'hidden' && f.type !== 'textarea' && f.width === 'half') { out.width = 'half'; }
    if (f.type === 'email' && f.reply_to) { out.reply_to = true; }
    if (f.type === 'hidden') { out.value = f.value || ''; }
    return out;
  }

  function sync() {
    area.value = JSON.stringify(fields.map(clean), null, 2);
    area.dispatchEvent(new Event('input', { bubbles: true })); // lets the "unsaved changes" guard know
    empty.hidden = fields.length > 0;
  }

  function load() {
    var parsed;
    try { parsed = JSON.parse(area.value || '[]'); } catch (e) {
      errorBox.textContent = T('Il JSON dei campi non è valido: correggilo nella sezione "Modifica come JSON" e premi "Applica".');
      errorBox.hidden = false;
      return;
    }
    errorBox.hidden = true;
    fields = (Array.isArray(parsed) ? parsed : []).filter(function (f) { return f && typeof f === 'object'; }).map(function (f) {
      var copy = {};
      Object.keys(f).forEach(function (k) { copy[k] = f[k]; });
      if (!TYPES[copy.type]) { copy.type = 'text'; }
      if (!Array.isArray(copy.options)) { copy.options = []; }
      return copy;
    });
    open = [];
    touchedName = fields.slice(); // existing names stay as they are (submissions are stored under them)
    render();
    empty.hidden = fields.length > 0;
  }

  function move(from, to) {
    if (to < 0 || to >= fields.length || from === to) { return; }
    var item = fields.splice(from, 1)[0];
    fields.splice(to, 0, item);
    sync();
    render();
  }

  function input(labelText, attrs, value, onInput, help) {
    var wrap = el('div', { class: 'fb-input' });
    var id = 'fb-' + Math.random().toString(36).slice(2, 9);
    wrap.appendChild(el('label', { for: id }, labelText));
    var tag = attrs.multiline ? 'textarea' : (attrs.options ? 'select' : 'input');
    var node = el(tag, { id: id });
    if (attrs.options) {
      attrs.options.forEach(function (o) {
        var opt = el('option', { value: o[0] }, o[1]);
        if (o[0] === value) { opt.selected = true; }
        node.appendChild(opt);
      });
    } else {
      if (!attrs.multiline) { node.type = attrs.type || 'text'; }
      if (attrs.max) { node.maxLength = attrs.max; }
      if (attrs.placeholder) { node.placeholder = attrs.placeholder; }
      if (attrs.rows) { node.rows = attrs.rows; }
      node.value = value === undefined || value === null ? '' : value;
    }
    node.addEventListener(attrs.options ? 'change' : 'input', function () { onInput(node.value, node); });
    wrap.appendChild(node);
    if (help) { wrap.appendChild(el('small', { class: 'help' }, help)); }
    return wrap;
  }

  function check(labelText, checked, onChange) {
    var label = el('label', { class: 'check' });
    var box = el('input', { type: 'checkbox' });
    box.checked = !!checked;
    box.addEventListener('change', function () { onChange(box.checked); });
    label.appendChild(box);
    label.appendChild(el('span', {}, ' ' + labelText));
    return label;
  }

  function card(f, i) {
    var li = el('li', { class: 'fb-item' + (open.indexOf(f) !== -1 ? ' is-open' : '') });
    var head = el('div', { class: 'fb-head' });
    var handle = el('span', { class: 'fb-handle', title: T('Trascina per spostare'), 'aria-hidden': 'true' }, '⠿');
    var toggle = el('button', { type: 'button', class: 'fb-title', 'aria-expanded': open.indexOf(f) !== -1 ? 'true' : 'false' });
    var titleText = el('span', { class: 'fb-title-text' }, f.label || T('(senza etichetta)'));
    toggle.appendChild(titleText);
    if (f.required) { toggle.appendChild(el('span', { class: 'fb-req', title: T('Obbligatorio') }, '*')); }
    toggle.appendChild(el('span', { class: 'badge' }, TYPES[f.type].label));
    if (f.width === 'half' && f.type !== 'textarea' && f.type !== 'hidden') { toggle.appendChild(el('span', { class: 'badge' }, T('metà riga'))); }
    toggle.addEventListener('click', function () {
      var at = open.indexOf(f);
      if (at === -1) { open.push(f); } else { open.splice(at, 1); }
      render();
    });
    var actions = el('div', { class: 'fb-actions' });
    var btn = function (text, label, fn, disabled) {
      var b = el('button', { type: 'button', class: 'btn btn-ghost btn-sm', title: label, 'aria-label': label + ': ' + (f.label || f.name) }, text);
      b.disabled = !!disabled;
      b.addEventListener('click', fn);
      actions.appendChild(b);
    };
    btn('↑', T('Sposta su'), function () { move(i, i - 1); }, i === 0);
    btn('↓', T('Sposta giù'), function () { move(i, i + 1); }, i === fields.length - 1);
    btn('⧉', T('Duplica'), function () {
      var copy = JSON.parse(JSON.stringify(clean(f)));
      copy.options = copy.options || [];
      copy.name = uniqueName(copy.name, null);
      copy.label = S('{label} (copia)', { label: copy.label || '' });
      fields.splice(i + 1, 0, copy);
      open.push(copy);
      sync();
      render();
    });
    var del = el('button', { type: 'button', class: 'btn btn-danger btn-sm', 'aria-label': T('Elimina: {field}', { field: f.label || f.name }) }, T('Elimina'));
    var armed = false;
    del.addEventListener('click', function () {
      if (!armed) { armed = true; del.classList.add('armed'); del.textContent = T('Eliminare?'); setTimeout(function () { armed = false; del.classList.remove('armed'); del.textContent = T('Elimina'); }, 4000); return; }
      fields.splice(i, 1);
      sync();
      render();
    });
    actions.appendChild(del);
    head.appendChild(handle);
    head.appendChild(toggle);
    head.appendChild(actions);
    li.appendChild(head);

    // Drag and drop, started from the handle only (so text in the inputs stays selectable).
    handle.addEventListener('mousedown', function () { li.draggable = true; });
    li.addEventListener('dragstart', function (ev) { dragFrom = i; li.classList.add('is-dragging'); ev.dataTransfer.effectAllowed = 'move'; ev.dataTransfer.setData('text/plain', String(i)); });
    li.addEventListener('dragend', function () { li.draggable = false; li.classList.remove('is-dragging'); dragFrom = -1; clearDrop(); });
    li.addEventListener('dragover', function (ev) { if (dragFrom === -1) { return; } ev.preventDefault(); clearDrop(); li.classList.add(dragFrom < i ? 'drop-after' : 'drop-before'); });
    li.addEventListener('drop', function (ev) { ev.preventDefault(); if (dragFrom !== -1) { move(dragFrom, i); } });

    if (open.indexOf(f) === -1) { return li; }

    var body = el('div', { class: 'fb-body' });
    var grid = el('div', { class: 'fb-grid' });
    var nameInput;
    grid.appendChild(input(T('Etichetta'), { max: 120 }, f.label, function (v) {
      f.label = v;
      titleText.textContent = v || T('(senza etichetta)');
      if (touchedName.indexOf(f) === -1 && nameInput) { f.name = uniqueName(slugify(v), f); nameInput.value = f.name; }
      sync();
    }));
    var typeOptions = Object.keys(TYPES).map(function (t) { return [t, TYPES[t].label]; });
    grid.appendChild(input(T('Tipo'), { options: typeOptions }, f.type, function (v) {
      f.type = v;
      if (TYPES[v].choices && (!f.options || f.options.length === 0)) { f.options = [S('Opzione 1'), S('Opzione 2')]; }
      sync();
      render();
    }));
    if (TEXTY.indexOf(f.type) !== -1) {
      grid.appendChild(input(T('Testo segnaposto'), { max: 200, placeholder: T('es. Mario Rossi') }, f.placeholder, function (v) { f.placeholder = v; sync(); }));
    }
    if (f.type !== 'hidden') {
      grid.appendChild(input(T('Testo di aiuto (sotto il campo)'), { max: 300 }, f.help, function (v) { f.help = v; sync(); }));
    }
    if (f.type !== 'textarea' && f.type !== 'hidden') {
      grid.appendChild(input(T('Larghezza'), { options: [['full', T('Riga intera')], ['half', T('Metà riga')]] }, f.width === 'half' ? 'half' : 'full', function (v) { f.width = v; sync(); render(); }));
    }
    if (TEXTY.indexOf(f.type) !== -1 && f.type !== 'number') {
      grid.appendChild(input(T('Lunghezza massima (caratteri)'), { type: 'number', placeholder: f.type === 'textarea' ? '5000' : '500' }, f.max, function (v) { f.max = v; sync(); }));
    }
    if (f.type === 'hidden') {
      grid.appendChild(input(T('Valore inviato'), { max: 500 }, f.value, function (v) { f.value = v; sync(); }, T('Un dato fisso inviato con il modulo, per esempio la pagina di provenienza.')));
    }
    body.appendChild(grid);
    if (TYPES[f.type].choices) {
      body.appendChild(input(T('Opzioni (una per riga)'), { multiline: true, rows: 4 }, (f.options || []).join('\n'), function (v) {
        f.options = v.split('\n').map(function (o) { return o.trim(); }).filter(function (o) { return o !== ''; });
        sync();
      }));
    }
    var flags = el('div', { class: 'fb-flags' });
    if (f.type !== 'hidden') {
      flags.appendChild(check(T('Obbligatorio'), f.required, function (v) { f.required = v; sync(); render(); }));
    }
    if (f.type === 'email') {
      flags.appendChild(check(T('Rispondendo all\'email ricevuta, scrivi a questo indirizzo'), f.reply_to, function (v) { f.reply_to = v; sync(); }));
    }
    body.appendChild(flags);
    var adv = el('details', { class: 'fb-advanced' });
    adv.appendChild(el('summary', {}, T('Nome tecnico')));
    var nameWrap = input(T('Nome del campo nei messaggi salvati'), { max: 60 }, f.name, function (v, node) {
      f.name = v;
      if (touchedName.indexOf(f) === -1) { touchedName.push(f); }
      node.setCustomValidity(/^[a-z][a-z0-9_-]{0,59}$/.test(v) ? '' : T('Minuscole, numeri, _ e -, inizia con una lettera.'));
      sync();
    }, T('Si ricava dall\'etichetta. Cambiarlo su un modulo già in uso separa i nuovi messaggi da quelli vecchi.'));
    nameInput = nameWrap.querySelector('input');
    adv.appendChild(nameWrap);
    body.appendChild(adv);
    li.appendChild(body);
    return li;
  }

  function clearDrop() {
    list.querySelectorAll('.drop-before, .drop-after').forEach(function (n) { n.classList.remove('drop-before', 'drop-after'); });
  }

  function render() {
    list.textContent = '';
    fields.forEach(function (f, i) { list.appendChild(card(f, i)); });
  }

  root.querySelectorAll('[data-add]').forEach(function (button) {
    button.addEventListener('click', function () {
      var type = button.getAttribute('data-add');
      var spec = TYPES[type];
      var f = { type: type, label: spec.title, required: type === 'checkbox', options: spec.choices ? [S('Opzione 1'), S('Opzione 2')] : [] };
      f.name = uniqueName(slugify(f.label), f);
      fields.push(f);
      open.push(f);
      sync();
      render();
      var last = list.lastElementChild && list.lastElementChild.querySelector('.fb-body input');
      if (last) { last.focus(); last.select(); }
    });
  });
  var reload = document.querySelector('[data-fb-reload]');
  if (reload) { reload.addEventListener('click', load); }

  load();
})();
