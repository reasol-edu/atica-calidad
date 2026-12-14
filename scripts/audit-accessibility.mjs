/**
 * Accessibility audit (WCAG 2.1 AA) in the light or the dark theme: walks the screens reachable from the menu (and the Centro educativo and
 * Administración panels) as five different users and, for each one, reports
 *
 *  · text whose contrast with what is behind it is under 4.5:1 (3:1 for large text), computed from the styles the browser really
 *    applies (the effective colour of the text over the stack of translucent backgrounds, `opacity` included), grouped by «signature»
 *    (colours and classes) so repeated patterns show up, not every single case;
 *  · fields without an accessible name, buttons and links without one, images without `alt`, duplicate ids, a missing `lang`, a page
 *    without a single `main` or without an `h1`, and heading levels that skip one (h2 → h4).
 *
 * Needs a server already running at SHOTS_BASE_URL on a DISPOSABLE database built from the migrations + `app:load-demo-data` (see
 * skills/screenshots.md). It only does GETs: it clicks nothing.
 *
 * Usage: `THEME=dark node scripts/audit-accessibility.mjs` (THEME=light by default; run both: it must report nothing).
 * Environment: SHOTS_BASE_URL, THEME (light|dark|system), MAX_PAGES (per user, 120 by default), MIN_RATIO (4.5), AXE_PATH (optional:
 * the path of axe.min.js, to also run axe-core's WCAG A/AA rules on every screen).
 * Not covered, because it is not text: borders, icons and focus rings (WCAG 1.4.11, 3:1), and text over images or gradients (counted
 * apart as «over an image»: check them by eye).
 */
import { chromium } from 'playwright';

const baseUrl  = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const theme    = process.env.THEME ?? 'light';
const maxPages = Number(process.env.MAX_PAGES ?? 120);
const minRatio = Number(process.env.MIN_RATIO ?? 4.5);
// Optional: the path of axe.min.js (npm package «axe-core», installed OUTSIDE the repo, like Playwright). With it the audit also runs the
// WCAG 2.0/2.1 A and AA rules of axe-core on every screen and lists its violations, next to the checks of this script.
const axePath  = process.env.AXE_PATH ?? '';
// Platform admin, management team, quality manager, a teacher in two centres and a rank-and-file teacher.
const users    = [['admin', 'admin'], ['direccion', 'direccion'], ['calidad', 'calidad'], ['multicentro', 'multicentro'], ['e.cabrera', 'prueba']];

// Routes that are not screens (downloads, sign-out, feeds, impersonation).
const SKIP = /\/(logout|pdf|excel|xlsx|csv|export|exportar|descargar|descarga|acceder|cambiar-docente|impersonar|feed|bandeja-pdf)\b|_switch_user|_profiler|_wdt|\.(pdf|xlsx|zip|png|svg|ics|csv)$/i;

