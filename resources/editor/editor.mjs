// Code editor for the admin: turns <textarea class="code" data-lang="..."> into CodeMirror 6 editors.
// The textarea stays in the form (hidden) and is kept in sync, so forms post exactly as before.
import { EditorView, basicSetup } from 'codemirror';
import { keymap } from '@codemirror/view';
import { EditorState, Compartment } from '@codemirror/state';
import { oneDark } from '@codemirror/theme-one-dark';
import { indentWithTab } from '@codemirror/commands';
import { html } from '@codemirror/lang-html';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { json } from '@codemirror/lang-json';

// CodeMirror injects <style> elements: they need the CSP nonce of the page.
const nonce = (document.currentScript && document.currentScript.nonce) || '';

const languages = {
  html: () => html({ autoCloseTags: true }),
  css: () => css(),
  js: () => javascript(),
  json: () => json(),
};

const sizing = EditorView.theme({
  '&': { fontSize: '13px', border: '1px solid var(--line)', borderRadius: '8px', overflow: 'hidden' },
  '&.cm-focused': { outline: 'none', borderColor: 'var(--primary)' },
  '.cm-scroller': { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', lineHeight: '1.5' },
});

// Light or dark with the panel: <html data-appearance="dark">, or "auto" with a dark system. The editors follow a
// change made in the profile ("aktora:appearance") and the system's own switch at sunset.
const look = new Compartment();
const views = [];
const darkQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
const isDark = () => {
  const a = document.documentElement.getAttribute('data-appearance');
  return a === 'dark' || (a === 'auto' && !!darkQuery && darkQuery.matches);
};
// One Dark's colours for the code, on the panel's own surface (glass or plain).
const darkSurface = EditorView.theme({
  '&': { backgroundColor: 'var(--input)' },
  '.cm-gutters': { backgroundColor: 'var(--well)', borderRight: '1px solid var(--line)' },
}, { dark: true });
const lookFor = () => (isDark() ? [oneDark, darkSurface] : []);
const refresh = () => views.forEach((v) => v.dispatch({ effects: look.reconfigure(lookFor()) }));
document.addEventListener('aktora:appearance', refresh);
if (darkQuery && darkQuery.addEventListener) darkQuery.addEventListener('change', refresh);

function mount(textarea) {
  const lang = textarea.dataset.lang;
  // From the stylesheet (classes h-120 … h-420): style attributes are dropped by the panel CSP.
  const minHeight = getComputedStyle(textarea).minHeight || '260px';
  const extensions = [
    basicSetup,
    keymap.of([indentWithTab]), // Tab indents; Esc then Tab moves focus out (keyboard accessibility)
    sizing,
    look.of(lookFor()),
    EditorView.theme({ '.cm-content, .cm-gutter': { minHeight }, '.cm-scroller': { maxHeight: '75vh' } }),
    EditorView.cspNonce.of(nonce),
    EditorView.lineWrapping,
    EditorView.contentAttributes.of({ 'aria-label': textarea.getAttribute('aria-label') || textarea.name || 'codice' }),
    EditorView.updateListener.of((update) => {
      if (!update.docChanged) return;
      textarea.value = update.state.doc.toString();
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
    }),
  ];
  if (languages[lang]) extensions.push(languages[lang]());
  if (textarea.readOnly) extensions.push(EditorState.readOnly.of(true), EditorView.editable.of(false));

  const view = new EditorView({ doc: textarea.value, extensions });
  views.push(view);
  textarea.style.display = 'none';
  textarea.parentNode.insertBefore(view.dom, textarea);
  textarea.addEventListener('aktora:set', (e) => {
    view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: String(e.detail ?? '') } });
  });
}

document.querySelectorAll('textarea.code[data-lang]').forEach(mount);
