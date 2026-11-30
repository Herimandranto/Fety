// Assemble formation/modules/*.md + formation/annexes/*.md en un livre HTML + PDF.
// Usage : cd formation/outils && npm install && npm run build
// Sorties : formation/Livre-Symfony-Pro-Fety.pdf et formation/Livre-Symfony-Pro-Fety.html
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { Marked } from 'marked';
import hljs from 'highlight.js';
import puppeteer from 'puppeteer-core';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = process.env.FORMATION_ROOT ? path.resolve(process.env.FORMATION_ROOT) : path.resolve(here, '..');
const OUT = 'Livre-Symfony-Pro-Fety';

const CALLOUTS = {
  OBJECTIFS: ['🎯', 'Objectifs'],
  NOTE: ['ℹ️', 'Note'],
  ASTUCE: ['💡', 'Astuce'],
  ATTENTION: ['⚠️', 'Attention'],
  EXEMPLE: ['🧪', 'Exemple concret (hors application)'],
  'DANS-LE-CODE': ['🔎', "Dans le code de l'application"],
  ANALOGIE: ['🪄', 'Analogie'],
};
const LANG_ALIAS = { dockerfile: 'dockerfile', nginx: 'nginx', tsx: 'typescript', ts: 'typescript', jsx: 'javascript',
  js: 'javascript', sh: 'bash', shell: 'bash', powershell: 'powershell', ps1: 'powershell', yml: 'yaml', text: null, txt: null };

