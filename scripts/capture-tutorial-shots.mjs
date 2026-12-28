/**
 * Captures the screenshots of the tutorial on models (docs/manual/img/tutorial-*.png, chapter docs/manual/19-tutorial-modelos.md),
 * against the demo data from `app:load-demo-data`, `app:load-demo-module-programs`, `app:load-demo-evaluations` and
 * `app:load-demo-tutorial`: the models «Programación didáctica (FP)», «Revisión de la programación didáctica (FP)» and «Informe
 * trimestral del departamento (FP)» and their activities. READ-ONLY for the data (it opens the editors and the fill pages and never
 * saves or delivers), so it can run at any point after the other scripts' databases are built. Needs the `sqlite3` CLI
 * (`SHOTS_DB`, default var/capturas.db) to find the ids the pages are addressed by.
 */
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/manual/img';
const dbPath  = process.env.SHOTS_DB ?? 'var/capturas.db';

mkdirSync(outDir, { recursive: true });

const sql  = (query) => execFileSync('sqlite3', [dbPath, query]).toString().trim();
const uuid = (h) => `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`.toLowerCase();
const id   = (query) => uuid(sql(query));

const modelId    = (name) => id(`select hex(m.id) from form_model m join document d on d.id = m.document_id where d.name = '${name}'`);
const activityId = (title) => id(`select hex(id) from activity where title = '${title}'`);

const PD     = 'Programación didáctica (FP)';
const REVIEW = 'Revisión de la programación didáctica (FP)';
const REPORT = 'Informe trimestral del departamento (FP)';
const pdModel = modelId(PD);
const reviewModel = modelId(REVIEW);
const reportModel = modelId(REPORT);
const pdActivity = activityId(PD);
const reviewActivity = activityId(REVIEW);
const reportActivity = activityId(REPORT);

const browser = await chromium.launch({ args: ['--lang=es-ES'] });
const page    = await browser.newPage({ viewport: { width: 1360, height: 900 }, locale: 'es-ES' });
const failures = [];

async function hideToolbar() {
    await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
}

async function settle() {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(700);
}

/** A shot that cannot be taken is reported and the rest go on. */
async function shot(name, take) {
    try {
        await settle();
        await hideToolbar();
        await page.evaluate(() => document.activeElement?.blur());
        await take();
    } catch (error) {
        failures.push(`${name}: ${String(error.message).split('\n')[0]}`);
    }
}

async function login(username, password = username) {
    await page.context().clearCookies();
    await page.goto(`${baseUrl}/login`);
    await page.fill('#username', username);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForLoadState('networkidle');
    if (page.url().includes('/seleccion/centro')) {
        await page.click('text=IES Ada Lovelace');
        await page.waitForLoadState('networkidle');
    }
}

/** The block of the editor whose first input (its label) has this value. */
// (The inputs' values are properties, not attributes: found with a script.)
// Part of a block too tall to be read when printed on one page: from the top of the block, or of one of its columns («Columna 3»), to just
// above another one, or to the bottom of the last one given.
async function partOf(block, name, { from = null, before = null, upTo = null }) {
    await page.addStyleTag({ content: '.sticky { position: static !important; } div[id^="sfwdt"] { display: none !important; }' });
    await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
    const column = (label) => block.getByText(label, { exact: true }).first().locator('xpath=ancestor::*[contains(@class,"rounded")][1]').boundingBox();
    const box    = await block.boundingBox();
    const top    = from === null ? box.y : (await column(from)).y - 8;
    const end    = upTo === null ? (await column(before)).y - 4 : await column(upTo).then((c) => c.y + c.height + 8);
    await page.screenshot({ path: png(name), fullPage: true, clip: { x: box.x, y: top, width: box.width, height: end - top } });
}

async function blockOf(label) {
    const found = await page.evaluate((text) => [...document.querySelectorAll('[id^="blk-"]')].find((b) => [...b.querySelectorAll('input')].some((i) => i.value === text))?.id, label);
    if (!found) {
        throw new Error(`no block «${label}»`);
    }
    const locator = page.locator('#' + found);
    await locator.scrollIntoViewIfNeeded();

    return locator;
}

