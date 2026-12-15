import { test as base, expect, type Page } from '@playwright/test';

export const ADMIN_USER = process.env.E2E_ADMIN_USER ?? 'admin';
export const ADMIN_PASS = process.env.E2E_ADMIN_PASS ?? 'e2e-admin-pass';

// Ogni pagina: errori JavaScript non gestiti e risposte 5xx fanno fallire il test, e nel
// corpo non devono comparire errori PHP (con display_errors un Fatal esce con 200).
export const test = base.extend<{ page: Page }>({
  page: async ({ page }, use) => {
    const problems: string[] = [];
    page.on('pageerror', (e) => problems.push(`errore JS: ${e.message}`));
    page.on('response', (r) => { if (r.status() >= 500) problems.push(`${r.status()} ${r.url()}`); });
    page.on('load', async () => {
      const html = await page.content().catch(() => '');
      const m = html.match(/(Fatal|Parse) error|Warning<\/b>|Deprecated<\/b>/);
      if (m) problems.push(`errore PHP in ${page.url()}: ${m[0]}`);
    });
    await use(page);
    expect(problems, problems.join('\n')).toEqual([]);
  },
});

export { expect };

export async function login(page: Page, user = ADMIN_USER, pass = ADMIN_PASS) {
  await page.goto('/admin/login.php');
  await page.getByLabel(/utente|username/i).fill(user);
  await page.getByLabel(/password/i).fill(pass);
  await page.getByRole('button', { name: /accedi|login/i }).click();
}
