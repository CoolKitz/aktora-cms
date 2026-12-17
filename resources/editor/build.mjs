// Builds public/assets/editor.js (CodeMirror 6 and its language packages, all MIT). The MIT licence asks for the
// copyright and permission notice in every copy: the sources carry no legal comments for esbuild to keep, so the
// notices are read from the LICENSE file of each package that actually ends up in the bundle (esbuild's metafile)
// and appended at the end of the file. Run with: npm run build
import { build } from 'esbuild';
import { readFileSync, appendFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';

const out = '../../public/assets/editor.js';
const result = await build({
  entryPoints: ['editor.mjs'],
  bundle: true,
  minify: true,
  format: 'iife',
  target: 'es2020',
  legalComments: 'eof',
  metafile: true,
  banner: { js: '/* Aktora code editor: CodeMirror 6 and its language packages (MIT, https://codemirror.net). Notices at the end of this file. Source: resources/editor */' },
  outfile: out,
});

// "node_modules/@codemirror/view/dist/index.js" → "@codemirror/view"
const packages = new Set();
const output = result.metafile.outputs[out];
if (!output) throw new Error('esbuild metafile: output not found');
for (const [input, info] of Object.entries(output.inputs)) {
  if (info.bytesInOutput === 0) continue; // read but left out (tree shaking)
  const m = input.match(/node_modules\/((?:@[^/]+\/)?[^/]+)\//);
  if (m) packages.add(m[1]);
}
const notices = [];
let permission = '';
for (const name of [...packages].sort()) {
  const dir = join('node_modules', name);
  const pkg = JSON.parse(readFileSync(join(dir, 'package.json'), 'utf8'));
  const file = ['LICENSE', 'LICENSE.md', 'LICENSE.txt'].map((f) => join(dir, f)).find((f) => existsSync(f));
  if (!file) throw new Error(`${name}: no LICENSE file`);
  if (pkg.license !== 'MIT') throw new Error(`${name}: licence ${pkg.license}, not MIT: check before bundling`);
  const text = readFileSync(file, 'utf8').replace(/\r/g, '');
  const copyright = text.split('\n').filter((l) => /^\s*Copyright\b/.test(l)).join(' / ');
  if (copyright === '') throw new Error(`${name}: no copyright line in ${file}`);
  notices.push(` * ${name} ${pkg.version} (MIT): ${copyright.trim()}`);
  // Same MIT permission text in every package: written once, from the first.
  permission ||= text.slice(text.search(/Permission is hereby granted/)).trim();
}
appendFileSync(out, `\n/*! Third-party software in this file:\n${notices.join('\n')}\n *\n * ${permission.split('\n').join('\n * ')}\n */\n`);
console.log(`editor.js: ${packages.size} packages, notices appended`);