async function openEditor(model) {
    await page.goto(`${baseUrl}/modelos/${model}`);
    await settle();
    await page.waitForTimeout(500);
    // The bar with «Guardar como nueva revisión» sticks to the top and would cross the pictures of the blocks.
    await page.evaluate(() => {
        for (const el of document.querySelectorAll('main *, body > *')) {
            if (getComputedStyle(el).position === 'sticky' && el.textContent.includes('Guardar como nueva revisión')) {
                el.style.position = 'static';
            }
        }
    });
}

const png = (name) => `${outDir}/tutorial-${name}.png`;

// ── 1. The editor of the programming ─────────────────────────────────────────
await login('calidad');

await page.goto(`${baseUrl}/modelos`);
await shot('modelos-nuevo', async () => {
    await page.getByRole('button', { name: /Nuevo modelo/ }).first().click();
    await page.waitForTimeout(600);
    await page.screenshot({ path: png('modelos-nuevo') });
});

await openEditor(pdModel);
await shot('editor-estructura', async () => {
    await page.screenshot({ path: png('editor-estructura') });
});
await page.addStyleTag({ content: '.sticky { position: static !important; }' });   // or the sticky bars cover part of a tall element
await shot('editor-campo', async () => {
    await (await blockOf('Curso')).screenshot({ path: png('editor-campo') });
});
await shot('editor-numero', async () => {
    await (await blockOf('Duración del módulo (horas)')).screenshot({ path: png('editor-numero') });
});
await shot('editor-tabla', async () => {
    await (await blockOf('Relación de unidades didácticas')).screenshot({ path: png('editor-tabla') });
});
await shot('editor-calculado', async () => {
    await (await blockOf('Horas del módulo sin asignar a ninguna unidad')).screenshot({ path: png('editor-calculado') });
});
await shot('editor-repetir', async () => {
    const box = page.locator('[id^="sec-"]').last();
    await box.evaluate((el) => { el.querySelector('details').open = true; });
    await page.waitForTimeout(400);
    await box.evaluate((el) => el.scrollIntoView({ block: 'start' }));
    await page.evaluate(() => window.scrollBy(0, -80));
    await page.waitForTimeout(300);
    const rect = await box.boundingBox();
    await page.screenshot({ path: png('editor-repetir'), clip: { x: 270, y: Math.max(0, rect.y - 10), width: 1090, height: 420 } });
});
await shot('editor-aprobacion', async () => {
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.locator('button', { hasText: 'Circuito de aprobación' }).first().click({ force: true });
    await page.waitForTimeout(500);
    await page.screenshot({ path: png('editor-aprobacion') });
});
await shot('editor-encabezado', async () => {
    await page.locator('button', { hasText: /^Ajustes$/ }).first().click({ force: true });
// The same tab, whole: header and footer («Personalizar para este modelo»), first-page header, margins, orientation and size
// (docs/manual/img/modelos-editor-pagina.png, chapter 12: «Encabezado, pie de página y formato»).
await shot('editor-pagina', async () => {
    const panel = page.locator('div').filter({ has: page.getByText('Orientación de la página') }).filter({ has: page.getByText('Pie de página') }).last();
    await panel.scrollIntoViewIfNeeded();
    await panel.screenshot({ path: `${outDir}/modelos-editor-pagina.png` });
});
    await page.waitForTimeout(800);
    await page.screenshot({ path: png('editor-encabezado') });
});

