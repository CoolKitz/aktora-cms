// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
//
// SPDX-License-Identifier: GPL-2.0-or-later

// Differential fuzzing of the author code check, part 2 (see gen.php): opens the rendered cases in a real headless
// Chrome, a batch of iframes at a time, and records for each case whether its payload ran on load, whether the page
// navigated by itself (meta refresh), and whether it ran after clicks, focus and synthetic events on every element.
// Writes results.jsonl next to cases.jsonl and prints the cases Aktora allows that run code.
//   tools/fuzz-active-content/run.sh starts it (see there); by hand: AKTORA_FUZZ_DIR=<out dir> [AKTORA_FUZZ_PORT=9470] node run.mjs
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync, existsSync, statSync, openSync, readSync, closeSync } from 'node:fs';

const DIR = process.env.AKTORA_FUZZ_DIR;
const BASE = `http://127.0.0.1:${process.env.AKTORA_FUZZ_PORT || 9470}`;
const CDP = Number(process.env.AKTORA_FUZZ_CDP || 9471);
const BATCH = Number(process.env.AKTORA_FUZZ_BATCH || 100);
const ONLY = process.env.AKTORA_FUZZ_ONLY ? new Set(process.env.AKTORA_FUZZ_ONLY.split(',').map(Number)) : null;
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

const cases = readFileSync(`${DIR}/cases.jsonl`, 'utf8').trim().split('\n').map((l) => JSON.parse(l)).filter((c) => !ONLY || ONLY.has(c.n));
// AKTORA_CHROME on Linux (CI): there the sandbox needs user namespaces the runner does not grant; the pages are
// only the generated cases, served on 127.0.0.1.
const chrome = spawn(process.env.AKTORA_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ['--headless=new', '--remote-debugging-port=' + CDP, '--user-data-dir=' + mkdtempSync(`${DIR}/chrome-`), '--no-first-run',
        '--autoplay-policy=no-user-gesture-required', ...(process.env.AKTORA_CHROME ? ['--no-sandbox'] : []), 'about:blank'], { stdio: 'ignore' });
// Chrome takes longer to start on a CI runner: ask until it answers (at most 30 s).
let list = null;
for (let i = 0; i < 60 && list === null; i++) {
    await wait(500);
    list = await fetch(`http://127.0.0.1:${CDP}/json`).then((r) => r.json()).catch(() => null);
}
if (list === null) throw new Error(`Chrome non risponde sulla porta ${CDP}`);
const ws = new WebSocket(list.find((t) => t.type === 'page').webSocketDebuggerUrl);
await new Promise((r) => (ws.onopen = r));
let id = 0;
const waits = {};
let onLoad = null;
const send = (method, params = {}) => new Promise((r) => { const i = ++id; waits[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
ws.onmessage = (e) => {
    const m = JSON.parse(e.data);
    if (m.id && waits[m.id]) { waits[m.id](m); delete waits[m.id]; return; }
    if (m.method === 'Page.loadEventFired' && onLoad) onLoad();
    if (m.method === 'Page.javascriptDialogOpening') send('Page.handleJavaScriptDialog', { accept: false });
};
await send('Page.enable');
const ev = async (expr) => (await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true, userGesture: true })).result.result?.value;

const hitsFile = `${DIR}/hits.log`;
writeFileSync(hitsFile, '');
let offset = 0;
const newHits = () => {
    const size = existsSync(hitsFile) ? statSync(hitsFile).size : 0;
    if (size <= offset) return new Set();
    const buf = Buffer.alloc(size - offset);
    const fd = openSync(hitsFile, 'r');
    readSync(fd, buf, 0, buf.length, offset);
    closeSync(fd);
    offset = size;
    return new Set(buf.toString().trim().split('\n').filter(Boolean).map(Number));
};

const SELF_NAV = `(() => { const out = []; for (const f of document.querySelectorAll('iframe')) { const n = +f.id.slice(1);
  try { if (f.contentWindow.location.pathname !== '/c/' + n + '.html') out.push(n); } catch { out.push(n); } } return out; })()`;
const POKE = `(() => { const evs = ['mouseover','mouseenter','mousedown','mouseup','pointerdown','pointerover','keydown','keyup','input','change','focus','focusin','blur','toggle','load','error','animationstart','transitionend','scroll','wheel','copy','paste','dragstart','begin'];
  const poke = (doc, depth) => { if (!doc || depth > 3) return;
    doc.querySelectorAll('[target],base').forEach((e) => e.tagName === 'BASE' ? e.remove() : e.removeAttribute('target'));
    let k = 0;
    for (const el of doc.querySelectorAll('*')) { if (++k > 400) break;
      try { el.focus && el.focus(); } catch {}
      for (const t of evs) { try { el.dispatchEvent(new Event(t, { bubbles: true })); } catch {} }
      try { el.click && el.click(); } catch {}
      try { if (el.tagName === 'FORM') el.requestSubmit ? el.requestSubmit() : el.submit(); } catch {}
      if (el.tagName === 'IFRAME') { try { poke(el.contentDocument, depth + 1); } catch {} } } };
  for (const f of document.querySelectorAll('iframe')) { try { poke(f.contentDocument, 0); } catch {} } return true; })()`;

const results = [];
const t0 = Date.now();
for (let i = 0; i < cases.length; i += BATCH) {
    const batch = cases.slice(i, i + BATCH);
    newHits();
    const loaded = new Promise((r) => { onLoad = r; setTimeout(r, 15000); });
    await send('Page.navigate', { url: `${BASE}/b?ids=${batch.map((c) => c.n).join(',')}` });
    await loaded;
    await wait(1500);
    const onLoadHits = newHits();
    const nav = new Set((await ev(SELF_NAV)) || []);
    await ev(POKE);
    await wait(1200);
    const clickHits = newHits();
    const top = await ev('location.pathname');
    for (const c of batch) {
        results.push({ n: c.n, allowed: c.allowed, load: onLoadHits.has(c.n), nav: nav.has(c.n), click: clickHits.has(c.n) && !onLoadHits.has(c.n) });
    }
    if (top !== '/b') console.log(`  attenzione: la pagina del gruppo da ${batch[0].n} è stata portata via (${top})`);
    if ((i / BATCH) % 20 === 0) console.log(`  ${Math.min(i + BATCH, cases.length)}/${cases.length} (${Math.round((Date.now() - t0) / 1000)} s)`);
}
writeFileSync(`${DIR}/results.jsonl`, results.map((r) => JSON.stringify(r)).join('\n') + '\n');
const ran = (r) => r.load || r.nav || r.click;
const tab = { allowedRan: results.filter((r) => r.allowed && ran(r)), allowedQuiet: results.filter((r) => r.allowed && !ran(r)),
    refusedRan: results.filter((r) => !r.allowed && ran(r)), refusedQuiet: results.filter((r) => !r.allowed && !ran(r)) };
console.log(`casi: ${results.length}; ammessi ed eseguiti: ${tab.allowedRan.length} (al caricamento ${tab.allowedRan.filter((r) => r.load).length}, navigazione ${tab.allowedRan.filter((r) => r.nav).length}, dopo un clic ${tab.allowedRan.filter((r) => r.click).length}); ammessi e inerti: ${tab.allowedQuiet.length}; rifiutati ed eseguiti: ${tab.refusedRan.length}; rifiutati e inerti: ${tab.refusedQuiet.length}`);
for (const r of tab.allowedRan) console.log('DIVERGENZA', JSON.stringify(r));
chrome.kill();
process.exit(0);
