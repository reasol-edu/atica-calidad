/**
 * Captures the screenshots of the substitutions between teachers for the manual
 * (docs/manual/img/centro-docentes-sustituir.png, -registrar-sustituto.png, -sustitucion.png and
 * -gestionar-sustitucion.png): the «Sustituir» page (never submitted), the registration form with
 * «Sustituye a» chosen, the list of the course's teachers once the substitute is registered, with the
 * marks «Le sustituye…» and «Sustituye a…» and the summary of what was copied, and «Gestionar
 * sustitución». Run it from the root of the repository, with the environment of the disposable database
 * exported: it runs scripts/seed-sustitucion.php on it.
 *
 * Uses the demo data from `app:load-demo-data` (see skills/screenshots.md): Noelia Bravo Escudero
 * (profiles Coordinador/a de Área Formación Profesional, Coordinador/a de FFEOE 2º DAM and Tutor/a 2º DAM; she
 * teaches Programación and Bases de Datos) is the teacher who is replaced, and the substitute is a
 * new teacher, Lucía Escudero Ríos, registered by the script (so it MUTATES the database: run it after
 * the read-only ones and before `capture-gestion-shots.mjs`). Requires a server already running at
 * SHOTS_BASE_URL on a DISPOSABLE database.
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/manual/img';

mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ args: ['--lang=es-ES'] });
const page    = await browser.newPage({ viewport: { width: 1360, height: 900 }, locale: 'es-ES' });

async function hideToolbar() {
    await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
    await page.evaluate(() => window.scrollTo(0, 0));
}

async function open(path) {
    await page.goto(`${baseUrl}${path}`);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
    await hideToolbar();
}

/** Types in a searchable teacher picker and clicks the option that contains `text`. */
async function pick(text, query) {
    await page.locator('.ts-wrapper .ts-control').first().click();
    await page.keyboard.type(query, { delay: 40 });
    const option = page.locator('.ts-dropdown .option', { hasText: text }).first();
    await option.waitFor({ state: 'visible' });
    await option.click();
    await page.waitForTimeout(250);
}

await page.goto(`${baseUrl}/login`);
await page.fill('#username', 'direccion');
await page.fill('#password', 'direccion');
await page.click('button[type="submit"]');
await page.waitForLoadState('networkidle');
if (page.url().includes('/seleccion/centro')) {
    await page.click('text=IES Ada Lovelace');
    await page.waitForLoadState('networkidle');
}

const centreId = (await page.$$eval('a[href*="/centro/"]', (as) => as.map((a) => a.getAttribute('href'))))
    .map((h) => h.match(/\/centro\/([0-9a-f-]{36})/)?.[1])
    .find(Boolean);
const teachers = `/centro/${centreId}/docentes-curso`;

// The id of the teacher who is replaced, from her «Sustituir» link in the list.
await open(`${teachers}?search=Bravo+Escudero`);
const replaceHref = await page.locator('tr', { hasText: 'Bravo Escudero' }).locator('a[href$="/sustituir"]').first().getAttribute('href');
const replacedId  = replaceHref.match(/docentes-curso\/([0-9a-f-]{36})\/sustituir/)[1];

// 1. «Sustituir» for a teacher already in the course (never submitted).
await open(`${teachers}?search=Soto+Fuentes`);
const otherHref = await page.locator('tr', { hasText: 'Soto Fuentes' }).locator('a[href$="/sustituir"]').first().getAttribute('href');
await open(otherHref);
await pick('Bravo Escudero', 'Noelia');
await page.screenshot({ path: `${outDir}/centro-docentes-sustituir.png`, clip: { x: 256, y: 60, width: 1104, height: 780 } });

// 2. The registration of a new teacher who replaces her.
await open(`${teachers}/registrar?username=l.escudero&replaces=${replacedId}`);
await page.fill('input[name="first_name"]', 'Lucía');
await page.fill('input[name="last_name"]', 'Escudero Ríos');
await page.waitForTimeout(250);
await page.screenshot({ path: `${outDir}/centro-docentes-registrar-sustituto.png`, fullPage: true });
await page.locator('button[type="submit"]', { hasText: 'Registrar y añadir' }).click();
await page.waitForLoadState('networkidle');

// 3. The list, searching the shared surname so both teachers are in view; the flash stays.
// (Only the rows inside `main`: the profiler's toolbar has tables too.)
await page.locator('input[type="search"]').fill('Escudero');
await page.waitForFunction(() => document.querySelectorAll('[data-testid="replaced-by"]').length > 0 && document.querySelectorAll('main tbody tr').length <= 3);
await page.waitForTimeout(400);
await hideToolbar();
await page.screenshot({ path: `${outDir}/centro-docentes-sustitucion.png`, fullPage: true });

// 4. «Gestionar sustitución»: with something of her own and something inherited that was taken away since
// (scripts/seed-sustitucion.php, on the same database), so that every section has content.
execFileSync('php', ['scripts/seed-sustitucion.php'], { stdio: 'inherit' });
await open(`${teachers}/${replacedId}/sustitucion`);
await page.screenshot({ path: `${outDir}/centro-docentes-gestionar-sustitucion.png`, fullPage: true });

await browser.close();
