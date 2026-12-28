/**
 * Captures the screenshots of the presentation (docs/slides/img/*.png). They are not copies of the manual's: each one shows only the part
 * of the screen its slide talks about, at twice the resolution and in a narrow window (no sidebar), so it can be read when projected.
 *
 * Needs the demo data from `app:load-demo-data`, `app:load-demo-form-models`, `app:load-demo-module-programs`, `app:load-demo-evaluations`
 * and `app:load-demo-tutorial`, a server already running at SHOTS_BASE_URL on that DISPOSABLE database, and the `sqlite3` CLI (`SHOTS_DB`,
 * default var/capturas.db). It never saves or delivers, but opening a form creates its draft.
 */
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/slides/img';
const dbPath  = process.env.SHOTS_DB ?? 'var/capturas.db';
mkdirSync(outDir, { recursive: true });

const sql  = (query) => execFileSync('sqlite3', [dbPath, query]).toString().trim();
const uuid = (h) => `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`.toLowerCase();
const id   = (query) => uuid(sql(query));

const browser = await chromium.launch({ args: ['--lang=es-ES'] });

async function login(username, password = username) {
    const context = await browser.newContext({ viewport: { width: 1000, height: 1400 }, deviceScaleFactor: 2, locale: 'es-ES' });
    const page    = await context.newPage();
    await page.goto(`${baseUrl}/login`);
    await page.fill('#username', username);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForLoadState('networkidle');

    return page;
}

async function open(page, path) {
    await page.goto(`${baseUrl}${path}`);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(700);
    // Sticky bars would cross the pictures.
    await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; } .sticky { position: static !important; }' });
}

/** The first `height` pixels of the element, with a margin around it. */
async function shot(page, name, locator, height) {
    await page.evaluate(() => window.scrollTo(0, 0));
    const box = await locator.boundingBox();
    await page.screenshot({
        path: `${outDir}/${name}.png`,
        fullPage: true,
        clip: { x: Math.max(0, box.x - 8), y: box.y - 8, width: Math.min(984, box.width + 16), height: Math.min(height, box.height + 16) },
    });
}

const card = (page, text) => page.locator('main').locator('.rounded-2xl, section').filter({ hasText: text }).first();

// ── A teacher: what is pending, and a document filled in on line ─────────────
let page = await login('n.bravo', 'prueba');
await open(page, '/');
await shot(page, 'inicio', card(page, 'Tus próximos pasos'), 420);

const program = id("select hex(id) from activity where title = 'Programación didáctica (FP)'");
const report  = id("select hex(id) from activity where title = 'Informe trimestral del departamento (FP)'");
const draft   = sql(`select s.slot_key from activity_slot s join form_submission f on f.activity_slot_id = s.id where f.activity_id = X'${program.replaceAll('-', '')}' and f.document_id is null limit 1`);
await open(page, `/actividades/${program}/formulario/${draft}`);
await shot(page, 'rellenar', page.locator('section', { has: page.locator('table', { hasText: 'Unidad didáctica' }) }).last(), 470);

// ── The head of department: the report that takes its data from the reviews ──
const head        = id("select hex(id) from specific_profile where name = 'Jefe/a de Departamento'");
const informatica = id("select hex(i.id) from list_item i join list_item r on r.id = i.parent_id where r.name = 'Departamento' and i.name = 'Informática'");
const first       = id("select hex(i.id) from list_item i join list_item r on r.id = i.parent_id where r.name = 'Evaluación' and i.name = '1ª'");
page = await login('c.núñez', 'prueba');
await open(page, `/actividades/${report}/formulario/${head}:${informatica}:::${first}`);
await shot(page, 'informe-departamento', page.locator('table', { hasText: 'Aprobados' }).first(), 470);
await open(page, '/revisiones');
await shot(page, 'aprobar', page.locator('main ul, main ol').filter({ hasText: 'Confirmar revisión' }).first(), 420);

// ── The quality manager: who is missing, the incidents and the indicators ──
page = await login('calidad');
await open(page, '/actividades/seguimiento');
await shot(page, 'seguimiento', page.locator('main table').first(), 420);
await open(page, '/mejora/fichas');
await page.getByRole('button', { name: 'Tablero' }).click();
await page.waitForTimeout(1200);
await page.evaluate(() => { document.querySelector('[data-live-view-param="board"]').scrollIntoView(); });
await shot(page, 'mejora-continua', page.locator('main').getByText('Análisis de causas').last().locator('xpath=ancestor::*[contains(@class,"grid") or contains(@class,"overflow-x-auto")][1]'), 445);
await open(page, '/mejora/indicadores');
await shot(page, 'indicadores', page.locator('main .grid').nth(1), 420);
await open(page, '/mejora/auditorias');
const months = await page.locator('main').getByText(/^sep\.?$/i).first().locator('xpath=ancestor::*[contains(@class,"rounded")][1]').boundingBox();
await page.screenshot({ path: `${outDir}/auditorias.png`, clip: { x: months.x - 8, y: months.y - 8, width: months.width + 16, height: 450 } });

// ── Where it all ends up: a folder, with the documents of each department ─────
await open(page, '/arbol-documental');
await page.locator('main').getByText('8. Operación').locator('visible=true').first().click();
await page.locator('main').getByText('8.1 Planificación y control operacional').locator('visible=true').first().click();
const toggle = page.locator('button[data-live-action-param="toggleFolder"]', { hasText: /^\s*Programaciones didácticas\s*$/ });
await toggle.click();
await page.getByText('Lengua Castellana y Literatura').first().waitFor();
await page.waitForTimeout(700);
await shot(page, 'documentos', toggle.locator('xpath=ancestor::*[contains(@class,"rounded")][1]'), 440);

await browser.close();
