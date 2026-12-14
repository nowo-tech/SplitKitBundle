import { expect, type Page } from '@playwright/test';

/** Hide nothing: wait until the Symfony Web Debug Toolbar has finished loading (dev chrome; optional outside dev). */
export async function waitForWebProfiler(page: Page): Promise<void> {
  await page.waitForSelector('.sf-toolbar', { state: 'visible', timeout: 20000 }).catch(() => undefined);
  await page
    .waitForFunction(
      () => {
        const bar = document.querySelector('.sf-toolbar') as HTMLElement | null;
        return !bar || bar.offsetParent === null || !!document.querySelector('.sf-toolbar-block');
      },
      { timeout: 25000, polling: 250 },
    )
    .catch(() => undefined);
}

export type DemoUser = 'alice' | 'bob' | 'carol' | 'dave' | 'admin';

/** Signs in through the FormKit login form (every demo user has the password "demo"). */
export async function login(page: Page, user: DemoUser): Promise<void> {
  await page.goto('/login');
  await page.getByLabel('Username').fill(user);
  await page.getByLabel('Password').fill('demo');
  await page.getByTestId('login-form').getByRole('button', { name: 'Sign in' }).click();
  await page.waitForURL((url) => url.pathname === '/');
}

/** The text of the amount cell of a member in the balances table (e.g. "-33,34 EUR"). */
export async function balanceOf(page: Page, member: string): Promise<string> {
  return (await page.getByTestId(`demo-balance-amount-${member}`).innerText()).trim();
}
