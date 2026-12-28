/**
 * Captures the images of «Redactar un documento», «Revisado por» and «Guiones» (docs/manual/img/redactar-*.png, chapter 7), against the
 * demo data plus `app:load-demo-writing`: the folder «Definiciones de proceso» has a document in force whose second version was sent
 * back, another waiting for somebody to check it and a draft.
 *
 * Requires a server already running at SHOTS_BASE_URL with that data — never against the real database — and `pdftoppm` (poppler).
 * It publishes nothing: «Editar» creates the draft of the version sent back, so a second run finds «Seguir escribiendo» instead.
 */
import { chromium } from 'playwright';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const baseUrl = process.env.SHOTS_BASE_URL ?? 'http://127.0.0.1:8744';
const outDir  = process.env.SHOTS_OUT_DIR ?? 'docs/manual/img';

mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({ args: ['--lang=es-ES'] });

async function login(user, password, height = 900) {
    const page = await (await browser.newContext({ viewport: { width: 1360, height }, locale: 'es-ES' })).newPage();
    await page.goto(`${baseUrl}/login`);
    await page.fill('#username', user);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForLoadState('networkidle');

    return page;
}

async function settle(page) {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(500);
    await page.addStyleTag({ content: 'div[id^="sfwdt"] { display: none !important; }' });
}

const shot = async (page, name) => page.screenshot({ path: `${outDir}/${name}.png` });

/** The document tree open at the folder «Definiciones de proceso». */
async function openFolder(page) {
    await page.goto(`${baseUrl}/arbol-documental`);
    await settle(page);
    await page.click('main >> text=4. Contexto de la organización');
    await page.click('main >> text=4.4 Sistema de gestión de la calidad');
    const folder = page.locator('button[data-live-action-param="toggleFolder"]', { hasText: 'Definiciones de proceso' });
    await folder.waitFor();
    await folder.click();
    await page.locator('text=Redactar documento').waitFor();
    await settle(page);
}

// ── The author: the folder, the new document, the editor, sending it ─────────
const author = await login('e.torres', 'prueba');
await openFolder(author);
await shot(author, 'redactar-carpeta');

await author.locator('a', { hasText: 'Redactar documento' }).click();
await author.waitForSelector('#write-name');
await author.fill('#write-name', 'Orientación académica');
await author.fill('#write-code', 'PR0103');
await author.locator('label', { hasText: 'Definición de proceso' }).click();
await settle(author);
await shot(author, 'redactar-nuevo');

await openFolder(author);
await author.locator('a', { hasText: 'Seguir escribiendo' }).first().click();
await author.waitForSelector('.ProseMirror table');
await author.locator('.ProseMirror table').first().locator('td').nth(1).click();
await settle(author);
await author.evaluate(() => window.scrollTo(0, 0));
await shot(author, 'redactar-editor');

await author.locator('#publish-description').fill('Edición inicial');
await author.evaluate(() => {
    const select = document.querySelector('#publish-checker');
    select.tomselect.setValue([...select.options].find((o) => o.text === 'Tutor/a (todos)').value);
});
await author.locator('#publicar').screenshot({ path: `${outDir}/redactar-terminar.png` });

// ── A version sent back: what it starts from, and why ────────────────────────
await openFolder(author);
const edit = author.locator('button:has-text("Editar")');
if (await edit.count() > 0) {
    await edit.first().click();
} else {
    await author.locator('a', { hasText: 'Seguir escribiendo' }).first().click();
}
await author.waitForSelector('[data-testid="returned"]');
await settle(author);
await shot(author, 'redactar-devuelta');

// ── The PDF of the version in force ──────────────────────────────────────────
const quality = await login('calidad', 'calidad');
await openFolder(quality);
const pdf  = await quality.locator('a[href*="/descargar"]').first().getAttribute('href');
const work = mkdtempSync(join(tmpdir(), 'redactar-'));
writeFileSync(join(work, 'documento.pdf'), await (await quality.request.get(new URL(pdf, baseUrl).href)).body());
execFileSync('pdftoppm', ['-png', '-r', '110', '-f', '1', '-l', '1', '-singlefile', join(work, 'documento.pdf'), join(work, 'pagina')]);
copyFileSync(join(work, 'pagina.png'), `${outDir}/redactar-pdf.png`);
rmSync(work, { recursive: true });

// ── The guiones ──────────────────────────────────────────────────────────────
await quality.goto(`${baseUrl}/arbol-documental/guiones`);
await settle(quality);
await shot(quality, 'redactar-guiones');

// ── Whoever checks it: the review queue ──────────────────────────────────────
const checker = await login('a.ruiz', 'prueba', 700);
await checker.goto(`${baseUrl}/revisiones`);
await settle(checker);
await checker.locator('button', { hasText: 'Devolver' }).first().click();
await checker.locator('textarea').waitFor();
await settle(checker);
await shot(checker, 'redactar-revisado-por');

await browser.close();
console.log('Capturas guardadas en', outDir);
