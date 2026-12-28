/**
 * Captures the screenshots of the chapter «Mi perfil» (docs/manual/img/perfil-*.png): the personal details and the password, the
 * settings, and the page that turns on the two-step verification.
 *
 * Logs in as a rank-and-file teacher of the demo data («e.cabrera», without an e-mail address, so the notice about it shows). The
 * two-step verification is off by default: the platform administrator offers it first («Opcional») in Administración → Ajustes globales
 * and puts the default back at the end. Nobody turns it on. Needs a server already running at SHOTS_BASE_URL on a DISPOSABLE database
 * (built from the migrations + app:load-demo-data, see skills/screenshots.md).
 */
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/manual/img';
mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ args: ['--lang=es-ES'] });

async function login(user, password) {
    const context = await browser.newContext({ viewport: { width: 1360, height: 900 }, locale: 'es-ES' });
    const page    = await context.newPage();
    await page.goto(`${baseUrl}/login`);
    await page.fill('#username', user);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForLoadState('networkidle');

    return page;
}

async function open(page, path) {
    await page.goto(`${baseUrl}${path}`);
    await page.waitForLoadState('networkidle');
    await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
}

async function offerTwoFactor(admin, value) {
    await open(admin, '/admin/ajustes');
    const saved = admin.waitForResponse((r) => r.url().includes('SettingsComponent') && r.request().method() === 'POST');
    await admin.locator('select[data-setting-key="security.two_factor"]').selectOption(value);
    await saved;
}

const admin   = await login('admin', 'admin');
const teacher = await login('e.cabrera', 'prueba');

await open(teacher, '/perfil');
await teacher.setViewportSize({ width: 1360, height: 1220 });
await teacher.screenshot({ path: `${outDir}/perfil-datos.png` });

await teacher.setViewportSize({ width: 1360, height: 1130 });
await open(teacher, '/perfil/ajustes');
await teacher.screenshot({ path: `${outDir}/perfil-ajustes.png` });

await offerTwoFactor(admin, 'optional');
await open(teacher, '/perfil/verificacion-en-dos-pasos');
await teacher.setViewportSize({ width: 1360, height: 760 });
await teacher.screenshot({ path: `${outDir}/perfil-dos-pasos.png` });
await offerTwoFactor(admin, '__default__');

await browser.close();
