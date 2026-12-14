import { test, expect, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { login } from './helpers';

/** REQ-DEMO-013 — README screenshots (captured as PNG, converted to WebP by scripts/to-webp.mjs). Start from `make reset`. */
const outDir = process.env.SCREENSHOT_DIR
  ? resolve(process.env.SCREENSHOT_DIR)
  : resolve(__dirname, '../../../../docs/images/demo');

/** The Web Debug Toolbar is dev chrome: keep it out of the README images. */
async function hideToolbar(page: Page): Promise<void> {
  await page.addStyleTag({ content: '.sf-toolbar, .sf-minitoolbar { display: none !important; }' });
}

test.beforeAll(() => {
  mkdirSync(outDir, { recursive: true });
});

test.describe('Split Kit screenshots', () => {
  test.use({ viewport: { width: 1280, height: 1000 } });

  test('login', async ({ page }) => {
    await page.goto('/login');
    await expect(page.getByTestId('login-form')).toBeVisible();
    await page.screenshot({ path: resolve(outDir, 'login.png') });
  });

  test('access: a user who is not a member gets the bundle 404', async ({ page }) => {
    await login(page, 'dave');
    await page.goto('/');
    await expect(page.getByTestId('demo-denied-message')).toHaveAttribute('data-status', '404');
    await hideToolbar(page);
    await page.screenshot({ path: resolve(outDir, 'not-a-member.png') });
  });

  for (const scheme of ['light', 'dark'] as const) {
    test(`ledger, settlement and refusal (${scheme})`, async ({ page }) => {
      await page.emulateMedia({ colorScheme: scheme });
      const shot = async (name: string): Promise<void> => {
        await hideToolbar(page);
        await page.screenshot({ path: resolve(outDir, `${name}-${scheme}.png`), fullPage: true });
      };

      await login(page, 'alice');
      await expect(page.getByTestId('demo-expenses')).toContainText('Alice 33,34 EUR, Bob 33,34 EUR, Carol 33,33 EUR');
      await shot('ledger');

      await login(page, 'bob');
      const form = page.getByTestId('demo-settlement-form');
      await form.getByLabel('Payment amount').fill('99,00');
      await page.getByTestId('demo-settlement-form-submit').click();
      await expect(page.getByTestId('demo-platform-flashes')).toContainText('larger than what is pending');
      await shot('settlement-refused');

      if (scheme === 'light') {
        await page.getByTestId('demo-settlement-form').getByLabel('Payment amount').fill('10,00');
        await page.getByTestId('demo-settlement-form').getByLabel('Note').fill('Cash on the train');
        await page.getByTestId('demo-settlement-form-submit').click();
        await expect(page.getByTestId('demo-platform-flashes')).toContainText('Settlement recorded.');
        await shot('settlement-recorded');
      }
    });
  }

  test('phone width', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page, 'alice');
    await expect(page.getByTestId('demo-balances')).toBeVisible();
    await page.screenshot({ path: resolve(outDir, 'ledger-phone.png'), fullPage: true });
  });
});