const slugify = (s) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
  .replace(/<[^>]+>/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

function listMd(dir) {
  const d = path.join(root, dir);
  if (!fs.existsSync(d)) return [];
  return fs.readdirSync(d).filter((f) => f.endsWith('.md')).sort().map((f) => path.join(d, f));
}

const toc = [];           // {level, text, id}
const usedIds = new Set();
function uniqueId(base) {
  let id = base || 'section', i = 2;
  while (usedIds.has(id)) id = `${base}-${i++}`;
  usedIds.add(id);
  return id;
}

function makeMarked(prefix) {
  const marked = new Marked({ gfm: true });
  marked.use({
    renderer: {
      code({ text, lang }) {
        const raw = (lang || '').trim().split(/\s+/)[0].toLowerCase();
        const l = raw in LANG_ALIAS ? LANG_ALIAS[raw] : raw;
        let html;
        if (l && hljs.getLanguage(l)) html = hljs.highlight(text, { language: l, ignoreIllegals: true }).value;
        else html = esc(text);
        const label = raw && raw !== 'text' ? `<span class="code-lang">${esc(raw)}</span>` : '';
        return `<div class="code${raw === 'text' ? ' code-text' : ''}">${label}<pre><code class="hljs">${html}</code></pre></div>\n`;
      },
      heading({ tokens, depth }) {
        const text = this.parser.parseInline(tokens);
        const id = uniqueId(`${prefix}-${slugify(text)}`);
        if (depth <= 2) toc.push({ level: depth, text: text.replace(/<[^>]+>/g, ''), id });
        return `<h${depth} id="${id}">${text}</h${depth}>\n`;
      },
      blockquote({ tokens }) {
        let body = this.parser.parse(tokens);
        const m = body.match(/^<p>\[!([A-Z-]+)\]\s*/);
        if (m && CALLOUTS[m[1]]) {
          const [icon, label] = CALLOUTS[m[1]];
          body = body.replace(m[0], '<p>').replace(/^<p>\s*<\/p>\n?/, '');
          return `<div class="callout callout-${m[1].toLowerCase()}"><div class="callout-title">${icon} ${label}</div>${body}</div>\n`;
        }
        return `<blockquote>${body}</blockquote>\n`;
      },
    },
  });
  return marked;
}

// ---------- Lecture des sources ----------
const modules = listMd('modules');
const annexes = listMd('annexes');
if (!modules.length) { console.error('Aucun module dans formation/modules'); process.exit(1); }

const parts = [];
const corriges = [];
for (const file of modules) {
  const src = fs.readFileSync(file, 'utf8').replace(/\r\n/g, '\n');
  const title = (src.match(/^# (.+)$/m) || [, path.basename(file)])[1].trim();
  const idx = src.search(/^## Corrigés\s*$/m);
  const main = idx >= 0 ? src.slice(0, idx) : src;
  if (idx >= 0) {
    let c = src.slice(idx).replace(/^## Corrigés\s*$/m, '');
    // les ### Corrigé deviennent des ### sous un ## Module
    c = c.replace(/^## /gm, '### ');
    corriges.push(`## ${title}\n\n${c.trim()}\n`);
  }
  parts.push({ file, md: main });
}
for (const file of annexes) parts.push({ file, md: fs.readFileSync(file, 'utf8').replace(/\r\n/g, '\n') });
if (corriges.length) {
  parts.push({ file: 'corriges', md: `# Annexe — Corrigés des exercices\n\n> [!NOTE]\n> Essaie toujours de faire l'exercice en entier avant de lire son corrigé. Si tu bloques plus de 30 minutes, lis seulement le début du corrigé, puis reprends seul.\n\n${corriges.join('\n')}` });
}

let body = '';
parts.forEach((p, i) => {
  const html = makeMarked(`p${i}`).parse(p.md)
    .replace(/<table>/g, '<div class="table-wrap"><table>').replace(/<\/table>/g, '</table></div>');
  body += `<section class="part">${html}</section>\n`;
});

// ---------- Table des matières ----------
const tocHtml = toc.map((t) => t.level === 1
  ? `<li class="toc-1"><a href="#${t.id}">${t.text}</a></li>`
  : `<li class="toc-2"><a href="#${t.id}">${t.text}</a></li>`).join('\n');
const tocShort = toc.filter((t) => t.level === 1)
  .map((t) => `<li><a href="#${t.id}">${t.text}</a></li>`).join('\n');

const css = fs.readFileSync(path.join(here, 'style.css'), 'utf8');
const hlcss = fs.readFileSync(path.join(here, 'node_modules/highlight.js/styles/github.css'), 'utf8');
const date = new Date().toLocaleDateString('fr-FR', { year: 'numeric', month: 'long' });

const html = `<!doctype html>
<html lang="fr"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Symfony pro de A à Z — Fety</title>
<style>${hlcss}\n${css}</style></head>
<body>
<section class="cover">
  <div class="cover-kicker">Tome 2 — construire une API professionnelle de A à Z</div>
  <h1 class="cover-title">Symfony pro<br>de A à Z</h1>
  <div class="cover-sub">Symfony 8 · API Platform 5 · PostgreSQL · Messenger · Workflow · Stripe · React · CI/CD · Render</div>
  <div class="cover-app">Construit pas à pas : <strong>Fety</strong>,<br>billetterie événementielle</div>
  <div class="cover-date">Édition ${date}</div>
</section>
<section class="toc toc-short"><h2 class="toc-title">Sommaire</h2><ol>${tocShort}</ol></section>
<section class="toc"><h2 class="toc-title">Table des matières détaillée</h2><ul>${tocHtml}</ul></section>
${body}
</body></html>`;

const htmlPath = path.join(root, `${OUT}.html`);
fs.writeFileSync(htmlPath, html);
console.log('HTML :', htmlPath);

// ---------- PDF via Chrome / Edge installés ----------
const candidates = [
  process.env.CHROME_PATH,
  'C:/Program Files/Google/Chrome/Application/chrome.exe',
  'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
  '/usr/bin/google-chrome', '/usr/bin/chromium',
].filter(Boolean);
const executablePath = candidates.find((c) => fs.existsSync(c));
if (!executablePath) { console.error('Chrome/Edge introuvable : définis CHROME_PATH'); process.exit(1); }

const browser = await puppeteer.launch({ executablePath, headless: true, args: ['--no-sandbox'] });
const page = await browser.newPage();
await page.goto(pathToFileURL(htmlPath).href, { waitUntil: 'load', timeout: 0 });
const pdfPath = path.join(root, `${OUT}.pdf`);
await page.pdf({
  path: pdfPath,
  format: 'A4',
  printBackground: true,
  outline: true,
  tagged: true,
  timeout: 0,
  margin: { top: '18mm', bottom: '18mm', left: '16mm', right: '16mm' },
  displayHeaderFooter: true,
  headerTemplate: '<div style="font-size:7.5px;color:#999;width:100%;padding:0 16mm;text-align:right;font-family:sans-serif">Symfony pro de A à Z — Fety</div>',
  footerTemplate: '<div style="font-size:8px;color:#777;width:100%;text-align:center;font-family:sans-serif"><span class="pageNumber"></span> / <span class="totalPages"></span></div>',
});
await browser.close();
console.log('PDF  :', pdfPath);