// ── 2. Filling the programming in (a draft of Programación › 1º DAW) ─────────
await login('n.bravo', 'prueba');
const draftSlot = sql(`select s.slot_key from activity_slot s join form_submission f on f.activity_slot_id = s.id where f.activity_id = X'${pdActivity.replaceAll('-', '')}' and f.document_id is null limit 1`);
await page.goto(`${baseUrl}/actividades/${pdActivity}/formulario/${draftSlot}`);
await shot('rellenar-datos', async () => {
    await page.screenshot({ path: png('rellenar-datos') });
});
await shot('rellenar-tabla', async () => {
    const table = page.locator('table', { hasText: 'Unidad didáctica' }).first();
    await table.scrollIntoViewIfNeeded();
    await page.evaluate(() => { const t = document.querySelector('table'); t?.scrollIntoView({ block: 'center' }); });
    const section = page.locator('section', { has: table }).first();
    await section.scrollIntoViewIfNeeded();
    await section.screenshot({ path: png('rellenar-tabla') });
});
await shot('rellenar-unidad', async () => {
    const copy = page.locator('section', { hasText: 'Unidad 1' }).first();
    await copy.scrollIntoViewIfNeeded();
    await copy.screenshot({ path: png('rellenar-unidad') });
});

// ── 3. The review: its table reads the units of the programming ──────────────
await login('calidad');
await openEditor(reviewModel);
await shot('revision-editor', async () => {
    const block = await blockOf('Unidades didácticas del grupo');
    await partOf(block, 'revision-editor', { before: 'Columna 3' });
    await partOf(block, 'revision-editor-columnas', { from: 'Columna 3', upTo: 'Columna 4' });
});

await login('n.bravo', 'prueba');
// The 2ª evaluation of Programación › 1º DAM is open: its form (opening it makes the draft) reads the units of the programming live.
const delivered = sql(`select s.slot_key from activity_slot s join form_submission f on f.activity_slot_id = s.id where f.activity_id = X'${reviewActivity.replaceAll('-', '')}' limit 1`);
const first  = id("select hex(i.id) from list_item i join list_item r on r.id = i.parent_id where r.name = 'Evaluación' and i.name = '1ª'");
const second = id("select hex(i.id) from list_item i join list_item r on r.id = i.parent_id where r.name = 'Evaluación' and i.name = '2ª'");
await page.goto(`${baseUrl}/actividades/${reviewActivity}/formulario/${delivered.replace(first, second)}`);
await shot('revision-rellenar', async () => {
    await page.locator('table', { hasText: 'Horas impartidas' }).first().scrollIntoViewIfNeeded();
    await page.evaluate(() => window.scrollBy(0, -140));
    await page.waitForTimeout(300);
    await page.screenshot({ path: png('revision-rellenar') });
});
await page.goto(`${baseUrl}/actividades/${reviewActivity}/formulario/${delivered}`);
await shot('revision-entregada', async () => {
    await page.screenshot({ path: png('revision-entregada') });
});

// ── 4. The report of the department ──────────────────────────────────────────
await login('calidad');
await openEditor(reportModel);
await shot('informe-editor', async () => {
    const block = await blockOf('Módulos del departamento');
    await partOf(block, 'informe-editor', { before: 'Columna 2' });
    await partOf(block, 'informe-editor-total', { from: 'Columna 5', upTo: 'Columna 5' });
});

// The head of Informática fills the report of the 1ª in (opening it makes its draft): the table reads the reviews of the department.
await login('c.núñez', 'prueba');
const headProfile = id("select hex(id) from specific_profile where name = 'Jefe/a de Departamento'");
const informatica = id("select hex(i.id) from list_item i join list_item r on r.id = i.parent_id where r.name = 'Departamento' and i.name = 'Informática'");
await page.goto(`${baseUrl}/actividades/${reportActivity}/formulario/${headProfile}:${informatica}:::${first}`);
await shot('informe-rellenar', async () => {
    await page.locator('table', { hasText: 'Aprobados' }).first().scrollIntoViewIfNeeded();
    await page.evaluate(() => window.scrollBy(0, -160));
    await page.waitForTimeout(300);
    await page.screenshot({ path: png('informe-rellenar') });
});
await shot('informe-secciones', async () => {
    const copy = page.locator('section', { hasText: 'Dificultades encontradas' }).first();
    await copy.scrollIntoViewIfNeeded();
    await page.evaluate(() => window.scrollBy(0, -100));
    await page.waitForTimeout(300);
    await page.screenshot({ path: png('informe-secciones') });
});

await browser.close();

if (failures.length > 0) {
    console.error('Not captured:\n  ' + failures.join('\n  '));
    process.exitCode = 1;
}
