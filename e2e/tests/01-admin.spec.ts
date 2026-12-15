import { test, expect, login, ADMIN_USER } from './fixtures';

// Il proxy di produzione accetta richieste fino a 1 MB: il CSV di prova ne supera 1 e deve
// arrivare a pezzi (js/upload-chunk.js → admin/upload_chunk.php), mai in una richiesta sola.
const PROXY_LIMIT = 1024 * 1024;
const CHUNK = 512 * 1024;

/** CSV OMI nel formato del portale Sister: periodo, intestazione, righe (B1 = zona del foglio 1). */
function csvOmi(): Buffer {
  const righe = [
    'Quotazioni - 2025 - 2 - Elaborazione del 01/02/2026',
    'Area_territoriale;Zona;Cod_Tip;Descr_Tipologia;Stato;Compr_min;Compr_max',
    'Centro;B1;20;Abitazioni civili;NORMALE;1000;2000',
  ];
  // Righe di riempimento (altre zone) fino a superare il limite del proxy.
  for (let i = 0; Buffer.byteLength(righe.join('\n')) < PROXY_LIMIT * 1.3; i++) {
    righe.push(`Periferia;R${i};21;Abitazioni di tipo economico;NORMALE;500;900`);
  }
  return Buffer.from(righe.join('\n') + '\n');
}

test('login con password errata: rifiutato', async ({ page }) => {
  await login(page, ADMIN_USER, 'password-sbagliata');
  await expect(page.getByRole('alert')).toBeVisible();
  await expect(page).toHaveURL(/login\.php/);
});

test('import CSV OMI oltre 1 MB a pezzi, poi logout', async ({ page }) => {
  await login(page);
  await expect(page).toHaveURL(/dashboard\.php/);

  const csv = csvOmi();
  const righe = csv.toString().trim().split('\n').length - 2;
  const pezzi: number[] = [];
  const grandi: string[] = [];
  page.on('request', (r) => {
    const size = r.postDataBuffer()?.length ?? 0;
    if (size > PROXY_LIMIT) grandi.push(`${r.url()} ${size} byte`);
    if (r.url().includes('/admin/upload_chunk.php')) pezzi.push(size);
  });

  await page.goto('/admin/importa_omi.php');
  await page.getByLabel('File CSV OMI').setInputFiles({ name: 'omi-e2e.csv', mimeType: 'text/csv', buffer: csv });
  await page.getByRole('button', { name: /Carica e Importa/ }).click();

  await expect(page.locator('.alert-success')).toContainText(
    `Importati ${righe} record per il periodo 2025-2`, { timeout: 90_000 });
  expect(pezzi.length, 'numero di pezzi inviati').toBe(Math.ceil(csv.length / CHUNK));
  expect(grandi, 'richieste oltre il limite del proxy').toEqual([]);

  // Il periodo compare nell'elenco dei dati importati.
  await expect(page.getByRole('cell', { name: '2025-2', exact: true })).toBeVisible();

  await page.getByRole('link', { name: /Esci/ }).click();
  await page.goto('/admin/dashboard.php');
  await expect(page).toHaveURL(/login\.php/);
});