/** Runs in the page: returns {contrast: [...], structure: [...]}. */
function auditPage({ minRatio, theme }) {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 1;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    const cache = new Map();
    // Any CSS colour (rgb, oklch, color-mix…) to sRGB through the canvas.
    const rgba = (value) => {
        if (cache.has(value)) { return cache.get(value); }
        let out;
        // What the browser computes is nearly always rgb()/rgba() in sRGB: read it exactly.
        const m = /^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)(?:\s*[,/]\s*([\d.]+)(%?))?\s*\)$/.exec(value);
        if (m) {
            const alpha = m[4] === undefined ? 1 : (m[5] === '%' ? Number(m[4]) / 100 : Number(m[4]));
            out = [Number(m[1]), Number(m[2]), Number(m[3]), alpha];
        } else {
            // oklch(), color-mix(), color(srgb …): through the canvas (which un-premultiplies: alpha comes in the fourth channel).
            ctx.clearRect(0, 0, 1, 1);
            ctx.fillStyle = '#000';
            ctx.fillStyle = value;
            ctx.fillRect(0, 0, 1, 1);
            const d = ctx.getImageData(0, 0, 1, 1).data;
            out = [d[0], d[1], d[2], d[3] / 255];
        }
        cache.set(value, out);
        return out;
    };
    const lin = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; };
    const lum = (c) => 0.2126 * lin(c[0]) + 0.7152 * lin(c[1]) + 0.0722 * lin(c[2]);
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    const over = (top, bottom) => {
        const a = top[3];
        return [top[0] * a + bottom[0] * (1 - a), top[1] * a + bottom[1] * (1 - a), top[2] * a + bottom[2] * (1 - a), 1];
    };
    const hex = (c) => '#' + c.slice(0, 3).map((v) => Math.round(v).toString(16).padStart(2, '0')).join('');
    const dark = document.documentElement.getAttribute('data-theme-applied') === 'dark';

    /** What is behind an element: the opaque colour its stack of backgrounds adds up to, and whether an image or gradient is in it. */
    const backdrop = (el) => {
        const layers = [];
        let image = false;
        for (let e = el; e; e = e.parentElement) {
            const cs = getComputedStyle(e);
            if (cs.backgroundImage !== 'none') { image = true; }
            const c = rgba(cs.backgroundColor);
            if (c[3] > 0) { layers.push(c); }
            if (c[3] >= 0.999) { break; }
        }
        let base = dark ? [18, 18, 18, 1] : [255, 255, 255, 1];
        if (layers.length > 0 && layers[layers.length - 1][3] >= 0.999) { base = layers.pop(); }
        for (const l of layers.reverse()) { base = over(l, base); }
        return { color: base, image };
    };
    const opacityOf = (el) => { let o = 1; for (let e = el; e; e = e.parentElement) { o *= Number(getComputedStyle(e).opacity); } return o; };
    const visible = (e) => {
        const r = e.getBoundingClientRect();
        if (r.width < 2 && r.height < 2) { return false; }          // sr-only
        if (r.width === 0 || r.height === 0) { return false; }
        return e.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true });
    };
    const sig = (e) => e.tagName.toLowerCase() + '.' + String(e.getAttribute('class') ?? '').split(/\s+/).filter((c) => /^([a-z-]+:)*(text|bg|placeholder|ts|rich|fx)-?/.test(c) && c !== '').slice(0, 5).join('.');

    const contrast = [];
    // One WeakSet per kind of text (the element itself, its value, its placeholder): the elements, not their string form.
    const seen = { '': new WeakSet(), ' (value)': new WeakSet(), ' (placeholder)': new WeakSet() };
    const check = (el, fgValue, label) => {
        if (seen[label].has(el) || !visible(el) || el.closest('[disabled], :disabled, [aria-disabled="true"], .sf-toolbarreset, [id^="sfwdt"]')) { return; }
        seen[label].add(el);
        const cs = getComputedStyle(el);
        const bd = backdrop(el);
        let fg = rgba(fgValue);
        const op = opacityOf(el);
        fg = [fg[0], fg[1], fg[2], fg[3] * op];
        if (fg[3] === 0) { return; }
        const text = over(fg, bd.color);
        const px = parseFloat(cs.fontSize);
        const large = px >= 24 || (px >= 18.66 && Number(cs.fontWeight) >= 700);
        const need = large ? 3 : minRatio;
        const r = ratio(text, bd.color);
        if (r + 0.005 < need) {
            contrast.push({ ratio: r, need, fg: hex(text), bg: hex(bd.color), image: bd.image, sig: sig(el) + label, text: (el.innerText ?? el.value ?? '').trim().replace(/\s+/g, ' ').slice(0, 40) });
        }
    };

    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
        acceptNode: (n) => n.nodeValue.trim() === '' || n.parentElement.closest('script, style, noscript, option, template, [hidden]') !== null
            ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT,
    });
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
        const el = n.parentElement;
        check(el, getComputedStyle(el).color, '');
    }
    for (const el of document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]), textarea')) {
        if (el.value !== '') { check(el, getComputedStyle(el).color, ' (value)'); }
        if (el.getAttribute('placeholder')) { check(el, getComputedStyle(el, '::placeholder').color, ' (placeholder)'); }
    }

    // ── Structure ──
    const structure = [];
    const name = (e) => {
        if (e.getAttribute('aria-label')?.trim() || e.getAttribute('aria-labelledby') || e.getAttribute('title')?.trim()) { return true; }
        if (e.labels && e.labels.length > 0) { return true; }
        if ((e.innerText ?? e.textContent ?? '').trim() !== '') { return true; }
        if (e.querySelector('img[alt]:not([alt=""]), svg title, [aria-label]')) { return true; }
        return (e.getAttribute('value') ?? '').trim() !== '' && e.matches('input[type=submit], input[type=button]');
    };
    if (!document.documentElement.getAttribute('lang')) { structure.push('html without lang'); }
    const mains = document.querySelectorAll('main, [role="main"]').length;
    if (mains !== 1) { structure.push(`${mains} main landmarks (one expected)`); }
    const h1 = [...document.querySelectorAll('h1')].filter(visible).length;
    if (h1 === 0) { structure.push('no visible h1'); }
    let prev = 0;
    for (const h of document.querySelectorAll('h1, h2, h3, h4, h5, h6')) {
        if (!visible(h)) { continue; }
        const level = Number(h.tagName[1]);
        if (prev !== 0 && level > prev + 1) { structure.push(`heading jumps from h${prev} to h${level}: «${h.innerText.trim().slice(0, 30)}»`); }
        prev = level;
    }
    for (const e of document.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]), select, textarea')) {
        if (e.closest('[aria-hidden="true"]') || e.getAttribute('aria-hidden') === 'true' || !visible(e) && !e.classList.contains('ts-hidden-accessible')) { continue; }
        if (e.classList.contains('ts-hidden-accessible') || e.classList.contains('tomselected')) { continue; }
        if (!name(e)) { structure.push(`field without name: ${e.tagName.toLowerCase()}[name="${e.getAttribute('name') ?? ''}"]`); }
    }
    for (const e of document.querySelectorAll('button, a[href], [role="button"], summary')) {
        // What is hidden from assistive technology (a decoy link over a calendar cell) is not announced: it needs no name.
        if (!visible(e) || e.closest('.sf-toolbarreset, [id^="sfwdt"], [aria-hidden="true"]')) { continue; }
        if (!name(e)) { structure.push(`${e.tagName.toLowerCase()} without name: ${String(e.getAttribute('class') ?? '').slice(0, 50)}`); }
    }
    for (const img of document.querySelectorAll('img:not([alt])')) {
        if (visible(img)) { structure.push(`img without alt: ${(img.getAttribute('src') ?? '').slice(0, 40)}`); }
    }
    const ids = new Map();
    for (const e of document.querySelectorAll('[id]')) { ids.set(e.id, (ids.get(e.id) ?? 0) + 1); }
    for (const [id, n] of ids) { if (n > 1 && !id.startsWith('sfwdt') && !id.startsWith('sf-')) { structure.push(`duplicate id «${id}» (${n}×)`); } }

    return { contrast, structure };
}

