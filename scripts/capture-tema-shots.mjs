/**
 * Captures the screenshot of the dark theme for the manual («Administrar la plataforma» → Visualización,
 * docs/manual/img/tema-oscuro.png): the dashboard of a teacher with the «Según el dispositivo» setting (the default) on a device that
 * prefers dark, so it also shows that the theme follows the device. The rest of the manual is in the light theme.
 *
 * Logs in as a rank-and-file teacher of the demo data («e.cabrera», with pending activities). Needs a server already running at
 * SHOTS_BASE_URL on a DISPOSABLE database (built from the migrations + app:load-demo-data, see skills/screenshots.md). It changes
 * nothing: it only looks at the dashboard.
 */
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/manual/img';
mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ args: ['--lang=es-ES'] });
const context = await browser.newContext({ viewport: { width: 1360, height: 900 }, locale: 'es-ES', colorScheme: 'dark' });
const page    = await context.newPage();

await page.goto(`${baseUrl}/login`);
await page.fill('#username', 'e.cabrera');
await page.fill('#password', 'prueba');
await page.click('button[type="submit"]');
await page.waitForLoadState('networkidle');
if (page.url().includes('/seleccion/centro')) {
    await page.click('text=IES Ada Lovelace');
    await page.waitForLoadState('networkidle');
}

await page.goto(`${baseUrl}/`);
await page.waitForLoadState('networkidle');
await page.waitForTimeout(400);
await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
await page.evaluate(() => window.scrollTo(0, 0));

const applied = await page.evaluate(() => document.documentElement.getAttribute('data-theme-applied'));
if (applied !== 'dark') {
    throw new Error(`The dashboard is not in the dark theme (data-theme-applied="${applied}")`);
}

await page.screenshot({ path: `${outDir}/tema-oscuro.png` });
await browser.close();
console.log(`${outDir}/tema-oscuro.png`);
