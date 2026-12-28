/**
 * Captures the desktop screenshots for the "Activities" chapter of the manual
 * (docs/manual/img/actividades-*.png), against the demo data from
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

// ── 1. Main panel (dashboard) ────────────────────────────────────────────────
await page.goto(`${baseUrl}/`);
await page.waitForLoadState('networkidle');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-dashboard.png` });

// ── 2. My activities ─────────────────────────────────────────────────────────
await page.goto(`${baseUrl}/actividades?tab=mine`);
await page.waitForLoadState('networkidle');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-mias.png` });

// ── 3. View (categories) ─────────────────────────────────────────────────────
await page.goto(`${baseUrl}/actividades?tab=view`);
await page.waitForLoadState('networkidle');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-ver.png` });

// ── 3b. Inside a category: the activity cards, colour-coded by status ────────
await page.locator('button:has-text("Seguimiento del SGC")').first().click();
await page.locator('h3:has-text("Revisión por la dirección")').first().waitFor();
await page.waitForTimeout(300);
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-ver-colores.png` });

// ── 4. Submissions with Approve/Reject visible ───────────────────────────────
await page.goto(`${baseUrl}/actividades?tab=view`);
await page.waitForLoadState('networkidle');
await page.click('text=Sobre planes de acción tutorial');
await page.waitForSelector('text=Plan de Acción Tutorial (PAT)');
await page.click('text=Plan de Acción Tutorial (PAT)');
await page.waitForSelector('text=Mis entregas');
await hideToolbar();

// ── 4a. The activity's bulk review box («N entregas esperan tu decisión») ────────────
const bulkReview = page.locator('form[action$="/revisar"]').first();
await bulkReview.waitFor();
await bulkReview.evaluate(el => el.scrollIntoView({ block: 'center' }));
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-revision-bloque.png` });

// ── 4b. One submission's own revision panel ──────────────────────────────────
// "Aprobar" exactly: the bulk box above has an "Aprobar seleccionadas" of its own.
const approveButton = 'button:text-is("Aprobar")';
const toggles = page.locator('button[data-live-action-param="toggleRevisionPanel"]');
const toggleCount = await toggles.count();
let found = false;
for (let i = 0; i < toggleCount; i++) {
    await toggles.nth(i).click();
    await page.waitForTimeout(300);
    if (await page.locator(approveButton).isVisible().catch(() => false)) {
        found = true;
        break;
    }
    await toggles.nth(i).click();
}
if (!found) {
    // "Todas las entregas" (collapsed by default) might have the one we're looking for.
    await page.click('text=Todas las entregas');
    await page.waitForTimeout(300);
    const toggles2 = page.locator('button[data-live-action-param="toggleRevisionPanel"]');
    const count2 = await toggles2.count();
    for (let i = 0; i < count2; i++) {
        await toggles2.nth(i).click();
        await page.waitForTimeout(300);
        if (await page.locator(approveButton).isVisible().catch(() => false)) {
            found = true;
            break;
        }
        await toggles2.nth(i).click();
    }
}
if (!found) throw new Error('No se encontró ninguna entrega pendiente con Aprobar/Rechazar visibles.');
await page.locator(approveButton).first().evaluate(el =>
    el.closest('div').scrollIntoView({ block: 'center' })
);
await page.evaluate(() => window.scrollBy(0, -220));
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-entregas.png` });

// ── 4c. An element owed by two profiles: each row names its profile, together and apart from the rest ──
await page.goto(`${baseUrl}/actividades?tab=view`);
await page.waitForLoadState('networkidle');
await page.click('text=Sobre programaciones didácticas');
// (Exact: «Sobre programaciones didácticas», the category above, also contains the words, and has-text ignores the case.)
await page.getByText('Programaciones didácticas', { exact: true }).first().click();
await page.waitForSelector('text=Mis entregas');
const sharedRow = page.locator('[data-role="submission-row"]:has-text("Tecnología")').first();
await sharedRow.waitFor();
await sharedRow.evaluate(el => el.scrollIntoView({ block: 'center' }));
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-entregas-varios-perfiles.png` });

// ── 5. Confirm manual completion ─────────────────────────────────────────────
await page.goto(`${baseUrl}/actividades?tab=view`);
await page.waitForLoadState('networkidle');
await page.click('text=Sensibilización y compromiso');
await page.waitForTimeout(300);
const readingActivity = page.locator('text=Asistencia a la reunión informativa de calidad').locator('visible=true');
await readingActivity.first().waitFor();
await readingActivity.first().click();
await page.waitForSelector('text=Marcar como completada');
await hideToolbar();
await page.click('button[data-live-action-param="askMarkCompleted"] >> nth=0');
await page.waitForSelector('text=¿Confirmar como completada?');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-completar.png` });

// ── 6. Edit categories (admin): the menu of one of them, in the same list ─────
await page.goto(`${baseUrl}/actividades?tab=view`);
await page.waitForLoadState('networkidle');
await page.click('button[aria-label="Acciones de «Sensibilización y compromiso»"]');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-editar-categorias.png` });

// ── 7. Bulk edit and history (they write: the deadline change is applied for real, so this goes last) ──
await page.goto(`${baseUrl}/actividades/edicion-en-bloque`);
await page.waitForLoadState('networkidle');
await page.selectOption('select[name=action]', 'deadline');
await page.fill('input[name=startDay]', '1');
await page.fill('input[name=startMonth]', '10');
await page.fill('input[name=endDay]', '15');
await page.fill('input[name=endMonth]', '11');
await page.locator('input[name="ids[]"]').nth(0).check();
await page.locator('input[name="ids[]"]').nth(1).check();
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-bloque.png` });
await page.click('text=Ver qué cambiaría');
await page.waitForLoadState('networkidle');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-bloque-previa.png` });
await page.click('button:has-text("Aplicar a")');
await page.waitForLoadState('networkidle');

await page.goto(`${baseUrl}/actividades?tab=view`);
await page.waitForLoadState('networkidle');
await page.click('text=Sobre programaciones didácticas');
// (The history is a part of the card once the activity is open.)
await page.getByText('Programaciones didácticas', { exact: true }).first().click();
await page.waitForTimeout(800);
await page.locator('button[title="Más acciones"]').first().waitFor();
await page.locator('button[title="Más acciones"]').first().click();
await page.click('text=Historial de cambios');
await page.waitForSelector('text=modificó la actividad');
await hideToolbar();
await page.screenshot({ path: `${outDir}/actividades-historial.png` });

// ── The welcome card: the one teacher of the demo who has not closed it yet ──
const newcomer = await browser.newPage({ viewport: { width: 1360, height: 900 }, locale: 'es-ES' });
await newcomer.goto(`${baseUrl}/login`);
await newcomer.fill('#username', 'g.ortiz');
await newcomer.fill('#password', 'prueba');
await newcomer.click('button[type="submit"]');
await newcomer.waitForLoadState('networkidle');
await newcomer.locator('[data-testid="welcome"]').waitFor();
await newcomer.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
await newcomer.screenshot({ path: `${outDir}/actividades-bienvenida.png` });

await browser.close();
console.log('Capturas guardadas en', outDir);