const browser = await chromium.launch();
const groups = new Map();      // signature → {count, pages:Set, example}
const structural = new Map();  // message → Set(pages)
const axeRules   = new Map();  // axe rule id → {help, impact, nodes, pages:Set, examples:Map(target → why)}
let visited = 0;
let overImage = 0;

/** Audits the screen the page is on (already loaded) and adds what it finds to the totals. */
async function auditScreen(page, path) {
    // Colours that are still travelling (`transition-colors` after a load or a theme switch) would be measured half way.
    await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; }' });
    // The pointer stays where the last click left it: out of the page, so no row is measured in its `hover` state by chance.
    await page.mouse.move(0, 0);
    const result = await page.evaluate(auditPage, { minRatio, theme });
    const generic = path.replace(/[0-9a-f]{8}-[0-9a-f-]{27}/g, '{id}');
    for (const c of result.contrast) {
        if (c.image) { ++overImage; continue; }
        const key = `${c.sig}|${c.fg}|${c.bg}`;
        const entry = groups.get(key) ?? { count: 0, pages: new Set(), example: c };
        entry.count++;
        entry.pages.add(generic);
        groups.set(key, entry);
    }
    for (const s of result.structure) {
        const set = structural.get(s) ?? new Set();
        set.add(generic);
        structural.set(s, set);
    }
    if (axePath !== '') {
        await page.addScriptTag({ path: axePath });
        const violations = await page.evaluate(async () => {
            // eslint-disable-next-line no-undef
            const r = await axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] }, resultTypes: ['violations'] });
            return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.map((n) => ({ target: n.target.join(' ').slice(0, 90), why: (n.failureSummary ?? '').split('\n').slice(1, 2).join(' ').trim().slice(0, 140) })) }));
        });
        for (const v of violations) {
            const entry = axeRules.get(v.id) ?? { help: v.help, impact: v.impact, nodes: 0, pages: new Set(), examples: new Map() };
            entry.nodes += v.nodes.length;
            entry.pages.add(generic);
            for (const n of v.nodes) { if (entry.examples.size < 12) { entry.examples.set(n.target, n.why); } }
            axeRules.set(v.id, entry);
        }
    }
}


