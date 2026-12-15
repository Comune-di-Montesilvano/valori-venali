import { defineConfig, devices } from '@playwright/test';

// Stack avviato da .github/scripts/e2e.sh (immagine da testare + MariaDB con initdb/ e dati
// di prova). I test condividono il DB e dipendono dall'ordine (prima l'import OMI da admin,
// poi il calcolatore pubblico che usa quei valori): un worker, file in ordine alfabetico.
export default defineConfig({
  testDir: './tests',
  workers: 1,
  fullyParallel: false,
  // Un retry solo in CI: un guasto transitorio non blocca la coda, Playwright lo segnala "flaky".
  retries: process.env.CI ? 1 : 0,
  forbidOnly: !!process.env.CI,
  timeout: 120_000,
  expect: { timeout: 15_000 },
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: process.env.BASE_URL ?? 'http://localhost:18090',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off',
    locale: 'it-IT',
    timezoneId: 'Europe/Rome',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
