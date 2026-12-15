import { test, expect } from './fixtures';

// Dati: OMI importati dal test admin (periodo 2025-2, zona B1, tipologia 20 NORMALE, 1000-2000),
// foglio 1 → B1 e destinazione E2E-B1 (coeff. 0,5, valore medio) inseriti da e2e.sh.
// Formula (calcolo.php): medio 1500 × VMR 20% = 300 × 0,5 = 150 €/m².

async function compila(page: import('@playwright/test').Page, superficie: string) {
  await page.goto('/');
  await page.getByLabel(/Periodo OMI/).selectOption('2025-2');
  await page.getByLabel(/Foglio Catastale/).selectOption('1');
  await page.getByLabel(/Destinazione Urbanistica/).selectOption('E2E-B1');
  await page.getByLabel(/Superficie/).fill(superficie);
}

test('calcolatore pubblico: valore venale', async ({ page }) => {
  await compila(page, '100');
  await page.getByRole('button', { name: /Calcola Stima/ }).click();

  const risultato = page.locator('.result-card');
  await expect(risultato).toContainText('15.000,00 €');
  await expect(risultato).toContainText('150,00 €/m²');
  // I valori scelti restano selezionati dopo il submit.
  await expect(page.getByLabel(/Periodo OMI/)).toHaveValue('2025-2');
});

test('calcolatore pubblico: oneri di adattamento (-5%)', async ({ page }) => {
  await compila(page, '100');
  // Checkbox Bootstrap Italia: la label disegnata copre l'input, si clicca lei come l'utente.
  await page.locator('label[for="oneri_adattamento"]').click();
  await expect(page.getByLabel(/Oneri di adattamento/)).toBeChecked();
  await page.getByRole('button', { name: /Calcola Stima/ }).click();
  await expect(page.locator('.result-card')).toContainText('14.250,00 €');
});

test('API OMI: stesso valore unitario del calcolatore', async ({ request }) => {
  // id_abbattimento=1 = "Ottimo stato conservativo" (1,0) da initdb.
  const r = await request.get('/api_omi.php?foglio=1&destinazione=E2E-B1&id_abbattimento=1');
  expect(r.ok()).toBeTruthy();
  const dati = await r.json();
  expect(dati.PERIODO).toBe('2025-2');
  expect(dati.ZONA_OMI).toBe('B1');
  expect(Number(dati.VALORE)).toBeCloseTo(150, 6);
});