for (const [username, password] of users) {
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, locale: 'es-ES', colorScheme: theme === 'dark' ? 'dark' : 'light' });
    const page    = await context.newPage();
    if (theme === 'dark' || theme === 'light') {
        // Forces the theme for this session whatever the person's own setting says (the audit never changes a setting).
        await context.addInitScript((t) => {
            const force = () => { document.documentElement.setAttribute('data-theme', t); document.documentElement.setAttribute('data-theme-applied', t); };
            force();
            new MutationObserver(force).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme', 'data-theme-applied'] });
        }, theme);
    }
    if (username === users[0][0]) {
        // The screens without a session (the platform default theme is what they show), once.
        for (const path of ['/login', '/contrasena/recuperar']) {
            const response = await page.goto(`${baseUrl}${path}`).catch(() => null);
            if (!response || response.status() >= 400) { continue; }
            await page.waitForLoadState('networkidle').catch(() => {});
            ++visited;
            await auditScreen(page, path);
        }
    }
    await page.goto(`${baseUrl}/login`);
    await page.fill('#username', username);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForLoadState('networkidle');
    if (page.url().includes('/seleccion/centro')) {
        await page.waitForLoadState('networkidle');
        ++visited;
        await auditScreen(page, '/seleccion/centro');
        await page.click('text=IES Ada Lovelace');
        await page.waitForLoadState('networkidle');
    }

    // Starting points: the sidebar menu and the centre and administration panels.
    const seeds = new Set(['/']);
    const collect = async () => {
        for (const href of await page.$$eval('a[href^="/"]', (as) => as.map((a) => a.getAttribute('href') ?? ''))) {
            const path = href.split('#')[0];
            if (path !== '' && !SKIP.test(path) && !path.includes('?')) { seeds.add(path); }
        }
    };
    await collect();
    for (const hub of [...seeds].filter((p) => /^\/(centro\/[^/]+|admin)$/.test(p))) {
        await page.goto(`${baseUrl}${hub}`);
        await page.waitForLoadState('networkidle');
        await collect();
    }
    // One level deeper from the section hubs, to reach the lists and detail pages.
    for (const hub of [...seeds].slice(0, 40)) {
        const response = await page.goto(`${baseUrl}${hub}`).catch(() => null);
        if (!response || response.status() >= 400) { continue; }
        await page.waitForLoadState('networkidle').catch(() => {});
        await collect();
    }

    for (const path of [...seeds].slice(0, maxPages)) {
        const response = await page.goto(`${baseUrl}${path}`).catch(() => null);
        if (!response || response.status() >= 400) { continue; }
        await page.waitForLoadState('networkidle').catch(() => {});
        await page.waitForTimeout(150);
        ++visited;
        await auditScreen(page, path);
    }
    await context.close();
}
await browser.close();

console.log(`\nScreens visited: ${visited} (theme ${theme}, minimum ${minRatio}:1 for text, 3:1 for large text)\n`);
console.log(`Text under the minimum contrast: ${[...groups.values()].reduce((n, g) => n + g.count, 0)} in ${groups.size} signature(s)  (+ ${overImage} over an image or gradient, not counted)`);
for (const [, e] of [...groups.entries()].sort((a, b) => b[1].count - a[1].count).slice(0, 60)) {
    const c = e.example;
    console.log(`  ${String(e.count).padStart(4)} × ${c.ratio.toFixed(2)}:1 (needs ${c.need})  ${c.fg} on ${c.bg}  ${c.sig}  «${c.text}»  on ${e.pages.size} screen(s), e.g. ${[...e.pages][0]}`);
}
console.log(`\nStructure: ${structural.size} kind(s) of problem`);
for (const [msg, pages] of [...structural.entries()].sort((a, b) => b[1].size - a[1].size).slice(0, 60)) {
    console.log(`  ${String(pages.size).padStart(3)} screen(s)  ${msg}  e.g. ${[...pages][0]}`);
}
if (axePath !== '') {
    console.log(`\naxe-core (WCAG 2.0/2.1 A and AA): ${axeRules.size} rule(s) violated`);
    for (const [id, e] of [...axeRules.entries()].sort((a, b) => b[1].nodes - a[1].nodes)) {
        console.log(`  ${String(e.nodes).padStart(4)} node(s) on ${String(e.pages.size).padStart(3)} screen(s)  [${e.impact}] ${id}: ${e.help}  e.g. ${[...e.pages][0]}`);
        for (const [target, why] of e.examples) { console.log(`        ${target}  ${why}`); }
    }
}
