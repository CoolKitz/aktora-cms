// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
//
// SPDX-License-Identifier: GPL-2.0-or-later

// One scenario of tests/e2e/update.sh in a real (headless) Chrome: signs in as the admin (password + TOTP), updates
// from the panel and checks the outcome. Exit code 0 = passed. Every step answer is printed.
import { spawn } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { createHmac } from 'node:crypto';

const { SCENARIO, TOTP, BASE, WORK, NEW } = process.env;
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const fail = (why) => { console.log('  ✗', why); process.exitCode = 1; };

function totp(secret, offset = 0) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const c of secret.replace(/=+$/, '')) bits += alphabet.indexOf(c).toString(2).padStart(5, '0');
    const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 1000 / 30) + offset));
    const h = createHmac('sha1', key).update(counter).digest();
    const o = h[h.length - 1] & 15;
    return String(((h.readUInt32BE(o) & 0x7fffffff) % 1000000)).padStart(6, '0');
}

const chrome = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ['--headless=new', '--remote-debugging-port=9341', '--user-data-dir=' + mkdtempSync(WORK + '/chrome-'), '--no-first-run', 'about:blank'], { stdio: 'ignore' });
await wait(1500);
const list = await (await fetch('http://127.0.0.1:9341/json')).json();
const ws = new WebSocket(list.find((t) => t.type === 'page').webSocketDebuggerUrl);
await new Promise((r) => (ws.onopen = r));
let id = 0;
const waits = {};
const reqs = {};
const steps = [];
const send = (method, params = {}) => new Promise((r) => { const i = ++id; waits[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
const onStep = [];
ws.onmessage = async (e) => {
    const m = JSON.parse(e.data);
    if (m.id && waits[m.id]) { waits[m.id](m); delete waits[m.id]; return; }
    if (m.method === 'Network.requestWillBeSent') reqs[m.params.requestId] = m.params.request.url;
    if (m.method === 'Network.responseReceived') reqs[m.params.requestId + ':s'] = m.params.response.status;
    if (m.method === 'Network.loadingFinished' && /\/admin\/updates\/(step|rollback)/.test(reqs[m.params.requestId] || '')) {
        const b = await send('Network.getResponseBody', { requestId: m.params.requestId });
        let data = {};
        try { data = JSON.parse(b.result?.body || '{}'); } catch { data = { status: 'html' }; }
        const status = reqs[m.params.requestId + ':s'];
        steps.push({ http: status, ...data });
        console.log(`  passo: HTTP ${status} ${data.status || ''} ${data.step || ''} ${data.message || ''}`.trimEnd());
        onStep.forEach((f) => f(data));
    }
};
await send('Page.enable');
await send('Network.enable');
const ev = async (expr) => (await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true, userGesture: true })).result.result?.value;
const go = async (path) => { await send('Page.navigate', { url: BASE + path }); await wait(1200); };
const text = () => ev(`document.body ? document.body.innerText.replace(/\\s+/g, ' ') : ''`);
const path = () => ev('location.pathname');

let lastStep = -1;
async function login() {
    await go('/admin/login');
    await ev(`document.getElementById('login').value = 'admin'; document.querySelector('input[type=password]').value = 'Prova-Lunga-2026!'; document.querySelector('form').submit(); 1`);
    await wait(1500);
    if ((await path()) === '/admin/login/2fa') {
        // A TOTP code is accepted once: a second sign-in waits for the next 30-second step.
        const step = Math.floor(Date.now() / 30000);
        if (step === lastStep) await wait(30000 - (Date.now() % 30000) + 500);
        lastStep = Math.floor(Date.now() / 30000);
        await ev(`document.getElementById('code').value = '${totp(TOTP)}'; document.querySelector('form').submit(); 1`);
        await wait(1500);
    }
    return path();
}
const submit = (re) => ev(`(() => { const f = Array.from(document.querySelectorAll('form')).find((f) => ${re}.test(f.getAttribute('action') || '')); if (!f) return false; f.requestSubmit(); return true; })()`);
async function until(cond, seconds = 120) {
    for (let i = 0; i < seconds; i++) { if (cond()) return true; await wait(1000); }
    return false;
}

try {
    if (SCENARIO === 'stale') {
        // A "__Host-" session cookie left by an earlier attempt (an update undone): its session no longer exists.
        await send('Network.setCookie', { name: '__Host-aktora_sid', value: 'vecchiasessione0123456789abcdef01234567', url: BASE + '/', path: '/', secure: true, httpOnly: true, sameSite: 'Strict' });
    }
    const landed = await login();
    if (!landed.startsWith('/admin')) fail('accesso non riuscito: ' + landed);
    await go('/admin/updates');
    const before = await text();
    const from = (before.match(/Aktora (\d+\.\d+\.\d+)/) || [])[1];
    if (SCENARIO === 'relogin') {
        // The session is lost right after the code swap: the next step must ask to sign in, not leave the site stuck.
        onStep.push((d) => { if (d.step === 'verify' && d.status === 'running') send('Network.clearBrowserCookies'); });
    }
    if (!(await submit('/updates\\/start/'))) fail('pulsante "Aggiorna" non trovato');
    await until(() => steps.some((s) => ['done', 'failed', 'login', 'rescue'].includes(s.status)));
    if (SCENARIO === 'relogin') {
        if (!steps.some((s) => s.status === 'login')) fail('la sessione persa non è stata segnalata');
        const where = await login();
        if (where !== '/admin/updates') fail('dopo l\'accesso, durante l\'aggiornamento, si arriva a ' + where + ' invece che ad Aggiornamenti');
        const lockText = await text();
        if (!(await submit('/updates\\/step/'))) {
            // "Continua" may be a button the script shows; fall back to reloading the page, which resumes.
            await go('/admin/updates');
        }
        console.log('  dopo il nuovo accesso: ' + lockText.slice(0, 120));
        await until(() => steps.some((s) => s.status === 'done' || s.status === 'failed'));
    }
    if (!steps.some((s) => s.status === 'done')) fail('aggiornamento non concluso');
    await wait(2000);
    await go('/admin/updates');
    const after = await text();
    if (!after.includes('Aktora ' + NEW)) fail('dopo l\'aggiornamento la pagina non dice Aktora ' + NEW);
    if (SCENARIO === 'rollback') {
        await ev(`(() => { const i = document.querySelector('input[name=confirm]'); if (i) i.value = 'TORNA INDIETRO'; return 1; })()`);
        if (!(await submit('/updates\\/rollback/'))) fail('"Torna alla versione precedente" non trovato');
        let back = '';
        let signedInAgain = false;
        for (let i = 0; i < 90 && !back.includes('Aktora ' + from); i++) {
            await wait(2000);
            await go('/admin/updates');
            // Up to 0.61.0 the older code's restore signs everyone out after a way back from a finished update:
            // signing in again is fine, being stuck is not.
            if (!signedInAgain && (await path()) === '/admin/login') {
                signedInAgain = true;
                await login();
                await go('/admin/updates');
            }
            back = await text();
        }
        if (!back.includes('Aktora ' + from)) fail('dopo il ritorno indietro la pagina non dice Aktora ' + from + ': ' + back.slice(0, 160));
    }
    // The public site answers again (no lock left behind).
    await go('/');
    if (/Aggiornamento in corso/.test(await text())) fail('il sito è rimasto bloccato su "Aggiornamento in corso"');
} catch (e) {
    fail(String(e));
}
ws.close();
chrome.kill();
