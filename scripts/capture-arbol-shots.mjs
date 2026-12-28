/**
 * Captures the desktop screenshots for the "Document Tree" chapter of the manual
 * (docs/manual/img/arbol-*.png), against the demo data from
 * `app:load-demo-data` (IES Ada Lovelace).
 *
 * Requires a server already running at SHOTS_BASE_URL with that data seeded
 * — never against the real database.
 */
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/manual/img';

mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ args: ['--lang=es-ES'] });
const page    = await browser.newPage({ viewport: { width: 1360, height: 900 }, locale: 'es-ES' });

async function hideToolbar() {
    await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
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

await page.goto(`${baseUrl}/arbol-documental`);
await page.waitForLoadState('networkidle');
await hideToolbar();

// ── 1. Edit tree: section structure ──────────────────────────────────────────
await page.click('text=Editar secciones');
await page.waitForTimeout(300);
await hideToolbar();
await page.screenshot({ path: `${outDir}/arbol-editar.png` });

// ── Navigate to Todos → 8. Operación → 8.1 → Programaciones didácticas ────────
// The «Todos» tab itself, by its whole text.
await page.click('main a:text-is("Todos")');
await page.waitForTimeout(200);
await page.click('text=8. Operación');
await page.waitForSelector('text=8.1 Planificación y control operacional');
await page.click('text=8.1 Planificación y control operacional');
await page.waitForSelector('text=Programaciones didácticas');
await page.waitForLoadState('networkidle');

// Expand the "Programaciones didácticas" folder (collapsed by default) — and, just for this one
// screenshot, "Planes de Acción Tutorial" too, to show that several folders can stay open at
// once. Closed again right after, so the rest of the script (which opens it fresh at step 4)
// keeps working unchanged.
await page.locator('button[data-live-action-param="toggleFolder"]', { hasText: 'Programaciones didácticas' }).click();
await page.waitForSelector('text=Lengua Castellana y Literatura');
await page.locator('button[data-live-action-param="toggleFolder"]', { hasText: 'Planes de Acción Tutorial' }).click();
await page.waitForSelector('text=Tutor/a 1º ESO A');
await hideToolbar();

// ── 2. Contents of a folder, with a pending revision, sidebar and several folders open ───────
await page.screenshot({ path: `${outDir}/arbol-carpeta-contenido.png` });

await page.locator('button[data-live-action-param="toggleFolder"]', { hasText: 'Planes de Acción Tutorial' }).click();
await page.waitForTimeout(200);

// ── 3. Folder settings (toggles + profile lists) ──────────────────────────────
await page.click('button[data-live-action-param="toggleFolderSettings"]');
await page.waitForSelector('text=Perfiles responsables');
await hideToolbar();
await page.screenshot({ path: `${outDir}/arbol-carpeta-ajustes.png` });

// ── 3b. The approval circuit of the folder with a review before the approval (never saved) ───
await page.click('button[data-live-action-param="addPriorReview"]');
const prior = page.locator('[data-testid="prior-review"]');
await prior.locator('.ts-control').click();
await page.keyboard.type('Orienta');
await page.waitForTimeout(400);
await page.keyboard.press('Enter');
await page.keyboard.press('Escape');
await page.locator('h1').first().click();
await page.waitForTimeout(300);
await page.locator('[data-testid="circuit"]').screenshot({ path: `${outDir}/arbol-circuito.png` });
await page.click('button[data-live-action-param="toggleFolderSettings"]');
await page.waitForTimeout(300);

// ── 4. Version panel of a document with Approve/Reject visible ───────────────
// The genuinely pending submission for "Programaciones didácticas" is not
// visible; "Planes de Acción Tutorial" has one of its two sample submissions
// pending (individual scope, simpler).
await page.locator('button[data-live-action-param="toggleFolder"]', { hasText: 'Planes de Acción Tutorial' }).click();
await page.waitForTimeout(500);

const toggles = page.locator('button[data-live-action-param="toggleRevisionPanel"]');
const toggleCount = await toggles.count();
let found = false;
for (let i = 0; i < toggleCount; i++) {
    await toggles.nth(i).click();
    await page.waitForTimeout(300);
    if (await page.locator('button:has-text("Aprobar")').isVisible().catch(() => false)) {
        found = true;
        break;
    }
    await toggles.nth(i).click(); // close again before trying the next one
}
if (!found) throw new Error('No se encontró ninguna revisión pendiente con botones Aprobar/Rechazar visibles.');
await hideToolbar();
await page.locator('button:has-text("Aprobar")').first().scrollIntoViewIfNeeded();
await page.screenshot({ path: `${outDir}/arbol-revisiones.png` });

// ── 5. Global search ──────────────────────────────────────────────────────────
await page.click('text=Todas las secciones');
await page.waitForLoadState('networkidle');
await page.fill('input[aria-label="Buscar en Documentos"]', 'program');
await page.waitForTimeout(1500);
await hideToolbar();
await page.screenshot({ path: `${outDir}/arbol-busqueda-global.png` });

// ── 6. Search inside the documents (command palette, "En el contenido") ─────
// The demo's documents are real PDFs with a few sentences (LoadDemoDataCommand::demoPdf()), read into the index by
// `app:index-documents` (run it once after loading the demo data: no worker runs against the scratch database).
await page.goto(`${baseUrl}/arbol-documental`);
await page.waitForLoadState('networkidle');
await hideToolbar();
await page.keyboard.press('Control+k');
await page.fill('[data-command-palette-target="input"]', 'tutoría acogida');
await page.waitForSelector('[data-command-palette-target="results"] mark', { state: 'visible', timeout: 10000 });
await page.waitForTimeout(500);
await page.screenshot({ path: `${outDir}/arbol-busqueda-contenido.png` });

await browser.close();
console.log('Capturas guardadas en', outDir);
