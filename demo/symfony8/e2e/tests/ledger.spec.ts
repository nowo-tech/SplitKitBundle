import { test, expect } from '@playwright/test';
import { balanceOf, login } from './helpers';

/**
 * REQ-DEMO-013 — the main path of the demo, one serial flow on the shared ledger (start it from a clean state:
 * `make reset`, which `make test-e2e` runs first): the 100,01 EUR expense split 33,34 / 33,34 / 33,33, a new expense,
 * a partial settlement, the cap, the idempotent replay.
 */
test.describe.configure({ mode: 'serial' });

test.describe('Split Kit ledger', () => {
  test('alice sees the equal split of 100,01 EUR and the balances that follow', async ({ page }) => {
    await login(page, 'alice');
    await expect(page.getByTestId('demo-balances')).toBeVisible();

    const expense = page.getByTestId('demo-expenses').getByTestId('demo-expense').first();
    await expect(expense).toContainText('Cabin');
    await expect(expense).toContainText('100,01 EUR');
    // Largest-remainder rounding, members in ref order: the first two take the extra cent.
    await expect(expense.getByTestId('demo-expense-shares')).toContainText('Alice 33,34 EUR, Bob 33,34 EUR, Carol 33,33 EUR');

    expect(await balanceOf(page, 'alice')).toBe('66,67 EUR');
    expect(await balanceOf(page, 'bob')).toBe('-33,34 EUR');
    expect(await balanceOf(page, 'carol')).toBe('-33,33 EUR');

    const transfers = page.getByTestId('demo-transfer');
    await expect(transfers).toHaveCount(2);
    await expect(page.getByTestId('demo-transfers')).toContainText('33,34 EUR');
    await expect(page.getByTestId('demo-transfers')).toContainText('33,33 EUR');
  });

  test('an invalid expense form is answered with 422 and its errors', async ({ page }) => {
    await login(page, 'alice');
    const form = page.getByTestId('demo-expense-form');
    await form.getByLabel('Amount').fill('12,345');
    await form.getByRole('checkbox', { name: 'Bob' }).uncheck();
    await form.getByRole('checkbox', { name: 'Carol' }).uncheck();
    await form.getByRole('checkbox', { name: 'Alice' }).uncheck();
    const [response] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/expenses') && r.request().method() === 'POST'),
      page.getByTestId('demo-expense-form-submit').click(),
    ]);
    expect(response.status()).toBe(422);
    await expect(page.getByTestId('demo-expense-form')).toContainText('Use digits and at most 2 decimals');
    await expect(page.getByTestId('demo-expense-form')).toContainText('Choose at least one participant.');
    await expect(page.getByTestId('demo-expense')).toHaveCount(1);
  });

  test('alice adds an expense paid by bob and the balances update', async ({ page }) => {
    await login(page, 'alice');
    const form = page.getByTestId('demo-expense-form');
    await form.getByLabel('What for').fill('Groceries');
    await form.getByLabel('Amount').fill('30,00');
    await form.getByLabel('Paid by').selectOption('bob');
    await page.getByTestId('demo-expense-form-submit').click();

    await expect(page.getByTestId('demo-platform-flashes')).toContainText('Expense added.');
    await expect(page.getByTestId('demo-expense')).toHaveCount(2);
    await expect(page.getByTestId('demo-expenses')).toContainText('Groceries');
    await expect(page.getByTestId('demo-expenses')).toContainText('Bob 10,00 EUR');
    // 30,00 / 3 = 10,00 each; bob paid it: alice 66,67 - 10, bob -33,34 + 30 - 10, carol -33,33 - 10.
    expect(await balanceOf(page, 'alice')).toBe('56,67 EUR');
    expect(await balanceOf(page, 'bob')).toBe('-13,34 EUR');
    expect(await balanceOf(page, 'carol')).toBe('-43,33 EUR');
  });

  test('bob records a partial settlement prefilled from the suggested transfer', async ({ page }) => {
    await login(page, 'bob');
    const form = page.getByTestId('demo-settlement-form');
    // The suggestion with bob as payer: bob -> alice, 13,34.
    await expect(form.getByLabel('Who paid')).toHaveValue('bob');
    await expect(form.getByLabel('Who received')).toHaveValue('alice');
    await expect(form.getByLabel('Payment amount')).toHaveValue('13,34');

    await form.getByLabel('Payment amount').fill('5,00');
    await form.getByLabel('Note').fill('Cash');
    await page.getByTestId('demo-settlement-form-submit').click();

    await expect(page.getByTestId('demo-platform-flashes')).toContainText('Settlement recorded.');
    await expect(page.getByTestId('demo-settlement')).toHaveCount(1);
    await expect(page.getByTestId('demo-settlements')).toContainText('5,00 EUR');
    await expect(page.getByTestId('demo-settlements')).toContainText('Cash');
    expect(await balanceOf(page, 'alice')).toBe('51,67 EUR');
    expect(await balanceOf(page, 'bob')).toBe('-8,34 EUR');
    expect(await balanceOf(page, 'carol')).toBe('-43,33 EUR');
  });

  test('a settlement above the pending amount is refused with the bundle message', async ({ page }) => {
    await login(page, 'bob');
    const form = page.getByTestId('demo-settlement-form');
    await form.getByLabel('Payment amount').fill('20,00');
    await page.getByTestId('demo-settlement-form-submit').click();

    await expect(page.getByTestId('demo-platform-flashes')).toContainText('larger than what is pending');
    await expect(page.getByTestId('demo-settlement')).toHaveCount(1);
    expect(await balanceOf(page, 'bob')).toBe('-8,34 EUR');
  });

  test('the same idempotency key twice records one settlement', async ({ page }) => {
    await login(page, 'bob');
    const form = page.getByTestId('demo-settlement-form');
    const key = await form.locator('[name="settlement[key]"]').inputValue();
    const token = await form.locator('[name="settlement[_token]"]').inputValue();
    expect(key).toMatch(/^[0-9a-f-]{36}$/);

    await form.getByLabel('Payment amount').fill('1,00');
    await page.getByTestId('demo-settlement-form-submit').click();
    await expect(page.getByTestId('demo-platform-flashes')).toContainText('Settlement recorded.');
    await expect(page.getByTestId('demo-settlement')).toHaveCount(2);

    // A double submit: the same page (same key, same token) posted again is a replay.
    const replay = await page.request.post('/settlements', {
      form: { 'settlement[from]': 'bob', 'settlement[to]': 'alice', 'settlement[amount]': '1,00', 'settlement[note]': '', 'settlement[key]': key, 'settlement[_token]': token },
    });
    expect(replay.status()).toBe(200);
    expect(await replay.text()).toContain('already recorded');

    await page.goto('/');
    await expect(page.getByTestId('demo-settlement')).toHaveCount(2);
    expect(await balanceOf(page, 'alice')).toBe('50,67 EUR');
    expect(await balanceOf(page, 'bob')).toBe('-7,34 EUR');
  });
});
