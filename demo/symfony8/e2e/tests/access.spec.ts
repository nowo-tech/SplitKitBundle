import { test, expect } from '@playwright/test';
import { login } from './helpers';

/** REQ-DEMO-013 — who may use the ledger (read-only checks: they never change the ledger) and the phone width. */
test.describe('Split Kit access', () => {
  test('anonymous visitors are sent to the login', async ({ request }) => {
    const home = await request.get('/', { maxRedirects: 0 });
    expect(home.status()).toBe(302);
    expect(home.headers()['location']).toContain('/login');
    for (const path of ['/expenses', '/settlements']) {
      const post = await request.post(path, { maxRedirects: 0, form: { amount: '1,00' } });
      expect(post.status(), path).toBe(302);
      expect(post.headers()['location']).toContain('/login');
    }
  });

  test('a wrong password is refused with an error', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Username').fill('alice');
    await page.getByLabel('Password').fill('wrong');
    await page.getByTestId('login-form').getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('alert')).toContainText('incorrect');
  });

  test('a signed-in user who is not a member gets the bundle 404', async ({ page }) => {
    await login(page, 'dave');
    const response = await page.goto('/');
    expect(response?.status()).toBe(404);
    await expect(page.getByTestId('demo-denied-message')).toHaveAttribute('data-status', '404');
    await expect(page.getByTestId('demo-denied-message')).toContainText('does not exist or is not visible');
    await expect(page.getByTestId('demo-balances')).toHaveCount(0);
    // Writes are refused the same way.
    const post = await page.request.post('/expenses', { form: { 'expense[amount]': '1,00' } });
    expect(post.status()).toBe(404);
  });

  test('the manager role sees the ledger without being a member', async ({ page }) => {
    await login(page, 'admin');
    await expect(page.getByTestId('demo-balances')).toBeVisible();
    await expect(page.getByTestId('demo-balance-alice')).toBeVisible();
    await expect(page.getByTestId('demo-balance-bob')).toBeVisible();
    await expect(page.getByTestId('demo-balance-carol')).toBeVisible();
  });

  test('a POST without the CSRF token is refused and writes nothing', async ({ page }) => {
    await login(page, 'alice');
    const before = await page.getByTestId('demo-expense').count();
    const response = await page.request.post('/expenses', {
      form: { 'expense[amount]': '9,99', 'expense[payer]': 'alice', 'expense[participants][]': 'alice' },
    });
    expect(response.status()).toBe(422);
    expect(await response.text()).toContain('The CSRF token is invalid');
    await page.goto('/');
    await expect(page.getByTestId('demo-expense')).toHaveCount(before);

    const settlement = await page.request.post('/settlements', {
      form: { 'settlement[from]': 'alice', 'settlement[to]': 'bob', 'settlement[amount]': '1,00', 'settlement[key]': 'no-token-key' },
    });
    expect(settlement.status()).toBe(422);
  });

  test('phone width: no horizontal page scroll and the forms stay usable', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await login(page, 'alice');
    await expect(page.getByTestId('demo-balances')).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
    await page.getByTestId('demo-expense-form').scrollIntoViewIfNeeded();
    await expect(page.getByTestId('demo-expense-form').getByLabel('Amount')).toBeVisible();
    await expect(page.getByTestId('demo-expense-form-submit')).toBeVisible();
    await expect(page.getByTestId('demo-settlement-form-submit')).toBeVisible();
  });
  test('sign out is a POST with a CSRF token; a GET or a POST without the token signs nobody out', async ({ page }) => {
    await login(page, 'alice');
    expect((await page.request.get('/logout', { maxRedirects: 0 })).status()).toBe(405);
    expect((await page.request.post('/logout', { maxRedirects: 0 })).status()).not.toBe(302);
    await page.goto('/');
    await expect(page.getByTestId('demo-balances')).toBeVisible();
    await page.getByTestId('logout').click();
    await page.waitForURL((url) => url.pathname === '/login');
    await page.goto('/');
    await page.waitForURL((url) => url.pathname === '/login');
  });
});
